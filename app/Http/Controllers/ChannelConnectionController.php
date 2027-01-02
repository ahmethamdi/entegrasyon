<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Billing\Actions\EnforceQuota;
use App\Domain\Billing\Enums\QuotaMetric;
use App\Domain\Billing\Exceptions\QuotaExceededException;
use App\Domain\Catalog\Support\ChannelPriceRules;
use App\Domain\Channels\Actions\CheckChannelHealth;
use App\Domain\Channels\Actions\ConnectChannel;
use App\Domain\Channels\Actions\SetOutboundWrite;
use App\Domain\Channels\Adapters\Shopify\ShopifyAdapter;
use App\Domain\Channels\Adapters\Shopify\ShopifyAuth;
use App\Domain\Channels\Certification\ChannelCapability;
use App\Domain\Channels\Certification\ChannelCertification;
use App\Domain\Channels\Contracts\DeclaresConnectionSettings;
use App\Domain\Channels\Contracts\DeclaresMissingAuthorization;
use App\Domain\Channels\Enums\OutboundWrite;
use App\Domain\Channels\Exceptions\AccountAlreadyConnectedException;
use App\Domain\Channels\Exceptions\OutboundWriteLocked;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Registry\AdapterRegistry;
use App\Domain\Channels\Support\ChannelConnectForm;
use App\Domain\Channels\Support\ChannelLogo;
use App\Domain\Channels\Support\StoreUrl;
use App\Domain\Channels\Support\TokenStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Kanal bağlama ekranları — §13 · faz 1.4.
 *
 * DEĞİŞMEZ KURAL — INERTIA'YA MODEL GÖNDERİLMEZ:
 *   Yalnızca görünen alanlar gönderilir. Modeli olduğu gibi paylaşmak
 *   `settings` jsonb'sini ve ilişkili kimlik bilgisi kaydını HTTP yanıtına
 *   koyardı.
 *
 * DEĞİŞMEZ KURAL — YETENEKLER TİP SİSTEMİNDEN OKUNUR:
 *   `AdapterRegistry::capabilitiesFor()` `instanceof Supports*` ile çalışır;
 *   panelde "if type === 'woocommerce'" bloğu YAZILMAZ. Yeni kanal
 *   eklendiğinde bu controller ve Vue tarafı değişmez.
 *
 * Kiracı bağlamı `tenant` ara katmanı tarafından kurulur; tüm sorgular onun
 * scope'u altındadır ve başka kiracının bağlantısı görünmez.
 */
final class ChannelConnectionController extends Controller
{
    public function __construct(
        private readonly AdapterRegistry $registry,
    ) {}

    /** Bağlı kanallar ve sağlık durumları. */
    public function index(): InertiaResponse
    {
        return Inertia::render('Channels/Index', [
            'connections' => ChannelConnection::query()
                // adapter_class DA yüklenir: AdapterRegistry onu okuyarak
                // yetenekleri çözer. Yalnızca code,name seçilirse registry
                // "adapter sınıfı tanımlı değil" der ve yetenekler boş kalır.
                ->with('channelType:code,name,adapter_class')
                // §25 · token rozeti. AKTİF kimlik bilgisi eager-load
                // edilir; N+1 olmasın diye ilişki üzerinden okunur ve
                // YALNIZCA `expires_at` seçilir — şifreli gövde panele
                // HİÇ gitmemelidir (§19 · madde 3). `id` seçilmek
                // zorundadır, yoksa Eloquent ilişkiyi eşleyemez.
                ->with('activeCredential:id,channel_connection_id,expires_at,refresh_expires_at')
                ->orderBy('channel_type_code')
                ->orderBy('label')
                ->get()
                ->map(fn (ChannelConnection $c): array => $this->presentConnection($c))
                ->all(),
        ]);
    }

    /** Bağlama formu. */
    public function create(): InertiaResponse
    {
        return Inertia::render('Channels/Create', [
            'channelTypes' => $this->activeChannelTypes(),
        ]);
    }

    /**
     * Mağazayı bağlar.
     *
     * SESSİZ BAŞARI YOK: sağlık kontrolü geçmezse kullanıcı uyarılır.
     * Bağlantı kaydedilir ama `pending` kalır ve senkron çalışmaz.
     */
    public function store(Request $request, ConnectChannel $connect): Response|RedirectResponse
    {
        // ⚠️ KANAL ÖNCE OKUNUR ama DOĞRULAMA TEK TURDUR.
        //
        // Kural kümesi kanala GÖRE değişir, bu yüzden kod önce ham
        // istekten okunur. Ama iki ayrı `validate()` çağrısı YAPILMAZ:
        // ilki başarısız olunca ikincisi HİÇ koşmaz ve boş bir formu
        // gönderen satıcı hataların YALNIZCA YARISINI görürdü —
        // eksikleri doldurup yeniden gönderir, bu kez ÖTEKİ yarıyı
        // alırdı. `missing_fields_fail_validation` tam olarak bunu
        // korur.
        //
        // Ham kod tanımsızsa alan kuralı üretilemez; o durumda yalnızca
        // taban kurallar koşar ve `channel_type_code` zaten reddedilir.
        $code = (string) $request->input('channel_type_code');

        $rules = [
            'channel_type_code' => [
                'required', 'string',
                Rule::exists('channel_types', 'code')->where('is_active', true),
                // ⚠️ KAPI SUNUCUDA DA VAR — PANEL TEK SAVUNMA DEĞİLDİR.
                //
                // Kanal `is_active = true` yapılıp form tanımı
                // unutulursa doğrudan POST atan bir istek onu BOŞ
                // kimlikle kasaya yazdırırdı: satır `pending` kalır,
                // satıcı bağlantıyı "kurulmuş" sanar ve her çağrı 401
                // alır — anahtar yanlış değil, HİÇ SORULMAMIŞTIR.
                function (string $attribute, mixed $value, \Closure $fail): void {
                    // Uygulama kaydı eksik kanal (Amazon/OTTO/Etsy) yetki
                    // adımında 500'e düşerdi — kapıda Türkçe reddedilir.
                    if (is_string($value) && $value !== '' && ChannelType::isWithheld($value)) {
                        $fail(__('Bu kanal şu an yeni bağlantıya kapalı. Bize info@34devs.com adresinden yazın, birlikte bakalım.'));

                        return;
                    }
                    if (is_string($value) && $value !== '' && ! ChannelConnectForm::isDefined($value)) {
                        $fail(__('Bu kanalın kimlik biçimi panelde tanımlı değil; şu an bağlanamıyor.'));
                    }

                    // Yalnız kendi platformundan kurulan kanal panelden
                    // bağlanmaz — ekran formu göstermiyor; doğrudan POST da
                    // kabul edilmez. (Shopify 5 Kas 2026'dan beri panelden
                    // bağlanır: satıcının kendi uygulaması, ADR-012.)
                    if (is_string($value) && ChannelConnectForm::installOnly($value)) {
                        $fail(__(':channel mağazası panelden değil, uygulama :channel üzerinden kurularak bağlanır.', ['channel' => ucfirst($value)]));
                    }
                },
            ],
            'label' => ['required', 'string', 'max:120'],

            // Hesap kimliği bir alandan gelen kanal (Trendyol) adres
            // SORMAZ; sorsaydı satıcı olmayan bir "mağaza adresi" arardı.
            ...ChannelConnectForm::isDefined($code) && ! ChannelConnectForm::asksStoreUrl($code)
                ? []
                : ['store_url' => ['required', 'string', 'max:255']],

            // ⚠️ ALAN KURALLARI TANIMDAN TÜRETİLİR — ELLE YAZILMAZ.
            // Elle yazılsaydı form ile doğrulama ayrışır: alan sorulur
            // ama reddedilir, ya da hiç sorulmayan bir alan zorunlu
            // tutulur.
            ...ChannelConnectForm::isDefined($code)
                ? ChannelConnectForm::validationRules($code)
                : [],
        ];

        $fields = $request->validate($rules);

        // Uygulaması sunucuda tanımsız kanal bağlanmaz (form zaten göstermez;
        // doğrudan POST da reddedilir) — yoksa satıcı Etsy'nin "bilinmeyen
        // uygulama" sayfasına gider ve geride yarım bağlantı kalırdı.
        if (ChannelConnectForm::isDefined($code) && ! ChannelConnectForm::appConfigured($code)) {
            throw ValidationException::withMessages([
                'channel_type_code' => __('Bu kanal şu an panelden bağlanamıyor. Bize yaz, birlikte kuralım.'),
            ]);
        }

        $storeUrl = $fields['store_url'] ?? null;
        $accountField = ChannelConnectForm::accountField($code);
        $accountId = ChannelConnectForm::accountIdFrom($code, $fields);

        // Hesap kimliği OAuth dönüşünde öğrenilen kanal (Etsy `shop_id`):
        // bağlantı GEÇİCİ kimlikle açılır, callback asıl kimliği yazar.
        //
        // Yarım kalmış önceki deneme (satıcı izin ekranından vazgeçti)
        // SİLİNİR: hiç token almamış satırdır, ama kalsaydı kanal kotasına
        // sayılır ve tek kanal hakkı olan satıcı bir daha bağlanamazdı.
        if (ChannelConnectForm::accountFromOauth($code)) {
            ChannelConnection::query()
                ->where('channel_type_code', $code)
                ->where('external_account_id', 'like', ChannelConnectForm::PENDING_ACCOUNT_PREFIX.'%')
                ->get()
                ->each->delete();

            $accountId = ChannelConnectForm::PENDING_ACCOUNT_PREFIX.Str::uuid()->toString();
        }

        // Hata, satıcının GÖRDÜĞÜ alana yazılır: adres sorulmayan kanalda
        // `store_url` hatası ekranda hiçbir yerde çıkmazdı.
        //
        // Adres de sorulmayan kanalda (Etsy: kimlik OAuth'tan) hata kanal
        // seçim alanına yazılır. 7 Eki 2026 canlıda bulundu: kota hatası
        // `store_url`'e yazılıyordu, Etsy formunda o alan yok — satıcı
        // "Etsy ile bağlan"a basıyor, form sessizce geri dönüyordu.
        $errorKey = $accountField ?? (ChannelConnectForm::asksStoreUrl($code) ? 'store_url' : 'channel_type_code');

        // Shopify'da hesap kimliği `xxx.myshopify.com`'dur; özel alan adı
        // (magazam.com) OAuth'ta KULLANILAMAZ. Bağlantı açılmadan reddedilir —
        // açılsaydı satıcı Shopify'ın hata sayfasına gider ve geride yarım
        // bir `pending` bağlantı kalırdı.
        if ($code === 'shopify') {
            $host = strtolower((string) (parse_url(
                str_contains((string) $storeUrl, '://') ? (string) $storeUrl : 'https://'.$storeUrl,
                PHP_URL_HOST,
            ) ?? ''));

            if (! ShopifyAuth::validShopDomain($host)) {
                throw ValidationException::withMessages([
                    'store_url' => __('Shopify mağaza adresini xxx.myshopify.com biçiminde yaz. Shopify yöneticisinde Ayarlar → Alan adları altında görünür.'),
                ]);
            }

            // Kimlik YALNIZ alan adıdır. `StoreUrl` Woo için yolu da kimliğe
            // katar (alt klasöre kurulu Woo); satıcı adresi panelden
            // kopyalarsa (`…myshopify.com/admin`) kimlik `…/admin` olur ve
            // onay adresi `…/admin/admin/oauth/authorize`'a giderdi.
            $storeUrl = $host;
        }

        // Plan kotası (§13 · Faz 4) — YALNIZCA GERÇEKTEN YENİ mağazada.
        //
        // `ConnectChannel` aynı hesabı `firstOrNew` ile yeniden kullanır
        // ve bu, ANAHTAR YENİLEME akışıdır: yeni bağlantı eklemez.
        // Ayrım yapılmasaydı kotası dolu bir satıcı süresi dolmuş
        // anahtarını güncelleyemez ve kanalı KALICI olarak ölürdü —
        // üstelik tam da ödeme yapmasını istediğimiz anda.
        if ($this->wouldAddNewConnection($code, $storeUrl, $accountId)) {
            try {
                app(EnforceQuota::class)->check(QuotaMetric::CHANNELS);
            } catch (QuotaExceededException $e) {
                throw ValidationException::withMessages([
                    $errorKey => $e->metric->exceededMessage($e->current, $e->limit),
                ]);
            }
        }

        // ⚠️ SIR İLE KİMLİK BURADA AYRIŞIR ve AYRI KOLONLARA GİDER.
        //
        // Sırlar ŞİFRELİ kasaya, kimlik alanları ŞİFRESİZ `settings`
        // kolonuna. Karışsalardı ya token panele Inertia prop'u olarak
        // giderdi (kasa şifrelemesi anlamsızlaşır) ya da adapter
        // `settings` içinde aradığı `location_gid`/`shop_id` değerini
        // BULAMAZ ve bağlantı sonsuza kadar `pending` kalırdı.
        $secrets = $this->pick($fields, ChannelConnectForm::secretFields($code));
        $settings = $this->pick($fields, ChannelConnectForm::identityFields($code));

        // OAuth kanalında sağlık kontrolü HENÜZ çalıştırılmaz: kimlik
        // bilgisi yoktur ve kontrol kimliksiz gider.
        $usesOauth = ChannelConnectForm::usesOauth($code);

        // Kanala özgü son adımı olan kanalda (Shopify satıcı uygulaması)
        // sağlık kontrolünü son adım koşar: ilk anahtar ve depo seçimi
        // ondan ÖNCE gelmelidir, yoksa doğru çift "yanlış" görünürdü.
        $postConnect = ChannelConnectForm::hasPostConnect($code);

        try {
            $connection = $connect->run(
                channelTypeCode: $code,
                label: $fields['label'],
                storeUrl: $storeUrl,
                secrets: $secrets,
                settings: $settings,
                checkHealth: ! $usesOauth && ! $postConnect,
                accountId: $accountId,
            );
        } catch (AccountAlreadyConnectedException $e) {
            // Kısıt ihlalini alan hatasına çevir: kullanıcı 500 değil açıklama görür.
            // İstisna metni hesap kimliğini ve kanal kodunu taşır; satıcıya
            // aynı bilgi çevrilebilir tek cümleyle verilir.
            throw ValidationException::withMessages([$errorKey => __('Bu mağaza başka bir hesaba bağlı.')]);
        } catch (\InvalidArgumentException $e) {
            // Sabit metinli istisnalar (`StoreUrl`, `ConnectChannel`) sözlükte
            // anahtar olarak durur; karşılığı olmayan metin Türkçe kalır.
            throw ValidationException::withMessages([$errorKey => __($e->getMessage())]);
        } catch (Throwable $e) {
            // Veritabanı kısıtı yarışta devreye girdiyse de anlaşılır hata ver.
            if ($this->isAccountUniquenessViolation($e)) {
                throw ValidationException::withMessages([
                    $errorKey => __('Bu mağaza başka bir hesaba bağlı.'),
                ]);
            }

            throw $e;
        }

        // ⚠️ OAUTH KANALINDA AKIŞ BURADA BİTMEZ — SATICI KANALA GİDER.
        //
        // `/channels`'a dönülseydi bağlantı `pending` görünür, satıcı
        // "kaydedildi ama cevap vermedi" uyarısını okur ve anahtarlarını
        // kontrol etmeye çalışırdı — oysa henüz hiçbir anahtar VERMEDİ ve
        // yapması gereken tek şey Etsy'de izni onaylamaktır.
        // ⚠️ YETKİLENDİRME ROTASINA `redirect()->route()` YAPILMAZ.
        //
        // O rota POST'tur ve BİLİNÇLİ olarak öyledir (yan etkisi vardır:
        // oturuma tek kullanımlık sır yazar; GET olsaydı tarayıcı ön
        // yüklemesi el sıkışmayı habersiz başlatır ve satıcının gerçek
        // denemesindeki `state`'i EZERDİ). Yönlendirme ise tarayıcıya
        // GET yaptırır: istek hiçbir rotaya UYMAZ, Laravel geri bounce
        // eder ve satıcı hatasız biçimde forma döner — bağlantı
        // kurulmuş olmasına rağmen HİÇBİR ŞEY OLMAMIŞ görünür.
        //
        // GERÇEK TARAYICI ÇALIŞTIRMASINDA bulundu. Testler göremedi:
        // `assertRedirect` yalnızca ADRESİ karşılaştırır, yönlendirmeyi
        // İZLEMEZ — "yazıldı ≠ çağrılıyor" kuralının bir biçimi.
        //
        // El sıkışmayı bu yüzden AYNI istekte başlatırız; satıcı tek
        // adımda Etsy'ye gider.
        if ($usesOauth) {
            return $this->startOauthHandshake($request, $code, $connection);
        }

        if ($postConnect) {
            return $this->finishPostConnect($code, $connection);
        }

        return redirect('/channels')->with(
            ...$this->connectionFlash($connection),
        );
    }

    /**
     * Sağlık kontrolünü elle tekrar çalıştırır.
     *
     * Kullanıcı anahtarı düzeltti veya mağaza tekrar ayağa kalktı; panelden
     * doğrulamanın yolu bu. Bağlantı iyileşirse `active` olur.
     */
    public function health(
        string $connection,
        CheckChannelHealth $checkHealth,
    ): RedirectResponse {
        // Kiracı scope'u altında aranır: başka kiracının bağlantısı 404.
        $model = ChannelConnection::query()->findOrFail($connection);

        $checked = $checkHealth->run($model);

        return redirect('/channels')->with(
            ...$this->connectionFlash($checked),
        );
    }

    /**
     * Yazma iznini açar/kapatır — ADR-010. Kimlik doğrulaması izin VERMEZ;
     * izin yalnız bu açık eylemle değişir. Doğrulaması bitmemiş kanalda
     * açma `SetOutboundWrite` içinde reddedilir (sunucu tarafı kural).
     */
    public function outbound(
        Request $request,
        string $connection,
        SetOutboundWrite $set,
    ): RedirectResponse {
        // Kiracı scope'u altında aranır: başka kiracının bağlantısı 404.
        $model = ChannelConnection::query()->findOrFail($connection);

        $validated = $request->validate([
            'write' => ['required', Rule::enum(OutboundWrite::class)],
            'enabled' => ['required', 'boolean'],
        ]);

        $write = OutboundWrite::from($validated['write']);
        $enabled = (bool) $validated['enabled'];

        try {
            $set->run($model, $write, $enabled);
        } catch (OutboundWriteLocked) {
            return redirect('/channels')->with('warning', __(
                ':channel için canlı doğrulama tamamlanmadı; :write açılamaz.',
                ['channel' => $model->channelType?->name ?? $model->channel_type_code, 'write' => $write->label()],
            ));
        }

        $replace = ['label' => $model->label, 'write' => $write->label()];

        return redirect('/channels')->with('success', $enabled
            ? __(':label · :write açıldı.', $replace)
            : __(':label · :write kapatıldı.', $replace));
    }

    // ─────────────────────────────────────────────────── yardımcılar

    /**
     * Doğrulanmış değerlerden alan tanımının istediklerini seçer.
     *
     * Doğrudan `$fields` gönderilseydi bir alan yanlış kolona düşerdi:
     * sır `settings`'e, kimlik kasaya. Seçim TANIMDAN yapılır, istekten
     * değil.
     *
     * ⚠️ EKSİK ALAN `null` OLARAK TAŞINMAZ — ATLANIR.
     *
     * Bugün her tanımlı alan `required` olduğu için buraya eksik bir ad
     * GELEMEZ ve iki davranış AYNI sonucu verir; mutasyon turu bunu
     * gösterdi (fark hiçbir testte görünmedi). Ayrım yine de AÇIKÇA
     * yazılır çünkü eşitlik bir TESADÜFE dayanıyor: bir alan yarın
     * isteğe bağlı yapılırsa `?? null` sessizce NULL bir sırrı kasaya
     * yazar ve `access_token = null` ile giden her istek 401 alır —
     * `AUTHENTICATION` KALICI sayılır ve satır "anahtarın yanlış"
     * diyerek ölür, oysa anahtar HİÇ VERİLMEMİŞTİR (`97a7eb7` hata
     * biçimi). Kasadaki NULL, kimliğin YOKLUĞUNDAN daha kötüdür:
     * `ConnectChannel` boş `secrets`'ı hiç yazmaz, ama içi NULL dolu
     * bir dizi "kimlik var" gibi görünür.
     *
     * @param  array<string, mixed>  $values
     * @param  array<int, array<string, mixed>>  $definitions
     * @return array<string, mixed>
     */
    private function pick(array $values, array $definitions): array
    {
        $picked = [];

        foreach ($definitions as $field) {
            $name = $field['name'];

            // Yalnızca GERÇEKTEN gelen değer taşınır.
            if (isset($values[$name])) {
                $picked[$name] = $values[$name];
            }
        }

        return $picked;
    }

    /**
     * El sıkışmayı başlatır ve satıcıyı kanalın onay ekranına yollar.
     *
     * ⚠️ İŞ AYNI CONTROLLER'DA TEKRARLANMAZ, SAHİBİNE DEVREDİLİR.
     * PKCE sırlarının üretimi, oturuma yazılması ve yetkilendirme
     * adresinin kurulması `EtsyOAuthController::redirect()` içinde
     * yaşar; kopyalansaydı iki yer ayrışır ve biri `state`'i oturuma
     * yazmayı unuttuğunda P0-10'un koruduğu doğrulama SESSİZCE devre
     * dışı kalırdı.
     *
     * ⚠️ KANAL ADI UYDURULMAZ. Eşleme kanal eklendikçe BÜYÜR ve tanımsız
     * kanal AÇIKÇA reddedilir — sessizce `/channels`'a dönseydi satıcı
     * bağlantısını kurulmuş sanar ve hiç yetkilendirmezdi.
     *
     * ⚠️ İKİ AKIŞ AYRI CONTROLLER'DADIR ve BİRLEŞTİRİLMEZ. Yüzeyde
     * benzerler ama eBay'de PKCE YOKTUR, istemci kimliği `Authorization:
     * Basic` başlığındadır, gövde form-encoded gider ve `client_id`
     * kasadadır (§13.3). Ortak bir "OAuth controller"a sıkıştırılsalardı
     * o sınıf kanal adına bakan dallarla dolar ve tam olarak bu projenin
     * yasakladığı biçime dönerdi.
     */
    private function startOauthHandshake(
        Request $request,
        string $channelTypeCode,
        ChannelConnection $connection,
    ): Response|RedirectResponse {
        return match ($channelTypeCode) {
            'etsy' => app(EtsyOAuthController::class)->redirect($request, $connection->id),
            'ebay' => app(EbayOAuthController::class)->redirect($request, $connection->id),
            'shopify' => app(ShopifyOAuthController::class)->redirect($request, $connection->id),
            'ideasoft' => app(IdeasoftOAuthController::class)->redirect($request, $connection->id),
            default => throw new \LogicException(
                "`{$channelTypeCode}` OAuth kullandığını bildiriyor ama "
                .'yetkilendirme akışı tanımlı değil.'
            ),
        };
    }

    /**
     * Kanala özgü son adım — işi sahibine devreder (`startOauthHandshake`
     * gerekçesi). Tanımsız kanal AÇIKÇA reddedilir.
     */
    private function finishPostConnect(string $channelTypeCode, ChannelConnection $connection): RedirectResponse
    {
        return match ($channelTypeCode) {
            'shopify' => app(ShopifyOAuthController::class)->connectOwnApp($connection),
            default => throw new \LogicException(
                "`{$channelTypeCode}` kayıt sonrası adım bildiriyor ama adım tanımlı değil."
            ),
        };
    }

    /**
     * Sağlık sonucuna göre flash mesajı.
     *
     * @return array{0: string, 1: string}
     */
    private function connectionFlash(ChannelConnection $connection): array
    {
        if ($connection->health_status === 'healthy') {
            return ['success', __(':label bağlandı ve kanal cevap veriyor.', ['label' => $connection->label])];
        }

        // Hata METNİ burada TEKRARLANMAZ: bağlantı kartı onu zaten gösteriyor.
        // Uzun bir cURL mesajını iki yerde göstermek asıl eylemi ("anahtarları
        // kontrol et") okunmaz hale getiriyordu.
        return ['warning', __(
            ':label kaydedildi ama kanal cevap vermedi — bağlantı beklemede. Aşağıdaki hataya bakıp anahtarları kontrol edin.',
            ['label' => $connection->label],
        )];
    }

    /**
     * Panele gönderilen alanlar — kimlik bilgisi ve `settings` YOK.
     *
     * @return array<string, mixed>
     */
    private function presentConnection(ChannelConnection $connection): array
    {
        // Kendiliğinden yenilenen bağlantıda (Shopify uygulaması) satıcıyı
        // ilgilendiren YENİLEME anahtarının bitişidir; erişim anahtarı 1 saatte
        // dolar ve onu gösterseydik rozet hep "yakında dolacak" derdi.
        $expiresAt = $connection->activeCredential?->refresh_expires_at
            ?? $connection->activeCredential?->expires_at;
        $tokenStatus = TokenStatus::forExpiry($expiresAt);

        return [
            'id' => $connection->id,
            'label' => $connection->label,
            'channel' => $connection->channelType?->name ?? $connection->channel_type_code,
            'channelTypeCode' => $connection->channel_type_code,
            'logo' => ChannelLogo::icon($connection->channel_type_code),
            // Mağaza kimliği alan adıdır; sır değil ve kullanıcı onu tanır.
            'account' => $connection->external_account_id,
            'status' => $connection->status,
            'health' => $connection->health_status,
            'lastHealthyAt' => $connection->last_healthy_at?->toIso8601String(),
            'lastError' => $connection->last_error,
            'connectedAt' => $connection->connected_at?->toIso8601String(),
            'capabilities' => $capabilities = $this->capabilitiesOrEmpty($connection),
            // S15 · satıcıya sade "bu kanalda çalışanlar" — iç durum adı yok,
            // sertifikasyon matrisinden (`ChannelCertification::workingFor`).
            'works' => array_values(array_filter(array_map(
                static fn (ChannelCapability $c): ?string => $c->sellerText() === null ? null : __($c->sellerText()),
                app(ChannelCertification::class)->workingFor((string) $connection->channel_type_code),
            ))),

            // ADR-010 · yazma izinleri — "bağlı" ile "yazabilir" AYRI
            // sorulardır. `writesLocked`: kanal canlı doğrulama kapısında,
            // açma düğmesi çizilmez (sunucu da reddeder).
            //
            // Yalnız kanalın DESTEKLEDİĞİ izinler gelir (Peaksite'ta ürün
            // yayını/iade/soru yok; açılsa da hiçbir şey yazılmazdı). Açık
            // kalmış desteklenmeyen izin yine gelir ki kapatılabilsin.
            // Yetenekler okunamadıysa (adapter kurulamadı) hepsi gösterilir.
            'writes' => $this->supportedWrites($connection, $capabilities),
            'writesLocked' => SetOutboundWrite::isLocked($connection),

            // Fiyat kuralının kısa özeti ("+%15 · ,90 ile bitir"); kural yoksa null.
            'priceRule' => ChannelPricingController::summary(
                app(ChannelPriceRules::class)->forConnection($connection->id),
            ),

            // Bağlantı sonrası ayar ekranı var mı ve zorunlu ayar eksik mi.
            // Ağ çağrısı YOKTUR (`missingConnectionSettings`): liste her
            // açılışta kanala istek atsaydı kota boşa giderdi.
            ...$this->settingsSummary($connection),

            // Çok depolu Shopify mağazasında seçim bekleyen depolar (ad +
            // kimlik — sır değil). Depo seçildiyse ya da kanal Shopify
            // değilse boş: kartta seçim kutusu yalnız gerektiğinde çıkar.
            'locationChoices' => $connection->channel_type_code === 'shopify'
                && ! is_string($connection->settings[ShopifyAdapter::LOCATION_KEY] ?? null)
                    ? array_values($connection->settings[ShopifyOAuthController::LOCATION_CHOICES_KEY] ?? [])
                    : [],

            // §25 · TOKEN ROZETİ — `status`'tan AYRI bir sorudur.
            //
            // `status` kanalın SON cevabını taşır; token ömrü bugün
            // çalışan bir bağlantıda bile yarın dolabilir ve o an hiçbir
            // kolon değişmez. İkisi tek alanda birleştirilseydi ya
            // çalışan bağlantı "bozuk" gösterilir ya da ölmek üzere olan
            // token HİÇ görünmezdi.
            //
            // ⚠️ YALNIZCA DURUM VE TARİH GİDER — kimlik bilgisinin
            // kendisi ASLA (§19 · madde 3): `channel_credentials`
            // şifreli kasadır ve bu dizi Inertia prop'u olarak
            // TARAYICIYA ulaşır.
            // OAuth kanalında izin YOKSA ya da süresi bittiyse "Tekrar dene"
            // anlamsızdır — sağlık kontrolü aynı yetkisiz isteği tekrarlar.
            // Kartta yerine "İzin ver" çıkar ve satıcı kanala yönlendirilir.
            'authorizeUrl' => $this->authorizeUrl($connection, $tokenStatus),

            'tokenStatus' => $tokenStatus?->value,
            'tokenStatusLabel' => $tokenStatus !== null ? __($tokenStatus->label()) : null,
            'tokenExpiresAt' => $expiresAt?->toIso8601String(),
        ];
    }

    /**
     * Yetenek haritası; adapter kurulamıyorsa boş.
     *
     * Bozuk bir adapter sınıfı tüm listeyi 500'e düşürmemeli — bağlantıyı
     * görmek tam da onu düzeltmek için gerekiyor.
     *
     * @return array<string, bool>
     */
    /**
     * @param  array<string, bool>  $capabilities
     * @return array<string, bool>
     */
    private function supportedWrites(ChannelConnection $connection, array $capabilities): array
    {
        $writes = [];

        foreach (OutboundWrite::cases() as $write) {
            $enabled = $connection->{$write->column()} === true;
            $supported = $capabilities === []
                || array_filter($write->capabilities(), static fn (string $c): bool => ($capabilities[$c] ?? false) === true) !== [];

            if ($supported || $enabled) {
                $writes[$write->value] = $enabled;
            }
        }

        return $writes;
    }

    private function capabilitiesOrEmpty(ChannelConnection $connection): array
    {
        try {
            return $this->registry->capabilitiesFor($connection);
        } catch (Throwable $e) {
            // SESSİZCE YUTULMAZ. Bu catch bir görüntüleme korumasıdır, hata
            // gizleme aracı değil: adapter kurulamamasının gerçek nedeni
            // (eksik kolon, tanımsız sınıf) günlüğe yazılır. Geliştirme
            // sırasında tam bu satır, eager-load'da adapter_class'ın
            // seçilmediğini görmemi engellemişti.
            Log::warning('channels.capabilities_unavailable', [
                'connection' => $connection->id,
                'channel_type' => $connection->channel_type_code,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Yeniden izin adresi — yalnızca izin GEREKİYORSA ve kanalın OAuth
     * rotası VARSA (`channels.{kod}.authorize`). Kanal adı kontrol edilmez.
     */
    private function authorizeUrl(ChannelConnection $connection, ?TokenStatus $tokenStatus): ?string
    {
        $route = "channels.{$connection->channel_type_code}.authorize";

        if (! Route::has($route)) {
            return null;
        }

        $neverAuthorized = str_starts_with(
            (string) $connection->external_account_id,
            ChannelConnectForm::PENDING_ACCOUNT_PREFIX,
        );

        return $neverAuthorized || $tokenStatus === TokenStatus::EXPIRED || $this->lacksScopes($connection)
            ? route($route, ['connection' => $connection->id], absolute: false)
            : null;
    }

    /**
     * Token geçerli ama sonradan eklenen bir yetenek için izin eksik.
     *
     * Bozuk adapter kartı 500'e düşürmemeli — gerekçe `capabilitiesOrEmpty`.
     */
    private function lacksScopes(ChannelConnection $connection): bool
    {
        try {
            $adapter = $this->registry->for($connection);
        } catch (Throwable) {
            return false;
        }

        return $adapter instanceof DeclaresMissingAuthorization && $adapter->missingAuthorizationScopes() !== [];
    }

    /**
     * @return array{hasSettings: bool, settingsMissing: int}
     */
    private function settingsSummary(ChannelConnection $connection): array
    {
        try {
            $adapter = $this->registry->for($connection);
        } catch (Throwable) {
            // Gerekçe `capabilitiesOrEmpty`'de günlüğe yazılır.
            return ['hasSettings' => false, 'settingsMissing' => 0];
        }

        if (! $adapter instanceof DeclaresConnectionSettings) {
            return ['hasSettings' => false, 'settingsMissing' => 0];
        }

        return [
            'hasSettings' => true,
            'settingsMissing' => count($adapter->missingConnectionSettings()),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function activeChannelTypes(): array
    {
        return ChannelType::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['code', 'name', 'kind', 'is_active'])
            ->filter(fn (ChannelType $type): bool => $type->isOffered())
            ->values()
            ->map(fn (ChannelType $type): array => [
                'code' => $type->code,
                'name' => $type->name,
                'kind' => $type->kind,
                'logo' => ChannelLogo::icon($type->code),
                // ⚠️ ALAN TANIMI EKRANA GİDER — Vue'da `if (code ===
                // '...')` YAZILMAZ. Yazılsaydı o blok sunucudaki
                // doğrulamadan AYRI yaşar ve biri değiştiğinde form
                // alanı sorar ama doğrulama reddederdi (ya da tersi).
                //
                // `connectable` ARTIK BİR TANIMIN VARLIĞIDIR: kanal
                // `is_active = true` yapılıp form tanımı unutulursa
                // satıcı sebebi görür — `PanelConnectSupport`'un dürüst
                // uyarısının KALICI hâli.
                ...ChannelConnectForm::present($type->code),
            ])
            ->all();
    }

    /**
     * Bu istek GERÇEKTEN yeni bir bağlantı mı açacak?
     *
     * `ConnectChannel` hesabı `(channel_type_code, external_account_id)`
     * ile arar ve bulursa YENİDEN KULLANIR. Kota yalnızca satır sayısını
     * ARTIRACAK istekte uygulanır; anahtar yenileme kotadan etkilenmez.
     *
     * Adres AYNI NORMALLEŞTİRME ile çözülür (`StoreUrl`): şema ve sondaki
     * eğik çizgi atılmadan karşılaştırılsaydı `https://magaza.com/` ile
     * `magaza.com` farklı sanılır ve yeniden bağlama kotaya takılırdı.
     * Ayrıştırılamayan adres burada SESSİZCE geçilir — hatayı
     * `ConnectChannel` zaten alan hatasına çevirir ve iki yerde
     * doğrulamak mesajı ikiye böler.
     */
    private function wouldAddNewConnection(string $channelTypeCode, ?string $storeUrl, ?string $accountId): bool
    {
        // Hesap kimliği `ConnectChannel` ile AYNI biçimde çözülür.
        if ($accountId !== null) {
            $account = trim($accountId);
        } else {
            try {
                $account = StoreUrl::parse($storeUrl ?? '', ChannelConnectForm::apiPath($channelTypeCode))->host;
            } catch (\InvalidArgumentException) {
                return true;
            }
        }

        return ! ChannelConnection::query()
            ->where('channel_type_code', $channelTypeCode)
            ->where('external_account_id', $account)
            ->exists();
    }

    private function isAccountUniquenessViolation(Throwable $e): bool
    {
        return str_contains($e->getMessage(), 'channel_connections_account_unique');
    }
}
