<?php

declare(strict_types=1);

namespace App\Domain\Channels\Support;

use App\Domain\Channels\Exceptions\BlockedDestinationException;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Identity\Support\DemoAccount;
use App\Domain\Sync\Enums\ErrorClass;
use App\Support\Logging\PayloadRedactor;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kanal HTTP istemcisi — istek yürütme ve api_calls yazımı.
 *
 * Mimari Karar Dokümanı v2.2 · §4 · api_calls, §7 · Sorumluluk dağılımı,
 * §11 · maskeleme, §13 · faz 1.4.
 *
 * DEĞİŞMEZ KURAL — GÜNLÜKLEME TEK YERDE:
 *   Her adapter kendi istek kodunu yazsaydı "bu çağrı gitti mi" sorusunun
 *   cevabı kanal başına değişirdi. Yürütme burada toplanır; adapter yalnızca
 *   yolu ve yükü söyler.
 *
 * DEĞİŞMEZ KURAL — HER ÇAĞRI KAYDEDİLİR:
 *   Başarı, hata, zaman aşımı — hepsi satır yazar. api_calls şikayet ve
 *   destek soruşturmasının dayanağıdır.
 *
 * DEĞİŞMEZ KURAL — SINIFLANDIRMAYI ADAPTER YAPAR:
 *   Bu sınıf HTTP hatasını yorumlamaz ve yeniden deneme kararı VERMEZ.
 *   İstisnayı yükseltir, yanıtı olduğu gibi döner. `classifyError()` adapter'ın,
 *   `RetryPolicy` çekirdeğin işidir. Tek istisna ağ hatasıdır: yanıt hiç
 *   gelmediği için günlüğe NETWORK yazılır — bu bir sınıflandırma değil,
 *   "yanıt yok" olgusunun kaydıdır.
 *
 * DEĞİŞMEZ KURAL — SIR LOGLARA SIZMAZ:
 *   Maskeleme iki katmanlıdır ve PayloadRedactor'a devredilir. Kimlik
 *   bilgisi değerleri kasadan okunup ikinci katmana verilir: kanal, sırrı
 *   bir hata mesajının içinde düz metin geri verebilir.
 */
final class ChannelHttpClient
{
    /** Başarılı çağrı gövdeleri büyüktür; kısa tutulur. */
    private const SUCCESS_RETENTION_DAYS = 7;

    /** Hata kayıtlarına soruşturma dayanır; uzun yaşar. */
    private const ERROR_RETENTION_DAYS = 90;

    /** Devasa yanıt gövdesi günlüğü şişirir; kesilir. */
    private const MAX_LOGGED_BODY_BYTES = 16384;

    private const DEFAULT_TIMEOUT_SECONDS = 30;

    /**
     * Basic auth çiftinin kanal başına adları — biçim aynı, ad farklı.
     *
     * WooCommerce `consumer_key`/`consumer_secret`, Trendyol
     * `api_key`/`api_secret` der. Sıra önemlidir: ilk eşleşen çift
     * kullanılır.
     *
     * @var list<array{0: string, 1: string}>
     */
    private const BASIC_AUTH_KEY_PAIRS = [
        ['consumer_key', 'consumer_secret'],
        ['api_key', 'api_secret'],
    ];

    public function __construct(
        private readonly ChannelConnection $connection,
        private readonly CredentialVault $vault,
        private readonly PayloadRedactor $redactor,
    ) {}

    /**
     * İsteği yürütür ve api_calls satırı yazar.
     *
     * @param  array<string, mixed>|null  $body
     * @param  array<string, mixed>  $query
     * @param  string|null  $attemptId  Hangi denemeye ait — FK yok, indeks var
     * @param  array<string, string>  $headers  Adapter'a özgü başlıklar
     * @param  bool  $asForm  Gövde form-encoded gitsin (OAuth token uç noktaları)
     * @param  list<array{name: string, contents: string, filename?: string}>|null  $multipart  Dosya yükleme gövdesi (`upload()`)
     *
     * @throws ConnectionException Ağ hatası çağırana yükseltilir
     */
    public function request(
        string $method,
        string $endpoint,
        ?array $body = null,
        array $query = [],
        ?string $attemptId = null,
        array $headers = [],
        bool $asForm = false,
        ?array $multipart = null,
        ?array $raw = null,
    ): Response {
        $method = strtoupper($method);
        $url = $this->urlFor($endpoint);

        $startedAt = hrtime(true);

        // ⚠️ İÇ AĞA İSTEK GİTMEZ (B3 · SSRF) — gerekçe OutboundUrlGuard'da.
        // Engellenen istek de api_calls'a yazılır: "neden hiç gitmedi"
        // sorusunun cevabı orada durmalı.
        try {
            $pin = $this->pinDestination($url);
        } catch (BlockedDestinationException $e) {
            $this->record(
                method: $method,
                url: $url,
                body: $body,
                response: null,
                durationMs: $this->elapsedMs($startedAt),
                attemptId: $attemptId,
                errorClass: ErrorClass::VALIDATION,
                errorText: $e->getMessage(),
            );

            throw $e;
        }

        try {
            // GÖVDE ANAHTARI BİÇİME GÖRE DEĞİŞİR: Guzzle `json` ile `form_params`
            // arasında AYRIM yapar ve yanlış anahtar gövdeyi SESSİZCE yanlış
            // kodlar — OAuth uç noktası `grant_type` alanını hiç görmez ve
            // "invalid_request" döner; sebebi de gövdede görünmez.
            $bodyKey = $asForm ? 'form_params' : 'json';

            $pending = $this->pendingRequest($headers, $asForm, multipart: $multipart !== null, raw: $raw);

            // Multipart'ta `$body` YALNIZ GÜNLÜK ÖZETİDİR (`upload()`), isteğe
            // girmez: Guzzle `json` seçeneğini görünce başlığı JSON yapar ve
            // dosya gövdesini EZER (Etsy: "valid image file must be provided").
            $response = $pending->withOptions($pin)->send($method, $url, array_filter([
                'query' => $query,
                // Ham gövde `withBody()` ile istekte; `$body` yalnız günlük özetidir.
                $bodyKey => $multipart === null && $raw === null ? $body : null,
                'multipart' => $multipart,
            ], static fn (mixed $v): bool => $v !== null && $v !== []));
        } catch (ConnectionException $e) {
            // Yanıt HİÇ gelmedi. Kayıt yine de yazılır: sonuç belirsizdir
            // ("istek gitti mi, işlendi mi") ve tam bu yüzden iz gerekir.
            $this->record(
                method: $method,
                url: $url,
                body: $body,
                response: null,
                durationMs: $this->elapsedMs($startedAt),
                attemptId: $attemptId,
                errorClass: ErrorClass::NETWORK,
                errorText: $e->getMessage(),
            );

            throw $e;
        }

        $this->record(
            method: $method,
            url: $url,
            body: $body,
            response: $response,
            durationMs: $this->elapsedMs($startedAt),
            attemptId: $attemptId,
        );

        return $response;
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     */
    public function get(string $endpoint, array $query = [], ?string $attemptId = null, array $headers = []): Response
    {
        return $this->request('GET', $endpoint, query: $query, attemptId: $attemptId, headers: $headers);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @param  bool  $asForm  OAuth token uç noktaları için form-encoded gövde
     */
    public function post(
        string $endpoint,
        array $body,
        ?string $attemptId = null,
        array $headers = [],
        bool $asForm = false,
    ): Response {
        return $this->request(
            'POST',
            $endpoint,
            body: $body,
            attemptId: $attemptId,
            headers: $headers,
            asForm: $asForm,
        );
    }

    /**
     * HAM gövdeli POST — SOAP zarfı (Ticimax).
     *
     * `SoapClient` bu istemciyi ATLARDI: `api_calls` günlüğü, sır maskeleme,
     * SSRF koruması ve testlerin `Http::fake()`'i devre dışı kalırdı. Zarf
     * metin olarak gider; günlüğe `['raw' => …]` biçiminde, kasadaki sırlar
     * maskelenmiş yazılır.
     *
     * @param  array<string, string>  $headers
     */
    public function postRaw(
        string $endpoint,
        string $body,
        string $contentType,
        array $headers = [],
        ?string $attemptId = null,
    ): Response {
        return $this->request(
            'POST',
            $endpoint,
            body: ['raw' => $body],
            attemptId: $attemptId,
            headers: $headers,
            raw: [$body, $contentType],
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public function put(string $endpoint, array $body, ?string $attemptId = null, array $headers = []): Response
    {
        return $this->request('PUT', $endpoint, body: $body, attemptId: $attemptId, headers: $headers);
    }

    /**
     * Dosya yükler — `multipart/form-data` (Etsy görsel yükleme).
     *
     * Günlüğe dosya İÇERİĞİ yazılmaz: `api_calls` gövdesinde yalnız alan
     * adları ve bayt sayısı durur. İkili veri günlüğü şişirir ve maskelemeden
     * geçemez.
     *
     * @param  array<string, string|int>  $fields  Düz alanlar (rank vb.)
     * @param  array<string, string>  $headers
     */
    public function upload(
        string $endpoint,
        array $fields,
        string $fileField,
        string $contents,
        string $filename,
        array $headers = [],
    ): Response {
        $parts = [['name' => $fileField, 'contents' => $contents, 'filename' => $filename]];

        foreach ($fields as $name => $value) {
            $parts[] = ['name' => (string) $name, 'contents' => (string) $value];
        }

        return $this->request(
            'POST',
            $endpoint,
            body: ['multipart' => [...array_keys($fields), "{$fileField} ({$filename}, ".strlen($contents).' bayt)']],
            headers: $headers,
            multipart: $parts,
        );
    }

    /**
     * Kanala yüklenecek bir dosyayı (görsel) indirir — KİMLİKSİZ ve DENETİMLİ.
     *
     * ⚠️ İÇ AĞ KORUMASINDAN GEÇER (B3 · SSRF): içe aktarılan görsel adresleri
     * kanallardan gelir; kötü niyetli bir mağaza görsel adresi olarak
     * `http://169.254.169.254/` verirse sunucu iç ağı okuyup Etsy'ye
     * yüklerdi. Yönlendirme kapalı, bağlantı denetlenen IP'ye sabit.
     *
     * ⚠️ KANAL KİMLİĞİ GİTMEZ: `pendingRequest()` kullanılmaz — kasadaki
     * token/anahtar görselin barındığı üçüncü tarafa sızardı.
     *
     * Yanıt 200 değilse, görsel değilse ya da sınırı aşıyorsa istisna.
     */
    public function download(string $url, int $maxBytes = 20_000_000): string
    {
        $startedAt = hrtime(true);
        $pin = $this->pinDestination($url);

        $response = Http::timeout(self::DEFAULT_TIMEOUT_SECONDS)->withOptions($pin)->get($url);

        // Yanıt nesnesi VERİLMEZ: gövdesi ikili görseldir ve günlüğe yazılırdı.
        $this->record(
            method: 'GET',
            url: $url,
            body: null,
            response: null,
            durationMs: $this->elapsedMs($startedAt),
            attemptId: null,
            errorClass: $response->successful() ? null : ErrorClass::NOT_FOUND,
            errorText: "İndirme HTTP {$response->status()}, ".strlen($response->body()).' bayt',
        );

        $type = strtolower((string) $response->header('Content-Type'));

        if (! $response->successful() || ! str_starts_with($type, 'image/')) {
            throw new \RuntimeException("Görsel indirilemedi: HTTP {$response->status()}, tür '{$type}'.");
        }

        $body = $response->body();

        if (strlen($body) > $maxBytes) {
            throw new \RuntimeException('Görsel çok büyük: '.strlen($body).' bayt.');
        }

        return $body;
    }

    // ---------------------------------------------------------------- iç

    /**
     * Hedefi denetler ve bağlantıyı denetlenen IP'ye SABİTLER.
     *
     * YÖNLENDİRME KAPALI: genel bir adres `302 → http://169.254.169.254/`
     * dönebilir ve Guzzle onu varsayılan olarak izlerdi — sabitleme yalnız
     * ilk ana makineyi kapsar. Kanal API'leri yönlendirme gerektirmez;
     * Woo'da `www`'suz adres yönlendirme alıyorsa satıcı doğru adresi girer.
     *
     * @return array<string, mixed> Guzzle seçenekleri
     */
    private function pinDestination(string $url): array
    {
        // S12 · demo kiracısı dışarı ÇIKMAZ — bağlantıları zaten `inactive`
        // doğar; bu kapı onlara ulaşan unutulmuş bir yol için son çizgidir.
        if (DemoAccount::isDemoTenant($this->connection->tenant_id)) {
            throw new BlockedDestinationException('Demo hesabı kanallara istek göndermez.');
        }

        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        // Ana makinesiz (göreli) adres ağa ÇIKAMAZ — Guzzle onu kendisi
        // reddeder; sabitlenecek bir hedef yoktur.
        if ($host === '') {
            return ['allow_redirects' => false];
        }

        // YALNIZ https (S5 denetiminde bulundu): sabitleme `ana makine:443`
        // için yazılır; `http://` isteği 80'e gider, sabitleme işlemez ve
        // curl kendi DNS'ini çözer — port 80 SSRF + DNS rebinding. Görsel
        // adresi kullanıcı/tedarikçi denetimindedir (download()).
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            throw new BlockedDestinationException("Yalnız https adreslerine bağlanılır: {$host}");
        }

        $ip = app(OutboundUrlGuard::class)->resolve($host, $port);

        $pinnedIp = str_contains($ip, ':') ? '['.$ip.']' : $ip;
        $bareHost = trim($host, '[]');

        return [
            'allow_redirects' => false,
            'curl' => [
                CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $bareHost, $port ?? 443, $pinnedIp)],
            ],
        ];
    }

    /**
     * @param  array<string, string>  $headers  Adapter'ın eklediği başlıklar
     * @param  bool  $asForm  Gövde form-encoded gitsin
     */
    private function pendingRequest(array $headers = [], bool $asForm = false, bool $multipart = false, ?array $raw = null): PendingRequest
    {
        $secrets = $this->secrets();

        $request = Http::timeout(self::DEFAULT_TIMEOUT_SECONDS);

        // Adapter kendi `Accept`'ini verdiyse varsayılan yazılmaz: Laravel
        // başlığı ezmez, EKLER ve kanal iki değer birden alırdı (T-Soft
        // JSON:API dışı `Accept`'e 406 döner).
        if (! in_array('accept', array_map(strtolower(...), array_keys($headers)), true)) {
            $request = $request->acceptJson();
        }

        // BİÇİM ADAPTER'DAN GELİR ve varsayılan JSON'dur.
        //
        // OAuth 2 token uç noktaları (RFC 6749 · §4.1.3) gövdeyi
        // `application/x-www-form-urlencoded` BEKLER ve JSON gönderilirse
        // alanları HİÇ okumaz: istek `invalid_request` ile döner ve sebebi
        // gövdede görünmez. eBay bunu KATI uygular; Etsy'nin uç noktası
        // JSON'u da kabul ettiği için bu fark beşinci kanalda görünmemişti.
        //
        // `if ($channel === 'ebay')` YAZILMAZ — biçimi ADAPTER bilir ve
        // söyler, istemci yalnızca uygular (`User-Agent` başlığı kararının
        // aynısı).
        //
        // ⚠️ MULTIPART'TA `asJson()` ÇAĞRILMAZ: o `Content-Type:
        // application/json` başlığını yazar ve sonradan `asMultipart()`
        // başlığı SİLMEZ — dosya gövdesi JSON diye etiketlenir, kanal
        // dosyayı göremez ("Either a valid image file ... must be provided",
        // Etsy, 7 Eki 2026 ilk gerçek yükleme).
        $request = match (true) {
            $raw !== null => $request->withBody($raw[0], $raw[1]),
            $multipart => $request->asMultipart(),
            $asForm => $request->asForm(),
            default => $request->asJson(),
        };

        // ADAPTER BAŞLIKLARI — istemci HANGİ KANAL olduğunu BİLMEZ.
        //
        // Bazı kanallar kimlik doğrulamanın PARÇASI olarak özel başlık
        // ister: Hepsiburada `User-Agent: {merchantId} - {AppName}` bekler
        // ve eksikse kimlik bilgisi DOĞRU olsa bile 401 döner.
        //
        // `if ($channel === '...')` YAZILMAZ: başlığı ADAPTER bilir ve
        // verir, istemci yalnızca taşır — basic auth çiftlerinin tek yerde
        // toplanmasıyla aynı gerekçe. Yeni kanal eklendiğinde bu sınıf
        // DEĞİŞMEZ.
        // BOŞ `Authorization` "kimlik başlığı gönderme" demektir: kimliği
        // GÖVDEDE taşıyan token uçları (IdeaSoft, T-Soft) ölü Bearer
        // anahtarla çağrılmasın. Başlık yazılmaz, kasa da eklemez.
        $sent = array_filter($headers, static fn (string $value, string $name): bool => $value !== ''
            || strcasecmp($name, 'Authorization') !== 0, ARRAY_FILTER_USE_BOTH);

        if ($sent !== []) {
            $request = $request->withHeaders($sent);
        }

        // ⚠️ ADAPTER KENDİ `Authorization`'INI VERDİYSE KASA ONU EZMEZ.
        //
        // Aşağıdaki iki dal `Authorization` başlığını YAZAR ve Laravel'de
        // sonra yazan öncekini EZER. Bu kapı olmasaydı, kasasında
        // `access_token` bulunan bir bağlantının token YENİLEME isteği
        // sessizce `Bearer {ölü token}` ile giderdi — oysa o istek tam da
        // ölü token'ı tazelemek için atılıyor ve OAuth uç noktası
        // `Basic {client_id:client_secret}` bekliyor.
        //
        // Sonuç en pahalı hata biçimi olurdu: yenileme 401 alır, bağlantı
        // "anahtarın yanlış" damgasıyla ölür ve satıcı anahtarı defalarca
        // yeniden girer — hiçbiri işe yaramaz, çünkü anahtar doğrudur ve
        // yalnızca YANLIŞ BİÇİMDE gönderilmiştir (`97a7eb7`'nin kardeşi).
        //
        // Kural GENELDİR: Amazon SP-API'nin LWA token isteği de aynı şekli
        // taşır ve aynı kapıdan geçer.
        if ($this->hasAuthorizationHeader($headers)) {
            return $request;
        }

        // Basic auth: anahtar çifti kasadan gelir ve hiçbir yerde loglanmaz.
        //
        // Kanal başına AD FARKLIDIR ama BİÇİM AYNIDIR: WooCommerce çifti
        // consumer_key/consumer_secret, Trendyol api_key/api_secret diye
        // adlandırır. `if ($channel === 'trendyol')` yazmak yerine bilinen
        // adlar tek yerde denenir — yeni kanal eklendiğinde burada bir satır
        // büyür, çağıran taraf hiç değişmez.
        foreach (self::BASIC_AUTH_KEY_PAIRS as [$idKey, $secretKey]) {
            if (isset($secrets[$idKey], $secrets[$secretKey])) {
                return $request->withBasicAuth(
                    (string) $secrets[$idKey],
                    (string) $secrets[$secretKey],
                );
            }
        }

        if (isset($secrets['access_token'])) {
            return $request->withToken((string) $secrets['access_token']);
        }

        return $request;
    }

    /**
     * Adapter kendi `Authorization` başlığını verdi mi?
     *
     * ⚠️ KARŞILAŞTIRMA HARF DUYARSIZDIR. HTTP başlık adları RFC 9110 · §5.1
     * gereği harf duyarsızdır ve vekil sunucular onları yeniden yazar; tam
     * eşleşme aransaydı `authorization` yazan bir adapter kapıya TAKILMAZ,
     * kasa başlığı EZER ve istek yanlış kimlikle giderdi — kapının hiç
     * olmamasından farksız ama var sanılan bir hâl. Aynı gerekçe
     * Hepsiburada'nın webhook başlığı okumasında da yazılı.
     *
     * @param  array<string, string>  $headers
     */
    private function hasAuthorizationHeader(array $headers): bool
    {
        foreach (array_keys($headers) as $name) {
            if (strcasecmp($name, 'Authorization') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kasadaki kimlik bilgileri; yoksa boş.
     *
     * Kimlik bilgisi olmadan da çağrı denenebilir (sağlık kontrolü, açık uç
     * noktalar); eksikliği burada hata değildir. Kanal 401 dönerse adapter
     * bunu AUTHENTICATION olarak sınıflandırır ve karar çekirdeğe kalır.
     *
     * KİMLİK BİLGİSİ AÇIKÇA SİSTEM BAĞLAMINDA OKUNUR.
     *
     * `channel_credentials` kiracıya göre kapsanır. İstemci bağlam OLMADAN
     * çağrılabilir — kiracı bağlamını kurmayan bir kuyruk işi, sistem
     * bağlamında koşan bir tarama (`runAsSystem`) veya sağlık kontrolü. O
     * durumda kapsanmış sorgu istisna fırlatır, aşağıdaki `catch` onu yutar
     * ve istek SESSİZCE KİMLİKSİZ gider.
     *
     * Bedeli en pahalı hata biçimidir: kanal 401 döner, adapter bunu
     * AUTHENTICATION diye sınıflandırır, `RetryPolicy` KALICI hata sayar ve
     * listing "anahtarın yanlış" diyerek ölür — oysa anahtar doğrudur,
     * yalnızca hiç gönderilmemiştir. Kullanıcı anahtarı defalarca yeniden
     * girer ve hiçbiri işe yaramaz.
     *
     * Bağlantı zaten elimizdedir ve hangi kiracıya ait olduğunu kendisi
     * taşır; kapsama burada bir şey KORUMAZ, yalnızca okumayı engeller.
     * `verifyWebhookSignature` aynı gerekçeyle aynı biçimi kullanır (§13 ·
     * faz 1.4'te bulunmuştu).
     *
     * @return array<string, mixed>
     */
    private function secrets(): array
    {
        try {
            return TenantContext::runAsSystem(
                fn (): array => $this->vault->read($this->connection),
            );
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    private function secretValues(): array
    {
        $values = [];

        foreach ($this->secrets() as $value) {
            if (is_string($value) && $value !== '') {
                $values[] = $value;
            }
        }

        return $values;
    }

    private function urlFor(string $endpoint): string
    {
        if (str_starts_with($endpoint, 'http://') || str_starts_with($endpoint, 'https://')) {
            return $endpoint;
        }

        $base = (string) ($this->connection->settings['base_url'] ?? '');

        return rtrim($base, '/').'/'.ltrim($endpoint, '/');
    }

    /**
     * api_calls satırını yazar.
     *
     * DEĞİŞMEZ KURAL — GÜNLÜKLEME ÇAĞRIYI DÜŞÜRMEZ:
     *   Günlükleme yan iştir. Dolu disk veya kilitli tablo tüm senkronu
     *   durdurmamalıdır; hata yutulur ve uygulama günlüğüne yazılır.
     *
     * @param  array<string, mixed>|null  $body
     */
    private function record(
        string $method,
        string $url,
        ?array $body,
        ?Response $response,
        int $durationMs,
        ?string $attemptId,
        ?ErrorClass $errorClass = null,
        ?string $errorText = null,
    ): void {
        try {
            $secrets = $this->secretValues();
            $status = $response?->status();

            DB::table('api_calls')->insert([
                'tenant_id' => $this->connection->tenant_id,
                'channel_connection_id' => $this->connection->id,
                'sync_attempt_id' => $attemptId,
                'method' => $method,
                'endpoint' => $this->redactUrl($url, $secrets),
                'status_code' => $status,
                'duration_ms' => $durationMs,
                'request_body' => $this->encodeBody($body, $secrets),
                'response_body' => $this->encodeResponseBody($response, $errorText, $secrets),
                'rate_limit_remaining' => $this->rateLimitRemaining($response),
                'error_class' => $errorClass?->value,
                'called_at' => now(),
                'expires_at' => $this->expiryFor($status, $errorClass),
            ]);
        } catch (Throwable $e) {
            Log::warning('api_calls yazılamadı', [
                'connection_id' => $this->connection->id,
                'method' => $method,
                'reason' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Saklama süresi — hata uzun, başarı kısa.
     *
     * Ağ hatası da hata sayılır: yanıt gelmemesi tam olarak soruşturulacak
     * durumdur.
     */
    private function expiryFor(?int $status, ?ErrorClass $errorClass): \DateTimeInterface
    {
        $isError = $errorClass !== null || $status === null || $status >= 400;

        return now()->addDays($isError ? self::ERROR_RETENTION_DAYS : self::SUCCESS_RETENTION_DAYS);
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  list<string>  $secrets
     */
    private function encodeBody(?array $body, array $secrets): ?string
    {
        if ($body === null) {
            return null;
        }

        $redacted = $this->redactor->redact($body, $secrets);

        return $this->truncate(json_encode($redacted, JSON_UNESCAPED_UNICODE) ?: null);
    }

    /**
     * Yanıt gövdesi — JSON değilse ham metin sarmalanır.
     *
     * Kanal HTML hata sayfası dönebilir; jsonb kolonuna geçersiz JSON
     * yazmak insert'i düşürürdü ve o da tüm günlüğü kaybettirirdi.
     *
     * @param  list<string>  $secrets
     */
    private function encodeResponseBody(?Response $response, ?string $errorText, array $secrets): ?string
    {
        if ($response === null) {
            return $errorText === null
                ? null
                : $this->truncate(json_encode(
                    ['error' => $this->redactor->redact($errorText, $secrets)],
                    JSON_UNESCAPED_UNICODE
                ) ?: null);
        }

        $decoded = json_decode($response->body(), true);

        $payload = is_array($decoded)
            ? $this->redactor->redact($decoded, $secrets)
            : ['raw' => $this->redactor->redact($response->body(), $secrets)];

        return $this->truncate(json_encode($payload, JSON_UNESCAPED_UNICODE) ?: null);
    }

    /**
     * URL'deki sorgu dizesinde sır taşınabilir (bazı kanallar anahtarı
     * query string'e koyar); endpoint de maskelenir.
     *
     * @param  list<string>  $secrets
     */
    private function redactUrl(string $url, array $secrets): string
    {
        $redacted = $this->redactor->redact($url, $secrets);

        return is_string($redacted) ? $redacted : $url;
    }

    private function rateLimitRemaining(?Response $response): ?int
    {
        if ($response === null) {
            return null;
        }

        foreach (['X-RateLimit-Remaining', 'x-ratelimit-remaining', 'RateLimit-Remaining'] as $header) {
            $value = $response->header($header);

            if ($value !== '') {
                return (int) $value;
            }
        }

        return null;
    }

    private function truncate(?string $json): ?string
    {
        if ($json === null) {
            return null;
        }

        if (strlen($json) <= self::MAX_LOGGED_BODY_BYTES) {
            return $json;
        }

        // Kesilen gövde geçerli JSON kalmalı; jsonb kolonu bozuk metni reddeder.
        return json_encode([
            'truncated' => true,
            'bytes' => strlen($json),
            'preview' => mb_substr($json, 0, 1000),
        ], JSON_UNESCAPED_UNICODE) ?: null;
    }

    private function elapsedMs(int $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
