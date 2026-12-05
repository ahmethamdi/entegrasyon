<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Peaksite;

use App\Domain\Channels\Contracts\AdapterResult;
use App\Domain\Channels\Contracts\ChannelAdapter;
use App\Domain\Channels\Contracts\DeclaresRequestQuota;
use App\Domain\Channels\Contracts\HealthResult;
use App\Domain\Channels\Contracts\RateLimitProfile;
use App\Domain\Channels\Contracts\SupportsWebhookRegistration;
use App\Domain\Channels\Contracts\VerifiesWebhookSender;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Sync\Enums\ErrorClass;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Peaksite (peaksite.io) — Türk e-ticaret altyapısı, "storefront" kanalı.
 *
 * Satıcı Peaksite panelinde "Peaksite Pazaryeri" uygulamasını açınca
 * 34Pazar'a gelir (`PeaksiteInstallController`) ve mağazası buradan
 * bağlanır. Bağlantının kimliği `{slug}.peaksite.io` — özel alan adı
 * değişse de bu adres DEĞİŞMEZ (Shopify'ın `.myshopify.com`'u gibi).
 *
 * Peaksite Admin API'si Shopify'ınkinin yakın ikizidir ama AYNI DEĞİLDİR —
 * bu yüzden ayrı adapter (alan adları ve mutation'lar farklı):
 *   - başlık `X-Peaksite-Access-Token`, uç `/admin/api/{sürüm}/graphql`
 *   - kova aşımı 200 + THROTTLED değil, 429 + `Retry-After`
 *   - stok/kargo mutation'ları `Idempotency-Key` başlığı ister
 *   - webhook'lar uygulamanın WEBHOOK SIRRIYLA imzalanır (istemci sırrı değil)
 *   - anahtar süresizdir (yenileme yok)
 *
 * FAZ 1: bağlantı + sağlık + konum + kaldırma bildirimi. Katalog, stok,
 * fiyat, sipariş, kargo sonraki adımlarda; yetenekler arayüzle ilan
 * edilir (`instanceof Supports*`), seeder ile AYNI tutulur.
 */
final class PeaksiteAdapter implements ChannelAdapter, SupportsWebhookRegistration, VerifiesWebhookSender
{
    use DeclaresRequestQuota;

    private const AUTH_HEADER = 'X-Peaksite-Access-Token';

    private const SIGNATURE_HEADER = 'x-peaksite-hmac-sha256';

    /** Webhook sırrı döndürülürken Peaksite eski sırla da imzalar (geçiş süresi). */
    private const PREVIOUS_SIGNATURE_HEADER = 'x-peaksite-hmac-sha256-previous';

    private const EVENT_ID_HEADER = 'x-peaksite-event-id';

    private const TOPIC_HEADER = 'x-peaksite-topic';

    private const SHOP_HEADER = 'x-peaksite-shop-domain';

    /** Stok konumu (`gid://peaksite/Location/…`) — bağlantı başına tek. */
    public const LOCATION_KEY = 'location_gid';

    /**
     * Vitrin adresi (özel alan adı olabilir). Peaksite webhook'ların
     * `X-Peaksite-Shop-Domain`'ine BUNU koyar; sağlık kontrolü tazeler.
     */
    public const STOREFRONT_HOST_KEY = 'storefront_host';

    /** Peaksite maliyet kovası: 1.000 puan, saniyede 50 (devs › Hız sınırları). */
    private const DEFAULT_RESTORE_RATE = 50;

    private const DEFAULT_BUCKET_SIZE = 1000;

    /**
     * Kurulan konular. `app/uninstalled` İLK: kapsam istemez; sonraki bir
     * konu reddedilse bile kaldırma bildirimi kurulmuş olur.
     */
    public const WEBHOOK_TOPICS = ['app/uninstalled'];

    public function __construct(
        private readonly ChannelConnection $connection,
        private readonly ChannelHttpClient $client,
    ) {}

    public function connection(): ChannelConnection
    {
        return $this->connection;
    }

    // ---------------------------------------------------------------- sağlık

    /**
     * Mağaza okunur, vitrin adresi tazelenir, KONUM seçili mi bakılır.
     * Konumsuz bağlantı sağlıksızdır (Shopify gerekçesi: stoğu yanlış depoya
     * yazmak geri alınamaz).
     */
    public function healthCheck(): HealthResult
    {
        $startedAt = hrtime(true);

        try {
            $data = $this->gql('query ShopHealth { shop { id name url peaksiteDomain } }', operation: 'ShopHealth');
            $latency = (int) round((hrtime(true) - $startedAt) / 1_000_000);

            if (! isset($data['shop']['id'])) {
                return HealthResult::unhealthy(__('Peaksite yanıtı mağaza bilgisi taşımıyor.'));
            }

            $this->rememberStorefrontHost($data['shop']['url'] ?? null);

            if ($this->locationGid() === null) {
                return HealthResult::unhealthy(__('Stok konumu seçilmedi. Peaksite mağazanda aktif bir konum olduğundan emin ol ve "Tekrar dene"ye bas.'));
            }

            return HealthResult::healthy(latencyMs: $latency);
        } catch (Throwable $e) {
            return HealthResult::unhealthy($e->getMessage());
        }
    }

    // ------------------------------------------------------------ hız sınırı

    public function rateLimitProfile(): RateLimitProfile
    {
        $profile = $this->connection->channelType?->rate_limit_profile;

        return is_array($profile) && $profile !== []
            ? RateLimitProfile::fromArray($profile)
            : new RateLimitProfile(
                requestsPerSecond: self::DEFAULT_RESTORE_RATE,
                burstCapacity: self::DEFAULT_BUCKET_SIZE,
            );
    }

    // -------------------------------------------------------- sınıflandırma

    public function classifyError(Throwable $e): ErrorClass
    {
        if ($e instanceof PeaksiteGraphqlException) {
            return match (true) {
                $e->hasCode(PeaksiteGraphqlException::THROTTLED) => ErrorClass::RATE_LIMITED,
                $e->hasCode(PeaksiteGraphqlException::INTERNAL_SERVER_ERROR) => ErrorClass::SERVER_ERROR,
                $e->hasCode(PeaksiteGraphqlException::ACCESS_DENIED) => ErrorClass::AUTHENTICATION,
                default => ErrorClass::VALIDATION,
            };
        }

        if ($e instanceof ConnectionException || ! $e instanceof RequestException) {
            return ErrorClass::NETWORK;
        }

        $status = $e->response->status();

        return match (true) {
            $status === 429 => ErrorClass::RATE_LIMITED,
            $status === 401, $status === 403 => ErrorClass::AUTHENTICATION,
            $status === 404 => ErrorClass::NOT_FOUND,
            $status === 409 => ErrorClass::CONFLICT,
            $status === 408 => ErrorClass::TIMEOUT,
            $status >= 500 => ErrorClass::SERVER_ERROR,
            $status >= 400 => ErrorClass::VALIDATION,
            default => ErrorClass::SERVER_ERROR,
        };
    }

    // ------------------------------------------------------------- webhook

    /**
     * HAM GÖVDE imzası — uygulamanın webhook sırrıyla. Peaksite sırrı
     * döndürürken 24 saat boyunca `…-Previous` başlığında eski sırla da
     * imzalar: 34Pazar'daki sır henüz güncellenmediyse meşru teslim o
     * başlıktan geçer. İkisi de AYNI (bizim) sırla doğrulanır; saldırgan
     * hangi başlığı doldurursa doldursun sırrı bilmeden geçemez.
     *
     * @param  array<string, array<int, string|null>>  $headers
     */
    public function verifyWebhookSignature(string $raw, array $headers): bool
    {
        return PeaksiteAuth::webhookHmacValid($raw, $this->header($headers, self::SIGNATURE_HEADER))
            || PeaksiteAuth::webhookHmacValid($raw, $this->header($headers, self::PREVIOUS_SIGNATURE_HEADER));
    }

    /** @param  array<string, array<int, string|null>>  $headers */
    public function extractEventId(array $headers): ?string
    {
        return $this->header($headers, self::EVENT_ID_HEADER);
    }

    /** @param  array<string, array<int, string|null>>  $headers */
    public function extractEventType(array $headers): string
    {
        return $this->header($headers, self::TOPIC_HEADER) ?? 'unknown';
    }

    /**
     * Webhook bu bağlantının mağazasından mı? Bütün mağazaların webhook'u
     * AYNI uygulama sırrıyla imzalanır; imza mağazayı kanıtlamaz.
     *
     * Peaksite başlığa VİTRİN adresini koyar (özel alan adı olabilir):
     * kalıcı `{slug}.peaksite.io` ya da son sağlık kontrolünde okunan vitrin
     * adresi kabul edilir. Başlık yoksa REDDEDİLİR.
     *
     * @param  array<string, array<int, string|null>>  $headers
     */
    public function webhookSenderMatches(array $headers): bool
    {
        $sender = $this->header($headers, self::SHOP_HEADER);

        if ($sender === null || trim($sender) === '') {
            return false;
        }

        $sender = mb_strtolower(trim($sender));

        foreach ([$this->connection->external_account_id, $this->connection->settings[self::STOREFRONT_HOST_KEY] ?? null] as $own) {
            if (is_string($own) && $own !== '' && hash_equals(mb_strtolower($own), $sender)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Abonelikleri kurar; Peaksite aynı konu + adres varsa mevcut olanı
     * döndürür (tekrar güvenli). `$secret` YOK SAYILIR: imza uygulamanın
     * webhook sırrıyladır.
     */
    public function registerWebhooks(string $deliveryUrl, string $secret): AdapterResult
    {
        $created = [];
        $failed = [];

        foreach (self::WEBHOOK_TOPICS as $topic) {
            try {
                $this->gql(
                    <<<'GQL'
                    mutation WebhookCreate($topic: String!, $sub: WebhookSubscriptionInput!) {
                      webhookSubscriptionCreate(topic: $topic, webhookSubscription: $sub) {
                        webhookSubscription { id }
                        userErrors { field message code }
                      }
                    }
                    GQL,
                    variables: ['topic' => $topic, 'sub' => ['callbackUrl' => $deliveryUrl]],
                    operation: 'WebhookCreate',
                    userErrorPath: 'webhookSubscriptionCreate',
                );

                $created[] = $topic;
            } catch (Throwable $e) {
                $failed[$topic] = $e->getMessage();
            }
        }

        if ($failed !== []) {
            return AdapterResult::failure(
                ErrorClass::VALIDATION,
                'Kurulamayan webhook konuları: '.implode('; ', array_map(
                    static fn (string $topic, string $error): string => $topic.' ('.$error.')',
                    array_keys($failed),
                    $failed,
                )),
            );
        }

        return AdapterResult::success(['created' => $created]);
    }

    /**
     * Mağazanın AKTİF konumları.
     *
     * @return list<array{id: string, name: string, default: bool}>
     */
    public function fetchLocations(): array
    {
        $data = $this->gql(
            'query Locations { locations(first: 50) { edges { node { id name isActive isDefault } } } }',
            operation: 'Locations',
        );

        $out = [];
        foreach ($data['locations']['edges'] ?? [] as $edge) {
            $node = is_array($edge) ? ($edge['node'] ?? null) : null;

            if (is_array($node) && ($node['isActive'] ?? false) === true && is_string($node['id'] ?? null)) {
                $out[] = [
                    'id' => $node['id'],
                    'name' => (string) ($node['name'] ?? $node['id']),
                    'default' => ($node['isDefault'] ?? false) === true,
                ];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------- GraphQL

    /**
     * Tek GraphQL çağrısı. HER yanıt `errors`/`userErrors` için denetlenir
     * (200 başarı değildir). `$idempotent`: Peaksite'ın zorunlu tuttuğu
     * mutation'lar (stok, kargo, iptal) için `Idempotency-Key` — yeniden
     * denemede AYNI anahtar gitsin diye çağıran deneme kimliğini verir.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public function gql(
        string $query,
        array $variables = [],
        string $operation = 'graphql',
        ?string $userErrorPath = null,
        ?string $attemptId = null,
        ?string $idempotencyKey = null,
    ): array {
        $headers = $this->defaultHeaders();

        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = self::idempotencyKey($idempotencyKey);
        }

        $response = $this->client->post(
            endpoint: PeaksiteEndpoints::graphql($this->shopDomain()),
            body: array_filter([
                'query' => $query,
                'variables' => $variables === [] ? null : $variables,
            ], static fn ($v): bool => $v !== null),
            attemptId: $attemptId,
            headers: $headers,
        );

        $response->throw();

        return $this->assertNoGraphqlErrors($response, $operation, $userErrorPath);
    }

    /**
     * Peaksite anahtar biçimi: 8–64 karakter `[A-Za-z0-9_-]`. Uzun ya da
     * başka karakterli girdi özetlenir — aynı girdi daima aynı anahtarı verir.
     */
    public static function idempotencyKey(string $seed): string
    {
        return preg_match('/^[A-Za-z0-9_-]{8,64}$/', $seed) === 1
            ? $seed
            : substr(hash('sha256', $seed), 0, 64);
    }

    /** @return array<string, mixed> */
    private function assertNoGraphqlErrors(Response $response, string $operation, ?string $userErrorPath): array
    {
        /** @var array<string, mixed> $body */
        $body = $response->json() ?? [];

        $errors = $body['errors'] ?? null;

        if (is_array($errors) && $errors !== []) {
            /** @var list<array<string, mixed>> $errors */
            throw new PeaksiteGraphqlException($operation, array_values($errors));
        }

        /** @var array<string, mixed> $data */
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];

        if ($userErrorPath !== null) {
            $userErrors = $data[$userErrorPath]['userErrors'] ?? null;

            if (is_array($userErrors) && $userErrors !== []) {
                /** @var list<array<string, mixed>> $userErrors */
                throw new PeaksiteGraphqlException($operation, array_values($userErrors), isUserError: true);
            }
        }

        return $data;
    }

    // ------------------------------------------------------------- yardımcı

    public function locationGid(): ?string
    {
        $gid = $this->connection->settings[self::LOCATION_KEY] ?? null;

        return is_string($gid) && $gid !== '' ? $gid : null;
    }

    /** Vitrin adresi değiştiyse (özel alan adı bağlandı) bağlantıya yazılır. */
    private function rememberStorefrontHost(mixed $url): void
    {
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        if (! is_string($host) || $host === '') {
            return;
        }

        $host = mb_strtolower($host);

        if (($this->connection->settings[self::STOREFRONT_HOST_KEY] ?? null) === $host) {
            return;
        }

        $this->connection->forceFill(['settings' => [
            ...$this->connection->settings ?? [],
            self::STOREFRONT_HOST_KEY => $host,
        ]])->save();
    }

    /** @return array<string, string> */
    private function defaultHeaders(): array
    {
        $token = $this->secrets()['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new RuntimeException(__('Peaksite erişim anahtarı tanımsız — uygulamayı Peaksite panelinden yeniden aç.'));
        }

        return [self::AUTH_HEADER => $token];
    }

    /** `{slug}.peaksite.io` — kalıcı kimlik; özel alan adına İSTEK ATILMAZ. */
    private function shopDomain(): string
    {
        $domain = $this->connection->external_account_id;

        if (! is_string($domain) || ! PeaksiteAuth::validShopDomain($domain)) {
            throw new RuntimeException(__('Peaksite mağaza adresi (external_account_id) geçersiz — istek atılacak adres bilinmiyor.'));
        }

        return $domain;
    }

    /**
     * Kasadaki sırlar — SİSTEM BAĞLAMINDA (webhook doğrulaması ve kuyruk
     * işinde kiracı bağlamı yoktur; ShopifyAdapter::secrets gerekçesi).
     *
     * @return array<string, mixed>
     */
    private function secrets(): array
    {
        return TenantContext::runAsSystem(function (): array {
            try {
                return app(CredentialVault::class)->read($this->connection);
            } catch (Throwable) {
                return [];
            }
        });
    }

    /** @param  array<string, array<int, string|null>>  $headers */
    private function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $values) {
            if (Str::lower((string) $key) !== $name) {
                continue;
            }

            $value = is_array($values) ? ($values[0] ?? null) : $values;

            return is_string($value) ? $value : null;
        }

        return null;
    }
}
