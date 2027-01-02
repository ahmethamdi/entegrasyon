<?php

declare(strict_types=1);

namespace App\Domain\Channels\Support;

use App\Domain\Channels\Adapters\Amazon\AmazonAdapter;
use App\Domain\Channels\Adapters\Amazon\AmazonApp;
use App\Domain\Channels\Adapters\Ciceksepeti\CiceksepetiAdapter;
use App\Domain\Channels\Adapters\Ebay\EbayAdapter;
use App\Domain\Channels\Adapters\Etsy\EtsyApp;
use App\Domain\Channels\Adapters\Hepsiburada\HepsiburadaAdapter;
use App\Domain\Channels\Adapters\Ideasoft\IdeasoftAdapter;
use App\Domain\Channels\Adapters\Idefix\IdefixAdapter;
use App\Domain\Channels\Adapters\Ikas\IkasAdapter;
use App\Domain\Channels\Adapters\Kaufland\KauflandAdapter;
use App\Domain\Channels\Adapters\N11\N11Adapter;
use App\Domain\Channels\Adapters\Otto\OttoApp;
use App\Domain\Channels\Adapters\Pazarama\PazaramaAdapter;
use App\Domain\Channels\Adapters\Peaksite\PeaksiteAuth;
use App\Domain\Channels\Adapters\PrestaShop\PrestaShopAdapter;
use App\Domain\Channels\Adapters\Pttavm\PttavmAdapter;
use App\Domain\Channels\Adapters\Shopier\ShopierAdapter;
use App\Domain\Channels\Adapters\Shopify\ShopifyAdapter;
use App\Domain\Channels\Adapters\Shopify\ShopifyAuth;
use App\Domain\Channels\Adapters\Temu\TemuAdapter;
use App\Domain\Channels\Adapters\Ticimax\TicimaxAdapter;
use App\Domain\Channels\Adapters\Trendyol\TrendyolAdapter;
use App\Domain\Channels\Adapters\Trendyol\TrendyolStorefront;
use App\Domain\Channels\Adapters\Tsoft\TsoftAdapter;
use App\Domain\Channels\Adapters\Wix\WixAdapter;
use InvalidArgumentException;

/**
 * Bağlanma formunun KANAL BAŞINA alan tanımı — TEK KAYNAK.
 *
 * `PanelConnectSupport`'un yerini alır: o sınıf "bu kanal panelden
 * bağlanamıyor" diyen GEÇİCİ bir dürüstlük katmanıydı ve bu sınıf onun
 * cevabını verir — kanal HANGİ alanları ister.
 *
 * ═════════════════════════════════════════════════════════════════════
 * KİMLİK BİÇİMİ KANALIN GERÇEĞİDİR, CONTROLLER'IN DEĞİL
 * ═════════════════════════════════════════════════════════════════════
 * Woo `consumer_key`/`consumer_secret` ister, Trendyol `api_key`/
 * `api_secret`, Shopify TEK bir Admin API token'ı, Etsy ise formdan HİÇ
 * anahtar İSTEMEZ (tarayıcı Etsy'ye yönlendirilir ve token oradan gelir).
 *
 * Bu bilgi burada TEK YERDE toplanır; controller ondan doğrulama kuralı
 * üretir, Vue ondan alan çizer. `if ($code === 'shopify')` YAZILMAZ —
 * projenin "yetenekler tip sisteminden okunur, panelde kanal adı
 * kontrol edilmez" kuralının bağlama formundaki karşılığı. İkiye
 * bölünseydi biri güncellenir, öteki sessizce eski kalırdı: form alanı
 * sorar ama doğrulama reddeder — ya da tersi, form sormaz ama kasaya
 * boş kimlik yazılır ve istek SESSİZCE kimliksiz gider (`97a7eb7`).
 *
 * ─────────────────────────────────────────────────────────────────────
 * ⚠️ İKİ TÜR ALAN VARDIR ve AYRI KOLONLARA GİDER — KARIŞMAZ
 * ─────────────────────────────────────────────────────────────────────
 * **SIR** (`secretFields`) → `channel_credentials`, ŞİFRELİ kasa.
 * **KİMLİK** (`identityFields`) → `channel_connections.settings`,
 * ŞİFRESİZ jsonb ve panele Inertia prop'u olarak GİDER (§19 · madde 4:
 * KİMLİK ≠ SIR).
 *
 * Yön karıştırılırsa iki ayrı felaket olur:
 *   • Sır `settings`'e düşerse tarayıcıda görünür ve kasa şifrelemesinin
 *     tüm anlamı kaybolur.
 *   • Kimlik kasaya düşerse adapter onu `settings` içinde ARAR ve
 *     BULAMAZ: Shopify "konum seçilmedi", Etsy "mağaza seçilmedi" der ve
 *     bağlantı sonsuza kadar `pending` kalır.
 *
 * ─────────────────────────────────────────────────────────────────────
 * ⚠️ ALAN ADLARI SÖZLEŞMEDİR — BEKLENEN METİNLE SINANIR
 * ─────────────────────────────────────────────────────────────────────
 * Sır adları `ChannelHttpClient::BASIC_AUTH_KEY_PAIRS` ve adapter'ların
 * okuduğu anahtarlarla eşleşmek ZORUNDADIR; kimlik adları da
 * `ShopifyAdapter::LOCATION_KEY` / `EtsyAdapter::SHOP_ID_KEY` ile. Bu
 * yüzden sabitler burada YENİDEN YAZILMAZ, adapter'dan OKUNUR: yeniden
 * adlandırma ikisini birlikte taşır. Sır adları için böyle bir sabit
 * yoktur ve `ChannelConnectFormTest` onları beklenen metinle sınar —
 * `ChannelTypeSeeder`'ın yetenek sürüklenmesi hatasının (slice 3.8)
 * aynı biçimi.
 */
final class ChannelConnectForm
{
    /**
     * Hesap kimliği OAuth dönüşünde öğrenilen kanalın GEÇİCİ kimliği
     * (`accountFromOauth`). Callback asıl kimliği (Etsy `shop_id`) yazar;
     * bu önekle kalan bağlantı yetkilendirilmemiştir.
     */
    public const PENDING_ACCOUNT_PREFIX = 'oauth-bekliyor:';

    /**
     * Kanal başına alan tanımları.
     *
     * `oauth` TRUE ise form sır SORMAZ ve kaydettikten sonra satıcıyı
     * kanalın yetkilendirme ekranına YÖNLENDİRİR: akış tersine döner,
     * bağlantı satırı önce açılır ve kimlik ancak satıcı onayladıktan
     * SONRA gelir (`EtsyOAuthController`).
     *
     * @var array<string, array{
     *     secrets: array<int, array{name: string, label: string, hint?: string, masked?: bool, placeholder?: string}>,
     *     identity: array<int, array{name: string, label: string, hint?: string, placeholder?: string, rules?: list<string>, optional?: bool}>,
     *     account?: string,
     *     api_path?: string,
     *     oauth: bool,
     *     help?: string,
     *     steps?: list<string>,
     *     post_connect?: bool,
     *     callback_route?: string,
     *     writes_on_connect?: bool,
     *     install_only?: bool,
     *     wizard_route?: string,
     * }>
     */
    private const CHANNELS = [
        'woocommerce' => [
            'secrets' => [
                ['name' => 'consumer_key', 'label' => 'Consumer key', 'placeholder' => 'ck_...'],
                ['name' => 'consumer_secret', 'label' => 'Consumer secret', 'placeholder' => 'cs_...', 'masked' => true],
            ],
            'identity' => [],
            'oauth' => false,
            // S5 · önerilen yol resmî `/wc-auth/v1/authorize` sihirbazıdır
            // (WooAuthController); elle anahtar girişi kalıcı bağlantıları
            // kapalı mağazalar için YEDEK olarak kalır.
            'wizard_route' => 'channels.woocommerce.authorize',
            'help' => 'WooCommerce yönetiminde Ayarlar → Gelişmiş → REST API '
                .'altından Okuma/Yazma izinli bir anahtar üret.',
        ],

        'trendyol' => [
            'secrets' => [
                ['name' => 'api_key', 'label' => 'API key', 'placeholder' => ''],
                ['name' => 'api_secret', 'label' => 'API secret', 'placeholder' => '', 'masked' => true],
            ],
            'identity' => [
                [
                    'name' => TrendyolAdapter::SELLER_ID_KEY,
                    'label' => 'Satıcı ID (Cari ID)',
                    'placeholder' => '123456',
                    // ⚠️ YALNIZCA RAKAM. Değer İSTEK YOLUNA girer
                    // (`.../sellers/{id}/...`); `../` ya da `?` taşıyan
                    // bir değer isteği başka bir kaynağa yönlendirirdi.
                    'rules' => ['regex:/^[0-9]+$/'],
                    'hint' => 'Aynı sayfadaki "Satıcı ID" değeri. Bütün '
                        .'Trendyol çağrıları bu kimlik üzerinden yapılır.',
                ],
                [
                    'name' => TrendyolAdapter::INTEGRATOR_NAME_KEY,
                    'label' => 'Entegratör adı (isteğe bağlı)',
                    'placeholder' => TrendyolAdapter::DEFAULT_INTEGRATOR_NAME,
                    'optional' => true,
                    // ⚠️ Değer `User-Agent` başlığına girer; satır sonu
                    // ya da denetim karakteri başlık enjeksiyonu olurdu.
                    'rules' => ['regex:/^[A-Za-z0-9]{1,30}$/'],
                    'hint' => 'Boş bırakırsan "SelfIntegration" gönderilir. '
                        .'Trendyol\'a kayıtlı bir entegratör firmasıysan '
                        .'kayıtlı adını yaz; yanlış ad 403 ile reddedilir.',
                ],
                [
                    'name' => TrendyolAdapter::VAT_RATE_KEY,
                    'label' => 'Varsayılan KDV oranı (isteğe bağlı)',
                    'placeholder' => '20',
                    'optional' => true,
                    // Trendyol'un kabul ettiği oranlar; başka değer kalıcı
                    // `VALIDATION` ile reddedilir.
                    'rules' => ['in:0,1,10,20'],
                    'hint' => 'Boş bırakırsan %20. Trendyol 0, 1, 10 ve 20 kabul eder.',
                ],
                [
                    'name' => TrendyolAdapter::DIMENSIONAL_WEIGHT_KEY,
                    'label' => 'Varsayılan desi (isteğe bağlı)',
                    'placeholder' => '1',
                    'optional' => true,
                    'rules' => ['regex:/^[0-9]{1,4}([.,][0-9]{1,2})?$/'],
                    'hint' => 'Boş bırakırsan 1. Desi hacimden hesaplanır (en × boy × '
                        .'yükseklik / 3000), ağırlık değildir; kargo ücretini belirler.',
                ],
                [
                    'name' => TrendyolAdapter::SHIPMENT_ADDRESS_KEY,
                    'label' => 'Sevkiyat adresi kimliği (isteğe bağlı)',
                    'placeholder' => '',
                    'optional' => true,
                    'rules' => ['regex:/^[0-9]+$/'],
                    'hint' => 'Boş bırakırsan Trendyol\'daki varsayılan sevkiyat adresin kullanılır.',
                ],
                [
                    'name' => TrendyolAdapter::RETURNING_ADDRESS_KEY,
                    'label' => 'İade adresi kimliği (isteğe bağlı)',
                    'placeholder' => '',
                    'optional' => true,
                    'rules' => ['regex:/^[0-9]+$/'],
                    'hint' => 'Boş bırakırsan Trendyol\'daki varsayılan iade adresin kullanılır.',
                ],
                [
                    'name' => TrendyolAdapter::STOREFRONT_KEY,
                    'label' => 'Ülke mağazası kodu (isteğe bağlı)',
                    'placeholder' => '',
                    'optional' => true,
                    'rules' => [TrendyolStorefront::RULE],
                    'hint' => 'Türkiye mağazası için boş bırak. Yurt dışı mağazası: SA, AE, KW, RO, DE, GR, SK ya da CZ. '
                        .'Her ülke ayrı bir bağlantıdır; fiyat o ülkenin para biriminde girilir.',
                    // Gerçek hesapta denenene kadar formda görünmez.
                    'enabled_by' => 'services.trendyol.storefronts',
                ],
            ],
            // ⚠️ HESAP KİMLİĞİ SATICI ID'SİDİR — MAĞAZA ADRESİ SORULMAZ.
            //
            // Trendyol'da tek bir API adresi vardır ve bütün satıcılar
            // onu paylaşır. Adres sorulup host'u hesap kimliği yapılsaydı
            // her Trendyol satıcısı aynı `external_account_id`'ye düşer
            // ve `(type, account)` tekilliği İKİNCİ satıcıyı "bu mağaza
            // başka bir hesaba bağlı" diye reddederdi. Üstelik adres
            // Woo ayrıştırıcısından geçip sonuna `/wp-json/wc/v3`
            // ekleniyordu — panelden bağlanan Trendyol hiç çalışamazdı.
            'account' => TrendyolAdapter::SELLER_ID_KEY,
            // Aynı satıcı ID'si birden çok ülkede geçerlidir; kod kimliğe
            // eklenmeseydi ikinci ülke birincinin anahtarını ve ayarını ezerdi.
            'account_suffix' => TrendyolAdapter::STOREFRONT_KEY,
            'oauth' => false,
            'help' => 'Trendyol Satıcı Paneli → Hesap Bilgilerim → Entegrasyon '
                .'Bilgileri altındaki API anahtarı, gizli anahtar ve satıcı ID.',
        ],

        'hepsiburada' => [
            // Resmî dokümana göre (6 Eki 2026): Basic auth = merchantId +
            // Servis Anahtarı, `User-Agent` = HB'ye kayıtlı entegratör
            // kullanıcı adı. Eski kullanıcı adı/parola çifti 15 Ağu 2024'te
            // kapandı. Kanal hâlâ `is_active = false`: gerçek hesapla
            // sınanmadı.
            'secrets' => [
                [
                    'name' => HepsiburadaAdapter::SERVICE_KEY_SECRET,
                    'label' => 'Servis Anahtarı',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'Satıcı paneli → Bilgilerim → Entegrasyon → Entegratör '
                        .'Bilgileri → Entegratörlerim → "Servis Anahtarı".',
                ],
            ],
            'identity' => [
                [
                    'name' => HepsiburadaAdapter::MERCHANT_ID_KEY,
                    'label' => 'Merchant ID',
                    'placeholder' => '00000000-0000-0000-0000-000000000000',
                    // ⚠️ Değer İSTEK YOLUNA girer (`/merchantid/{id}`); yalnız
                    // GUID biçimi kabul edilir.
                    'rules' => ['regex:/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/'],
                    'hint' => 'Satıcı panelindeki mağaza kimliği (GUID). Bütün '
                        .'Hepsiburada çağrıları bu kimlik üzerinden yapılır.',
                ],
                [
                    'name' => HepsiburadaAdapter::INTEGRATOR_KEY,
                    'label' => 'Entegratör kullanıcı adı',
                    'placeholder' => 'firma_dev',
                    // ⚠️ Değer `User-Agent` başlığına girer; satır sonu ya da
                    // denetim karakteri başlık enjeksiyonu olurdu.
                    'rules' => ['regex:/^[A-Za-z0-9_.\-]{1,64}$/'],
                    'hint' => 'Hepsiburada\'nın entegratör yetkilendirmesinde verdiği '
                        .'kullanıcı adı. Her istekte gönderilir; yanlışsa istekler reddedilir.',
                ],
                [
                    'name' => HepsiburadaAdapter::ENVIRONMENT_KEY,
                    'label' => 'Ortam (test / canli)',
                    'placeholder' => HepsiburadaAdapter::ENVIRONMENT_LIVE,
                    'optional' => true,
                    'rules' => ['in:'.HepsiburadaAdapter::ENVIRONMENT_TEST.','.HepsiburadaAdapter::ENVIRONMENT_LIVE],
                    'hint' => 'Hepsiburada yetkiyi önce test ortamında verir. Test '
                        .'bilgileriyle bağlanıyorsan "test" yaz; boş bırakırsan canlı.',
                ],
            ],
            'account' => HepsiburadaAdapter::MERCHANT_ID_KEY,
            'oauth' => false,
            'help' => 'Önce satıcı panelinden entegratör yetkilendirme talebi aç '
                .'(Yardım Merkezi → Talepler → "API ENTEGRASYON – API Entegratör '
                .'Yetkilendirme İşlemleri"). Gelen bilgilerle bağlan.',
        ],

        'ikas' => [
            // SATICININ KENDİ ÖZEL UYGULAMASI (8 Eki 2026): Partner onayı
            // gerekmez. Çift kasaya gider; erişim anahtarı bağlanırken
            // `client_credentials` ile alınır (`token_exchange`).
            'secrets' => [
                [
                    'name' => IkasAdapter::CLIENT_ID_SECRET,
                    'label' => 'Client ID',
                    'placeholder' => '',
                ],
                [
                    'name' => IkasAdapter::CLIENT_SECRET_SECRET,
                    'label' => 'Client Secret',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'ikas bu değeri yalnız bir kez gösterir. Kaybettiysen yeni bir özel uygulama aç.',
                ],
            ],
            'identity' => [
                [
                    'name' => IkasAdapter::STORE_NAME_KEY,
                    'label' => 'Mağaza adı',
                    'placeholder' => 'magazam',
                    // Alt alan adıdır (`{ad}.myikas.com`); sağlık kontrolü
                    // ikas'ın döndürdüğü mağaza adıyla karşılaştırır.
                    'rules' => ['regex:/^[a-z0-9][a-z0-9\-]{0,62}$/'],
                    'hint' => 'Panel adresindeki ad: magazam.myikas.com ise "magazam".',
                ],
                [
                    'name' => IkasAdapter::CURRENCY_KEY,
                    'label' => 'Mağaza para birimi (isteğe bağlı)',
                    'placeholder' => IkasAdapter::DEFAULT_CURRENCY,
                    'optional' => true,
                    'rules' => ['in:TRY,EUR,USD,GBP'],
                    'hint' => 'Boş bırakırsan TRY. Fiyatlar bu para birimiyle gönderilir.',
                ],
            ],
            'account' => IkasAdapter::STORE_NAME_KEY,
            'oauth' => false,
            'token_exchange' => true,
            'help' => 'ikas panelinde Uygulamalar → Uygulamalarım → Özel Uygulamalar → '
                .'Standart Uygulama ile bir uygulama oluştur; ürün, sipariş ve stok için '
                .'okuma/yazma izni ver. Çıkan Client ID ve Client Secret\'ı buraya yapıştır.',
        ],

        'ideasoft' => [
            // MAĞAZANIN KENDİ API KAYDI (OAuth 2, 2 Oca 2027): çift kasaya
            // gider, erişim anahtarını `IdeasoftOAuthController` alır.
            'secrets' => [
                [
                    'name' => IdeasoftAdapter::CLIENT_ID_SECRET,
                    'label' => 'Client ID',
                    'placeholder' => '',
                ],
                [
                    'name' => IdeasoftAdapter::CLIENT_SECRET_SECRET,
                    'label' => 'Client Secret',
                    'placeholder' => '',
                    'masked' => true,
                ],
            ],
            'identity' => [
                [
                    'name' => IdeasoftAdapter::DOMAIN_KEY,
                    'label' => 'Mağaza alan adı',
                    'placeholder' => 'magazam.myideasoft.com',
                    // Değer istek ADRESİNE girer; yalnız alan adı.
                    'rules' => ['regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i'],
                    'hint' => 'Mağazanın açıldığı alan adı, https:// olmadan.',
                ],
                [
                    'name' => IdeasoftAdapter::CURRENCY_KEY,
                    'label' => 'Mağaza para birimi (isteğe bağlı)',
                    'placeholder' => IdeasoftAdapter::DEFAULT_CURRENCY,
                    'optional' => true,
                    'rules' => ['in:TRY,EUR,USD,GBP'],
                    'hint' => 'Boş bırakırsan TRY. Fiyatlar bu para birimiyle gönderilir.',
                ],
            ],
            'account' => IdeasoftAdapter::DOMAIN_KEY,
            'oauth' => true,
            'help' => 'IdeaSoft panelinde mağazan için bir API kaydı açarsın, sonra IdeaSoft\'un onay ekranında izin verirsin.',
            // `:callback` ekranda bu rotanın tam adresiyle dolar.
            'callback_route' => 'channels.ideasoft.callback',
            'steps' => [
                'IdeaSoft panelinde Entegrasyonlar → API → Ekle\'ye gir.',
                'Redirect URL alanına şunu aynen yapıştır: :callback',
                'Ürün, sipariş ve kargo firması okuma ile ürün ve sipariş güncelleme izinlerini seçip kaydet.',
                'Çıkan Client ID ve Client Secret\'ı mağaza alan adınla birlikte aşağıdaki forma gir; açılan IdeaSoft sayfasında izin ver.',
            ],
        ],

        'tsoft' => [
            // MAĞAZAYA ÖZEL ANAHTAR (2 Oca 2027): çift kasaya gider, 24
            // saatlik erişim anahtarı bağlanırken alınır (`token_exchange`).
            'secrets' => [
                [
                    'name' => TsoftAdapter::CLIENT_ID_SECRET,
                    'label' => 'Client ID',
                    'placeholder' => '',
                ],
                [
                    'name' => TsoftAdapter::CLIENT_SECRET_SECRET,
                    'label' => 'Client Secret',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'T-Soft bu değeri yalnız bir kez gösterir. Kaybettiysen yeni bir anahtar oluştur.',
                ],
            ],
            'identity' => [
                [
                    'name' => TsoftAdapter::DOMAIN_KEY,
                    'label' => 'Mağaza alan adı',
                    'placeholder' => 'magazam.tsoft.biz',
                    // Değer istek ADRESİNE girer; yalnız alan adı.
                    'rules' => ['regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i'],
                    'hint' => 'Mağazanın açıldığı alan adı, https:// olmadan.',
                ],
                [
                    'name' => TsoftAdapter::CURRENCY_KEY,
                    'label' => 'Mağaza para birimi (isteğe bağlı)',
                    'placeholder' => TsoftAdapter::DEFAULT_CURRENCY,
                    'optional' => true,
                    'rules' => ['in:TRY,EUR,USD,GBP'],
                    'hint' => 'Boş bırakırsan TRY. Fiyatlar bu para birimiyle gönderilir.',
                ],
            ],
            'account' => TsoftAdapter::DOMAIN_KEY,
            'oauth' => false,
            'token_exchange' => true,
            'help' => 'T-Soft panelinde mağazana özel bir API anahtarı oluşturursun. T-Soft anahtarı yalnız izin verdiğin IP adreslerinden kabul eder; adres aşağıdaki adımlarda.',
            'steps' => [
                'T-Soft panelinde Ayarlar → Kullanıcılar ve İzinler → API Erişimi sayfasında yeni anahtar oluştur; Client ID ve Client Secret\'ı kopyala.',
                'Anahtarın "Ağ kısıtı" kartına 34Pazar sunucusunun IP adresini ekle: :ip',
                'Kapsamları seç: ürün okuma ve yazma, ürün fiyatı yazma, stok okuma ve yazma, sipariş okuma, sipariş durumu yazma, kargo okuma.',
                'Değerleri mağaza alan adınla birlikte aşağıdaki forma gir. Bağlandıktan sonra ayarlardan iptal ve kargo durumlarını seç.',
            ],
        ],

        'ticimax' => [
            // Mağaza alan adı + panelden üretilen WS yetki kodu (8 Eki 2026).
            // Partner onayı yok; servisler mağazanın kendi alan adında.
            'secrets' => [
                [
                    'name' => TicimaxAdapter::AUTH_CODE_SECRET,
                    'label' => 'WS yetki kodu',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'Ticimax yönetim panelinde "WS Yetki Kodu Yönetimi" sayfasından oluştur. Kod süresizdir; sızarsa panelden sil.',
                ],
            ],
            'identity' => [
                [
                    'name' => TicimaxAdapter::DOMAIN_KEY,
                    'label' => 'Mağaza alan adı',
                    'placeholder' => 'www.magazam.com',
                    // Değer istek ADRESİNE girer; yalnız alan adı kabul edilir
                    // (şema, yol, port yok).
                    'rules' => ['regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i'],
                    'hint' => 'Mağazanın açıldığı alan adı, https:// olmadan.',
                ],
                [
                    'name' => TicimaxAdapter::CURRENCY_KEY,
                    'label' => 'Mağaza para birimi (isteğe bağlı)',
                    'placeholder' => TicimaxAdapter::DEFAULT_CURRENCY,
                    'optional' => true,
                    'rules' => ['in:TRY,EUR,USD,GBP'],
                    'hint' => 'Boş bırakırsan TRY. Fiyatlar bu para birimiyle gönderilir.',
                ],
            ],
            'account' => TicimaxAdapter::DOMAIN_KEY,
            'oauth' => false,
            'help' => 'Ticimax panelinde WS yetki kodu oluştur ve mağaza alan adınla birlikte gir. '
                .'Web servis erişimi paketinde kapalıysa Ticimax destekten açtırman gerekir.',
        ],

        'wix' => [
            // SATICININ KENDİ API ANAHTARI: ortak başvurusu ve OAuth yok.
            'secrets' => [
                [
                    'name' => WixAdapter::API_KEY_SECRET,
                    'label' => 'API anahtarı',
                    'placeholder' => '',
                    'masked' => true,
                    // Wix anahtarı 255 karakteri aşabilir; kesilen anahtar 401 alırdı.
                    'max' => 4096,
                    'hint' => 'Wix anahtarı yalnız bir kez gösterir. Kaybettiysen yenisini oluştur.',
                ],
            ],
            'identity' => [
                [
                    'name' => WixAdapter::SITE_ID_KEY,
                    'label' => 'Site kimliği (Site ID)',
                    'placeholder' => '',
                    'rules' => ['uuid'],
                    'hint' => 'Wix panelinde siteni aç. Adres çubuğunda /dashboard/ sonrasındaki uzun kod.',
                ],
                [
                    'name' => WixAdapter::CURRENCY_KEY,
                    'label' => 'Mağaza para birimi',
                    'placeholder' => 'EUR',
                    'rules' => ['regex:/^[A-Z]{3}$/'],
                    'hint' => 'Wix mağazanın para birimi, üç harf: TRY, EUR, USD. Farklıysa bağlantı açılmaz.',
                ],
            ],
            'account' => WixAdapter::SITE_ID_KEY,
            'oauth' => false,
            'help' => 'Wix hesabında bir API anahtarı oluşturup buraya yapıştır. Mağazanın Wix Catalog V3 kullanması gerekir.',
            'steps' => [
                'manage.wix.com/account/api-keys adresini aç. Sayfayı hesap sahibi açabilir; Wix telefonuna kod gönderebilir.',
                'Yeni anahtar oluştur, ad olarak "34Pazar" yaz.',
                'İzinlerden Wix Stores ve eCommerce izinlerini seç. Ürün, stok, maliyet ve siparişi okuma ile yazma birlikte açık olmalı.',
                'Site erişiminde mağazanın bulunduğu siteyi seç ve anahtarı oluştur.',
                'Anahtarı ve site kimliğini aşağıdaki forma yapıştır.',
                'Wix mağaza ayarlarında stoğun sipariş verildiğinde düşmesini seç ("When the order is placed").',
            ],
        ],

        'shopier' => [
            // Kişisel erişim anahtarı (PAT). Mağaza adı hesap çıpasıdır;
            // sağlık kontrolü anahtarın gerçek mağazasıyla karşılaştırır.
            'secrets' => [
                [
                    'name' => ShopierAdapter::TOKEN_SECRET,
                    'label' => 'Kişisel erişim anahtarı',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'Shopier anahtarı yalnız bir kez gösterir. Kaybettiysen yenisini oluştur.',
                ],
            ],
            'identity' => [
                [
                    'name' => ShopierAdapter::SHOP_KEY,
                    'label' => 'Mağaza adı',
                    'placeholder' => 'magazam',
                    'rules' => ['regex:/^[a-z0-9][a-z0-9._-]{0,99}$/'],
                    'hint' => 'Mağaza adresinin son kısmı, küçük harfle: shopier.com/magazam için magazam.',
                ],
                [
                    'name' => ShopierAdapter::CURRENCY_KEY,
                    'label' => 'Mağaza para birimi (isteğe bağlı)',
                    'placeholder' => ShopierAdapter::DEFAULT_CURRENCY,
                    'optional' => true,
                    'rules' => ['in:TRY,USD,EUR'],
                    'hint' => 'Boş bırakırsan TRY. Fiyatlar bu para birimiyle gönderilir.',
                ],
            ],
            'account' => ShopierAdapter::SHOP_KEY,
            'oauth' => false,
            'help' => 'Shopier hesabında kişisel erişim anahtarı oluşturup mağaza adınla birlikte girersin.',
            'steps' => [
                'Shopier hesabında iki adımlı doğrulamayı aç; anahtar oluşturmak için gerekli.',
                'Hesap ayarlarında Kişisel Erişim Anahtarı bölümünden yeni anahtar oluştur ve kopyala.',
                'Anahtarı mağaza adınla birlikte aşağıdaki forma gir.',
            ],
        ],

        'prestashop' => [
            // Mağaza adresi + webservice anahtarı (2 Oca 2027).
            'api_path' => PrestaShopAdapter::API_PATH,
            'secrets' => [
                [
                    'name' => PrestaShopAdapter::KEY_SECRET,
                    'label' => 'Webservice anahtarı',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'PrestaShop panelinde Gelişmiş Parametreler → Webservice sayfasında oluşturulan 32 karakterlik anahtar.',
                ],
            ],
            'identity' => [
                [
                    'name' => PrestaShopAdapter::SHOP_ID_KEY,
                    'label' => 'Mağaza kimliği (isteğe bağlı)',
                    'placeholder' => '1',
                    'optional' => true,
                    'rules' => ['regex:/^[1-9][0-9]{0,8}$/'],
                    'hint' => 'Yalnız çok mağazalı PrestaShop kurulumunda gerekir. Tek mağazan varsa boş bırak.',
                ],
                [
                    'name' => PrestaShopAdapter::CANCEL_STATES_KEY,
                    'label' => 'Ek iptal durumları (isteğe bağlı)',
                    'placeholder' => '15,18',
                    'optional' => true,
                    'rules' => ['regex:/^[1-9][0-9]{0,8}( *, *[1-9][0-9]{0,8})*$/'],
                    'hint' => 'Kendi eklediğin iptal durumlarının kimlikleri, virgülle. Yazmadığın özel durumda stok geri eklenmez.',
                ],
                [
                    'name' => PrestaShopAdapter::RETURN_STATES_KEY,
                    'label' => 'Ek iade durumları (isteğe bağlı)',
                    'placeholder' => '19',
                    'optional' => true,
                    'rules' => ['regex:/^[1-9][0-9]{0,8}( *, *[1-9][0-9]{0,8})*$/'],
                    'hint' => 'Kendi eklediğin iade durumlarının kimlikleri, virgülle. Bu durumda siparişin bütün kalemleri stoğa döner.',
                ],
            ],
            'oauth' => false,
            'help' => 'PrestaShop panelinde webservice\'i aç, bir anahtar oluştur ve mağaza adresinle birlikte gir. Mağaza https ile açılmalı.',
            'steps' => [
                'PrestaShop panelinde Gelişmiş Parametreler → Webservice sayfasını aç ve webservice\'i etkinleştir.',
                'Yeni anahtar ekle ve "Oluştur" ile 32 karakterlik anahtarı üret.',
                'Görüntüleme (GET) izni ver: configurations, currencies, products, combinations, product_options, product_option_values, stock_availables, orders, order_states, order_carriers, carriers.',
                'Değiştirme (PUT) izni ver: products, combinations, stock_availables, order_carriers. Ekleme (POST) izni ver: order_histories.',
                'PrestaShop 8 ve sonrasında products, combinations ve order_carriers için PATCH iznini de işaretle; fiyat yazarken ürünün öteki alanlarına dokunulmaz.',
                'Anahtarı kaydet ve buraya yapıştır.',
            ],
        ],

        'n11' => [
            // Mağaza bazlı appKey + appSecret, başlıkta (8 Eki 2026). Partner
            // onayı yok. ⚠️ Adlar `api_key`/`api_secret` DEĞİL: o çift
            // `ChannelHttpClient`'ta Basic auth'a çevrilirdi.
            'secrets' => [
                [
                    'name' => N11Adapter::APP_KEY_SECRET,
                    'label' => 'API anahtarı (appKey)',
                    'placeholder' => '',
                    'hint' => 'Satıcı Ofisi (so.n11.com) → Hesabım → API Hesapları → Yeni Hesap Oluştur. Anahtar ekranda görünür.',
                ],
                [
                    'name' => N11Adapter::APP_SECRET_SECRET,
                    'label' => 'API şifresi (appSecret)',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'N11 API şifresini ekranda göstermez, hesabının e-posta adresine gönderir.',
                ],
            ],
            'identity' => [
                [
                    'name' => N11Adapter::SELLER_NAME_KEY,
                    'label' => 'n11 mağaza adı',
                    'placeholder' => 'magazam',
                    // Yalnız hesap kimliği; istek adresine ya da başlığa GİRMEZ.
                    'rules' => ['regex:/^[\pL\pN][\pL\pN ._\-]{1,63}$/u'],
                    'hint' => 'n11\'deki mağaza adın. Bağlantıyı ayırt etmek için kullanılır; tek API adresini bütün satıcılar paylaşır.',
                ],
            ],
            'account' => N11Adapter::SELLER_NAME_KEY,
            'oauth' => false,
            'help' => 'n11 Satıcı Ofisi → Hesabım → API Hesapları\'ndan bir API hesabı oluştur. '
                .'Anahtarı ekrandan, şifreyi e-postandan alıp buraya gir. n11depom ürün ve siparişleri bu bağlantıya gelmez.',
        ],

        'pazarama' => [
            // Mağaza bazlı clientId + clientSecret (8 Eki 2026), partner onayı
            // yok. Çift kasaya gider; 1 saatlik erişim anahtarı bağlanırken
            // `client_credentials` ile alınır (`token_exchange`). Adlar ikas'la
            // aynı ve `ChannelHttpClient`'ın Basic auth çiftleri arasında YOK.
            'secrets' => [
                [
                    'name' => PazaramaAdapter::CLIENT_ID_SECRET,
                    'label' => 'Client ID',
                    'placeholder' => '',
                ],
                [
                    'name' => PazaramaAdapter::CLIENT_SECRET_SECRET,
                    'label' => 'Client Secret',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'Pazarama bu değeri yalnız bir kez gösterir. Yeni anahtar üretirsen eskisi hemen geçersiz olur.',
                ],
            ],
            'identity' => [
                [
                    'name' => PazaramaAdapter::SELLER_NAME_KEY,
                    'label' => 'Pazarama mağaza adı',
                    'placeholder' => 'magazam',
                    // Yalnız hesap kimliği; istek adresine ya da başlığa GİRMEZ.
                    'rules' => ['regex:/^[\pL\pN][\pL\pN ._\-]{1,63}$/u'],
                    'hint' => 'Pazarama\'daki mağaza adın. Bağlantıyı ayırt etmek için kullanılır; tek API adresini bütün satıcılar paylaşır.',
                ],
                [
                    'name' => PazaramaAdapter::SECRET_CREATED_AT_KEY,
                    'label' => 'API anahtarının üretildiği gün (isteğe bağlı)',
                    'placeholder' => 'YYYY-AA-GG',
                    'optional' => true,
                    'rules' => ['date_format:Y-m-d', 'before_or_equal:today'],
                    'hint' => 'Pazarama API şifresi üretildiği günden 365 gün sonra geçersiz olur. Günü yazarsan bitişe 14 gün kala uyarırız.',
                ],
            ],
            'account' => PazaramaAdapter::SELLER_NAME_KEY,
            'oauth' => false,
            'token_exchange' => true,
            'help' => 'Pazarama satıcı panelinde (isortagim.pazarama.com) Hesabım → Hesap Bilgileri → '
                .'Entegrasyon Bilgileri → "Yeni API Key Üret" ile Client ID ve Client Secret üret ve buraya gir.',
        ],

        'amazon' => [
            // 34Pazar SP-API uygulaması; satıcı Seller Central'dan yetki verir.
            // Hesap kimliği (`selling_partner_id`) yetki dönüşünde gelir.
            'secrets' => [],
            'identity' => [
                [
                    'name' => AmazonAdapter::MARKETPLACE_KEY,
                    'label' => 'Pazar (de / tr)',
                    'placeholder' => 'de',
                    'rules' => ['in:de,tr'],
                    'hint' => 'Amazon.de için de, Amazon.com.tr için tr. Her pazar ayrı bağlantıdır.',
                ],
            ],
            'oauth' => true,
            'account_from_oauth' => true,
            'app_configured' => [AmazonApp::class, 'configured'],
            'help' => 'Kaydettikten sonra Seller Central\'ın izin ekranına yönlendirileceksin. '
                .'Şifre ya da anahtar girmezsin; izni Amazon üzerinden verirsin.',
        ],

        'otto' => [
            // 34Pazar OTTO uygulaması (Service Partner). Satıcı uygulamayı OTTO
            // Partner Connect'te KURAR; anahtar girmez. Kurulum kimliği OAuth
            // dönüşünde gelir (`OttoOAuthController`).
            'secrets' => [],
            'identity' => [],
            'oauth' => true,
            'account_from_oauth' => true,
            'app_configured' => [OttoApp::class, 'configured'],
            'help' => 'Önce OTTO Partner Connect\'te (portal.otto.market) 34Pazar uygulamasını kur. '
                .'Sonra burada kaydedip "Yetkilendir"e bas; OTTO hesabınla giriş yaptığında bağlantı tamamlanır.',
        ],

        'idefix' => [
            // API Key + API Secret → `X-API-KEY: base64(key:secret)` (24 Eki
            // 2026, developer.idefix.com "Authorization"). Adlar `api_key`/
            // `api_secret` DEĞİL: o çift `ChannelHttpClient`'ta Basic auth'a
            // çevrilirdi.
            'secrets' => [
                [
                    'name' => IdefixAdapter::API_KEY_SECRET,
                    'label' => 'API Key',
                    'placeholder' => '',
                ],
                [
                    'name' => IdefixAdapter::API_SECRET_SECRET,
                    'label' => 'API Secret Key',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'İdefix bu iki bilgiyi satıcı hesabındaki e-posta adresine gönderir. Canlı ve test ortamının bilgileri farklıdır; canlı bilgileri gir.',
                ],
            ],
            'identity' => [
                [
                    'name' => IdefixAdapter::VENDOR_ID_KEY,
                    'label' => 'İdefix Satıcı ID',
                    'placeholder' => '12345',
                    // ⚠️ YALNIZCA RAKAM: değer istek ADRESİNE girer (`/oms/{vendorId}/list`).
                    'rules' => ['regex:/^[0-9]{1,20}$/'],
                    'hint' => 'Satıcı paneli → Hesap Bilgilerim → Entegrasyon Bilgileri sayfasındaki Satıcı ID.',
                ],
            ],
            'account' => IdefixAdapter::VENDOR_ID_KEY,
            'oauth' => false,
            'help' => 'İdefix satıcı panelinde Hesap Bilgilerim → Entegrasyon Bilgileri → "Yeni API Oluştur" ile API bilgilerini al ve buraya gir. '
                .'Bu sürüm İdefix\'teki onaylı ürünlerinin stok ve fiyatını yönetir, siparişleri ve iadeleri alır; kargo İdefix anlaşmasıyla İdefix panelinden yürür.',
        ],

        'temu' => [
            // Mağaza numarası hesap çıpasıdır; sağlık kontrolü token'ın
            // gerçek mağazasıyla karşılaştırır.
            'secrets' => [
                [
                    'name' => TemuAdapter::APP_KEY_SECRET,
                    'label' => 'App Key',
                    'placeholder' => '',
                    'masked' => false,
                    'hint' => 'Temu Partner Platform\'daki uygulamanın App Key\'i. AB bölgesi için açılmış uygulama olmalı.',
                ],
                [
                    'name' => TemuAdapter::APP_SECRET_SECRET,
                    'label' => 'App Secret',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'Aynı uygulamanın App Secret\'ı.',
                ],
                [
                    'name' => TemuAdapter::TOKEN_SECRET,
                    'label' => 'Erişim token\'ı',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'Seller Center\'da uygulamayı yetkilendirdiğinde verilen token. Süresi dolunca yenisini burada gir.',
                ],
            ],
            'identity' => [
                [
                    'name' => TemuAdapter::MALL_ID_KEY,
                    'label' => 'Mağaza numarası (Mall ID)',
                    'placeholder' => '',
                    'rules' => ['regex:/^[1-9]\d{0,18}$/'],
                    'hint' => 'Temu mağazanın numarası. Token\'ın ait olduğu mağazayla aynı olmalı.',
                ],
                [
                    'name' => TemuAdapter::COUNTRY_KEY,
                    'label' => 'Mağaza ülkesi',
                    'placeholder' => 'TR',
                    'rules' => ['in:TR,DE,AT,BE,BG,DK,ES,FI,FR,GB,GR,HR,IE,IT,LT,NL,PL,PT,RO,SE,SI,SK'],
                    'hint' => 'Büyük harfle iki harfli ülke kodu: TR, DE, AT, FR… Fiyatlar bu ülkenin para biriminde gönderilir. Çekya ve Macaristan desteklenmiyor.',
                ],
            ],
            'account' => TemuAdapter::MALL_ID_KEY,
            'oauth' => false,
            'help' => 'Temu\'nun yerel satıcı (Local) mağazanı bağlar. '
                .'Temu Partner Platform\'da onaylı bir uygulaman olmalı; Seller Center\'da bu uygulamayı yetkilendirip token\'ı al. Fiyatlar Temu\'ya taban fiyat olarak gider, vitrindeki fiyatı Temu belirler.',
        ],

        'pttavm' => [
            // SOAP kullanıcı adı + şifre (WS-Security). Kullanıcı adı KİMLİKTİR
            // ve hesabı tanıtır; yalnız şifre sırdır.
            'secrets' => [
                [
                    'name' => PttavmAdapter::PASSWORD_SECRET,
                    'label' => 'API şifresi',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'PttAVM web servis (SOAP) şifren. Satıcı panelindeki entegrasyon bilgilerinde görünmüyorsa PttAVM satıcı desteğinden iste.',
                ],
            ],
            'identity' => [
                [
                    'name' => PttavmAdapter::USERNAME_KEY,
                    'label' => 'API kullanıcı adı',
                    'placeholder' => '',
                    'rules' => ['max:190', 'regex:/^\S+$/'],
                    'hint' => 'Şifreyle birlikte verilen web servis kullanıcı adı. Mağazan bu adla tanınır.',
                ],
            ],
            'account' => PttavmAdapter::USERNAME_KEY,
            'oauth' => false,
            'help' => 'PttAVM\'nin web servis kullanıcı adını ve şifresini gir. '
                .'Bu sürüm PttAVM\'deki varyantsız ürünlerini içe alır, stok ve fiyatlarını günceller. Siparişleri PttAVM panelinden yönetirsin.',
        ],

        'kaufland' => [
            // Kaufland Seller API v2: Client Key + Secret Key, her istek HMAC
            // imzalı (21 Eki 2026, resmî belge). Adlar `api_key`/`api_secret`
            // DEĞİL: o çift `ChannelHttpClient`'ta Basic auth'a çevrilirdi.
            'secrets' => [
                [
                    'name' => KauflandAdapter::CLIENT_KEY_SECRET,
                    'label' => 'Client Key',
                    'placeholder' => '',
                    'hint' => 'Kaufland Seller Portal → Einstellungen → API-Konfiguration (Shop-Client-Key).',
                ],
                [
                    'name' => KauflandAdapter::SECRET_KEY_SECRET,
                    'label' => 'Secret Key',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'Aynı sayfadaki gizli anahtar. İstekleri imzalamak için kullanılır, Kaufland\'a hiç gönderilmez.',
                ],
            ],
            'identity' => [
                [
                    'name' => KauflandAdapter::SELLER_NAME_KEY,
                    'label' => 'Kaufland mağaza adı',
                    'placeholder' => 'magazam',
                    // Yalnız hesap kimliği; istek adresine ya da başlığa GİRMEZ.
                    'rules' => ['regex:/^[\pL\pN][\pL\pN ._\-]{1,63}$/u'],
                    'hint' => 'Kaufland\'daki mağaza adın. Bağlantıyı ayırt etmek için kullanılır.',
                ],
                [
                    'name' => KauflandAdapter::STOREFRONT_KEY,
                    'label' => 'Ülke (storefront)',
                    'placeholder' => 'de',
                    // Değer istek sorgusuna girer — yalnız resmî liste.
                    'rules' => ['in:de,cz,sk,pl,at,fr,it,es,nl'],
                    'hint' => 'Satış yaptığın Kaufland ülkesi: de, at, cz, sk, pl, fr, it, es, nl. Her ülke ayrı bağlantıdır.',
                ],
            ],
            'account' => KauflandAdapter::SELLER_NAME_KEY,
            'oauth' => false,
            'help' => 'Kaufland Seller Portal\'da API anahtarlarını oluştur (Client Key + Secret Key) ve buraya gir. '
                .'Ürünler Kaufland kataloğunda EAN ile var olmalı; bu sürüm mevcut tekliflerinin stok ve fiyatını yönetir, siparişleri alır.',
        ],

        'ciceksepeti' => [
            // Mağaza bazlı TEK anahtar, `x-api-key` başlığında (8 Eki 2026).
            // ⚠️ Ad `api_key` DEĞİL: o ad `ChannelHttpClient`'ın Basic auth
            // çiftinin yarısıdır.
            'secrets' => [
                [
                    'name' => CiceksepetiAdapter::API_KEY_SECRET,
                    'label' => 'API anahtarı (x-api-key)',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'Satıcı paneli → Hesap Yönetimi → Entegrasyon Bilgilerim. Daha önce hiç oluşturulmadıysa Çiçeksepeti Destek Ekibi\'nden "API Entegrasyon Süreçleri" konusuyla talep et.',
                ],
            ],
            'identity' => [
                [
                    'name' => CiceksepetiAdapter::SELLER_ID_KEY,
                    'label' => 'Çiçeksepeti satıcı ID',
                    'placeholder' => '123456',
                    // ⚠️ YALNIZCA RAKAM: değer `User-Agent` başlığına girer;
                    // satır sonu ya da denetim karakteri başlık enjeksiyonu olurdu.
                    'rules' => ['regex:/^[0-9]{1,20}$/'],
                    'hint' => 'Entegrasyon Bilgilerim sayfasındaki Satıcı ID. Aynı sayfadaki Entegratör Adı alanına 34Pazar yaz.',
                ],
                [
                    'name' => CiceksepetiAdapter::ENVIRONMENT_KEY,
                    'label' => 'Ortam (isteğe bağlı)',
                    'placeholder' => 'canli',
                    'optional' => true,
                    'rules' => ['in:canli,test'],
                    'hint' => 'Boş bırakırsan canlı mağaza. Çiçeksepeti\'nden ayrı bir test anahtarı aldıysan test yaz.',
                ],
            ],
            'account' => CiceksepetiAdapter::SELLER_ID_KEY,
            'oauth' => false,
            'help' => 'Çiçeksepeti satıcı panelinde Hesap Yönetimi → Entegrasyon Bilgilerim\'den API anahtarını ve Satıcı ID\'ni al, '
                .'Entegratör Adı alanına 34Pazar yaz. Çiçeksepeti yurt dışı IP\'lerden gelen istekleri engelliyor; '
                .'bağlantı "erişim engellendi" derse sunucu IP\'mizi Çiçeksepeti\'ye bildirmen gerekir.',
        ],

        'shopify' => [
            // SATICININ KENDİ UYGULAMASI (5 Kas 2026, ADR-012).
            //
            // 34Pazar uygulaması App Store'dan POLİTİKA gereği reddedildi
            // (Ref 140131: "apps that connect to a marketplace system outside
            // of Shopify"). App Store kuralı 2.3.1 (adres elle sorulmaz) artık
            // bağlayıcı değil: satıcı Shopify yönetiminde kendi Dev Dashboard
            // uygulamasını açar, mağazasına kurar ve Client ID / Client
            // secret'ı burada verir. Erişim anahtarını 34Pazar
            // `client_credentials` ile alır (24 saat, yenileme anahtarı yok);
            // konum, webhook ve ilk izinler `ShopifyOAuthController::
            // connectOwnApp()`'ta — 34Pazar uygulamasının OAuth sonu ile AYNI
            // yoldan biter.
            //
            // 34Pazar uygulamasıyla kurulmuş eski bağlantılar (OAuth) aynen
            // çalışır; kasalarında bu çift yoktur (`ShopifyAuth::ownAppSecret`).
            'secrets' => [
                [
                    'name' => ShopifyAuth::OWN_CLIENT_ID,
                    'label' => 'Client ID',
                    'placeholder' => '',
                    'hint' => 'Dev Dashboard\'da uygulamanın Ayarlar sekmesinde. Parola değildir ama Client secret ile birlikte saklanır.',
                ],
                [
                    'name' => ShopifyAuth::OWN_CLIENT_SECRET,
                    'label' => 'Client secret',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'Aynı sayfada. Kimseyle paylaşma; Shopify\'da değiştirirsen burada da güncelle, yoksa bağlantı bir gün içinde durur.',
                ],
            ],
            'identity' => [],
            'oauth' => false,
            // Kayıttan sonra Shopify'a özgü son adım (anahtar, depo, izinler,
            // webhook) — `ChannelConnectionController::finishPostConnect`.
            'post_connect' => true,
            // İlk bağlantıda stok ve fiyat gönderimi AÇIK doğar (ADR-010
            // istisnası, `ShopifyOAuthController::grantInstallWrites`).
            'writes_on_connect' => true,
            'help' => 'Shopify\'da kendi mağazan için bir uygulama açıp 34Pazar\'a bağlarsın. Kodlama gerekmez; 5 dakika sürer.',
            'steps' => [
                'Shopify yönetiminde sol altta Ayarlar\'a, sonra Uygulamalar\'a gir.',
                'Uygulama geliştir\'e, ardından Dev Dashboard\'da uygulama oluştur\'a bas.',
                'Uygulama oluştur\'a bas, ad olarak "34Pazar" yaz ve Oluştur\'a bas.',
                'Açılan sürüm sayfasında Uygulama adresi alanını olduğu gibi bırak, Webhook API sürümü olarak 2026-01\'i seç ve İzinler kutusuna şunu aynen yapıştır: '.ShopifyAuth::DEFAULT_SCOPES,
                'Yayınla\'ya, açılan pencerede bir kez daha Yayınla\'ya bas.',
                'Kurulumlar bölümünde Uygulamayı kur\'a bas, mağazanı seç ve onayla.',
                'Ayarlar sekmesindeki Client ID ve Client secret\'ı kopyala; mağaza adresinle (xxx.myshopify.com) birlikte aşağıdaki forma yapıştır.',
            ],
        ],

        'peaksite' => [
            // YALNIZ PEAKSITE'TAN KURULUR (4 Ara 2026): satıcı Peaksite
            // panelinde "Peaksite Pazaryeri" uygulamasını açar, kurulum
            // `PeaksiteInstallController`'da biter. Panel formu yok; ekran
            // App Store düğmesini gösterir (`installUrl`).
            'secrets' => [],
            'identity' => [],
            'oauth' => false,
            'install_only' => true,
            'app_configured' => [PeaksiteAuth::class, 'configured'],
            'writes_on_connect' => true,
            'help' => 'Peaksite panelinde Uygulamalar\'dan "Peaksite Pazaryeri"ni kur ve aç; mağazan bu hesaba kendiliğinden bağlanır.',
        ],

        'etsy' => [
            // ⚠️ FORMDAN HİÇBİR ŞEY İSTENMEZ (7 Eki 2026). Önceden
            // keystring ve shop ID satıcıya soruluyordu: satıcı kendi Etsy
            // geliştirici uygulamasını açmak zorundaydı. Artık uygulama
            // 34Pazar'ın (`EtsyApp`, sunucu ayarı); token'ları ve mağaza
            // kimliğini `EtsyOAuthController::callback()` yazar.
            //
            // Mağaza adresi de SORULMAZ: `www.etsy.com/shop/X` biçiminde
            // hesap kimliği alan adı olurdu ve her satıcı `www.etsy.com`
            // ile çakışırdı. Gerçek kimlik (`shop_id`) OAuth dönüşünde gelir.
            'secrets' => [],
            'identity' => [],
            'oauth' => true,
            'account_from_oauth' => true,
            'app_configured' => [EtsyApp::class, 'configured'],
            'help' => 'Kaydettikten sonra Etsy\'nin yetkilendirme ekranına '
                .'yönlendirileceksin. Anahtar girmene gerek yok — izni '
                .'Etsy üzerinden vereceksin.',
        ],

        'ebay' => [
            // ⚠️ ETSY'DEN AYRILIR: OAUTH AMA SIR DE SORULUR.
            //
            // Etsy'de keystring `settings`'te durur çünkü TEK BAŞINA bir
            // kimliktir (`x-api-key` başlığı) ve sır yoktur. eBay'de
            // `client_id` ile `client_secret` AYRILMAZ bir Basic auth
            // ÇİFTİ oluşturur (§13.3); ikisi farklı kolonlara bölünseydi
            // biri güncellenip öteki eski kalabilir ve token yenileme
            // SESSİZCE kimliksiz giderdi.
            //
            // Bu yüzden ÇİFT KASADADIR ve `oauth` yine `true`'dur:
            // access/refresh token'ları satıcı DEĞİL, OAuth turu yazar.
            'secrets' => [
                [
                    'name' => 'client_id',
                    'label' => 'Uygulama kimliği (App ID / Client ID)',
                    'placeholder' => '',
                    'hint' => 'eBay geliştirici hesabında Application Keys '
                        .'altındaki App ID. Bu bir parola değildir ama '
                        .'Cert ID ile birlikte tek bir kimlik çifti '
                        .'oluşturur ve ikisi birlikte saklanır.',
                ],
                [
                    'name' => 'client_secret',
                    'label' => 'Uygulama sırrı (Cert ID / Client Secret)',
                    'placeholder' => '',
                    'masked' => true,
                    'hint' => 'Aynı sayfadaki Cert ID. Token yenileme bu '
                        .'çiftle yapılır; yanlışsa bağlantı iki saat sonra '
                        .'sessizce ölür.',
                ],
            ],
            'identity' => [
                [
                    'name' => EbayAdapter::RU_NAME_KEY,
                    'label' => 'Yönlendirme adı (RuName)',
                    'placeholder' => 'Ad_Soyad-AppName-PRD-abc123-def456',
                    // ⚠️ eBay'DE `redirect_uri` HAM ADRES DEĞİL BİR
                    // TAKMA ADDIR (§13.3). Gerçek callback adresi eBay
                    // panelinde bu adın altında saklanır; ham adres
                    // gönderilseydi `invalid_request` alınırdı.
                    //
                    // Sabit yazılamaz: RuName satıcının KENDİ eBay
                    // uygulamasına aittir ve kodda sabitlenseydi yalnızca
                    // TEK bir geliştirici hesabı çalışırdı.
                    'hint' => 'eBay geliştirici hesabında User Tokens → '
                        .'Get a Token from eBay via Your Application '
                        .'altındaki RuName değeri. Bu bir adres değil, '
                        .'eBay\'in adres yerine kullandığı takma addır.',
                ],
                [
                    'name' => EbayAdapter::MARKETPLACE_ID_KEY,
                    'label' => 'Pazar yeri (marketplace)',
                    'placeholder' => 'EBAY_DE',
                    // ⚠️ KATEGORİ AĞACI MARKETPLACE BAŞINADIR (§13.5).
                    // Yanlış pazar yeri seçilirse ABD ağacıyla
                    // eşleştirilen bir kategori Almanya'ya gönderilir ve
                    // `VALIDATION` alınır — o hata KALICIDIR.
                    'hint' => 'İlanların yayınlanacağı eBay pazarı '
                        .'(EBAY_DE, EBAY_US, EBAY_GB…). Kategori ağacı '
                        .'pazara göre DEĞİŞİR; yanlış pazar seçilirse '
                        .'ürünler kalıcı doğrulama hatası alır. Birden çok '
                        .'pazarda satıyorsan her biri için ayrı bağlantı '
                        .'açman gerekir.',
                ],
                [
                    'name' => EbayAdapter::MERCHANT_LOCATION_KEY,
                    'label' => 'Stok konumu (merchant location key)',
                    'placeholder' => 'WAREHOUSE-1',
                    'hint' => 'eBay Seller Hub → Account → Business '
                        .'policies altında tanımladığın konumun anahtarı. '
                        .'Offer yaratmada ZORUNLUDUR.',
                ],
                [
                    'name' => EbayAdapter::FULFILLMENT_POLICY_KEY,
                    'label' => 'Kargo politikası kimliği',
                    'placeholder' => '',
                    // ⚠️ ÜÇLÜ EKSİKSE OFFER `VALIDATION` ALIR ve o hata
                    // KALICIDIR — listing "düzeltilemez" damgasıyla ölür.
                    // Bu yüzden sağlık kontrolü üçünü de ŞART KOŞAR ve
                    // formda sorulmasalardı panelden bağlanan hiçbir
                    // bağlantı `active` OLAMAZDI (Shopify'ın
                    // `location_gid` hatasının aynısı).
                    'hint' => 'Seller Hub → Account → Business policies '
                        .'altındaki kargo politikasının kimliği. Üç '
                        .'politika da offer yaratmada zorunludur; eksikse '
                        .'gönderilen her ürün kalıcı hatayla ölür.',
                ],
                [
                    'name' => EbayAdapter::PAYMENT_POLICY_KEY,
                    'label' => 'Ödeme politikası kimliği',
                    'placeholder' => '',
                    'hint' => 'Aynı sayfadaki ödeme politikasının kimliği.',
                ],
                [
                    'name' => EbayAdapter::RETURN_POLICY_KEY,
                    'label' => 'İade politikası kimliği',
                    'placeholder' => '',
                    'hint' => 'Aynı sayfadaki iade politikasının kimliği.',
                ],
            ],
            'oauth' => true,
            'help' => 'Uygulama kimliğini ve sırrını girdikten sonra '
                .'eBay\'in yetkilendirme ekranına yönlendirileceksin. '
                .'Mağaza erişimini orada onaylayacaksın.',
        ],
    ];

    public static function isDefined(string $channelTypeCode): bool
    {
        return isset(self::CHANNELS[$channelTypeCode]);
    }

    /**
     * Kasaya yazılacak alanlar.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function secretFields(string $channelTypeCode): array
    {
        return self::definition($channelTypeCode)['secrets'];
    }

    /**
     * `settings` kolonuna yazılacak alanlar — SIR DEĞİL, KİMLİK.
     *
     * `enabled_by` taşıyan alan, o yapılandırma açılana kadar YOKTUR: formda
     * görünmez ve doğrudan POST edilse de doğrulamadan geçip yazılmaz.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function identityFields(string $channelTypeCode): array
    {
        return array_values(array_filter(
            self::definition($channelTypeCode)['identity'],
            static fn (array $field): bool => ! isset($field['enabled_by']) || (bool) config($field['enabled_by'], false),
        ));
    }

    /** Kaydettikten sonra kanalın yetkilendirme ekranına gidilir mi? */
    public static function usesOauth(string $channelTypeCode): bool
    {
        return self::definition($channelTypeCode)['oauth'];
    }

    /**
     * Formdaki çift bir ERİŞİM ANAHTARIYLA değiştirilir mi (ikas
     * `client_credentials`)? Öyleyse `ConnectChannel` sağlık kontrolünden
     * ÖNCE ilk anahtarı alır; alınmasaydı kontrol kimliksiz giderdi.
     */
    public static function exchangesToken(string $channelTypeCode): bool
    {
        return self::isDefined($channelTypeCode)
            && (self::definition($channelTypeCode)['token_exchange'] ?? false) === true;
    }

    /**
     * Kayıttan sonra kanala özgü bir son adım var mı (Shopify satıcı
     * uygulaması: anahtar + depo + izinler)? Varsa `ConnectChannel` sağlık
     * kontrolünü koşmaz; son adım koşar.
     */
    public static function hasPostConnect(string $channelTypeCode): bool
    {
        return self::isDefined($channelTypeCode)
            && (self::definition($channelTypeCode)['post_connect'] ?? false) === true;
    }

    /**
     * Mağaza adresine eklenen API kökü (`StoreUrl`).
     *
     * Bağlama ve kota kontrolü AYNI kökü kullanır: biri `/api`'yi atıp öteki
     * atmasaydı aynı mağaza iki farklı hesap kimliği üretirdi.
     */
    public static function apiPath(string $channelTypeCode): string
    {
        return self::CHANNELS[$channelTypeCode]['api_path'] ?? '/wp-json/wc/v3';
    }

    /**
     * Adım adım hazırlık yönergesi (bağlanma ekranı + /yardim — tek kaynak).
     *
     * @return list<string>
     */
    public static function steps(string $channelTypeCode): array
    {
        return self::isDefined($channelTypeCode) ? (self::definition($channelTypeCode)['steps'] ?? []) : [];
    }

    /** Satıcıya gösterilecek yardım metni. */
    public static function help(string $channelTypeCode): ?string
    {
        return self::definition($channelTypeCode)['help'] ?? null;
    }

    /**
     * Hesap kimliğini taşıyan kimlik alanının adı; mağaza adresinden
     * türüyorsa null.
     *
     * Tek API adresini paylaşan pazaryerlerinde (Trendyol) hesap kimliği
     * adres OLAMAZ — bkz. tanımdaki `account` notu.
     */
    public static function accountField(string $channelTypeCode): ?string
    {
        return self::definition($channelTypeCode)['account'] ?? null;
    }

    /**
     * Form alanlarından hesap kimliği; kimlik adresten türüyorsa null.
     *
     * `account_suffix` alanı doluysa kimliğe eklenir (`123456:SA`): aynı
     * satıcı numarası birden çok mağazada geçerli olan kanallar için.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function accountIdFrom(string $channelTypeCode, array $fields): ?string
    {
        $accountField = self::accountField($channelTypeCode);

        if ($accountField === null) {
            return null;
        }

        $suffix = trim((string) ($fields[self::definition($channelTypeCode)['account_suffix'] ?? ''] ?? ''));

        return ((string) $fields[$accountField]).($suffix === '' ? '' : ":{$suffix}");
    }

    /** Form mağaza adresi soruyor mu? Hesap kimliği bir alandan geliyorsa hayır. */
    /** Kanal panelden değil, yalnız kendi platformundan kurularak bağlanır. */
    public static function installOnly(string $channelTypeCode): bool
    {
        return self::isDefined($channelTypeCode)
            && (self::definition($channelTypeCode)['install_only'] ?? false) === true;
    }

    /** Kurulum düğmesinin adresi; panelden bağlanan kanalda null. */
    public static function installUrl(string $channelTypeCode): ?string
    {
        if (! self::installOnly($channelTypeCode)) {
            return null;
        }

        $url = config("services.{$channelTypeCode}.install_url");

        return is_string($url) && $url !== '' ? $url : null;
    }

    public static function asksStoreUrl(string $channelTypeCode): bool
    {
        return self::accountField($channelTypeCode) === null && ! self::accountFromOauth($channelTypeCode);
    }

    /**
     * Hesap kimliği OAuth dönüşünde mi öğreniliyor (Etsy `shop_id`)? Öyleyse
     * bağlantı geçici kimlikle açılır, callback asıl kimliği yazar.
     */
    public static function accountFromOauth(string $channelTypeCode): bool
    {
        return self::isDefined($channelTypeCode)
            && (self::definition($channelTypeCode)['account_from_oauth'] ?? false) === true;
    }

    /**
     * Kanalın 34Pazar uygulaması sunucuda tanımlı mı? Tanımsızsa bağlantı
     * açılmaz: satıcı yetkilendirme ekranına gider, Etsy "bilinmeyen
     * uygulama" der ve geride yarım bir bağlantı kalırdı.
     */
    public static function appConfigured(string $channelTypeCode): bool
    {
        $check = self::isDefined($channelTypeCode) ? (self::definition($channelTypeCode)['app_configured'] ?? null) : null;

        return $check === null || (bool) $check();
    }

    /**
     * Laravel doğrulama kuralları — alan tanımından TÜRETİLİR.
     *
     * Elle yazılsaydı tanım ile kural ayrışır ve form sorduğu bir alanı
     * doğrulamadan geçirir (ya da doğrulamanın istediği bir alanı hiç
     * sormaz) — ikisi de sessiz.
     *
     * @return array<string, array<int, string>>
     */
    public static function validationRules(string $channelTypeCode): array
    {
        $rules = [];

        foreach (self::secretFields($channelTypeCode) as $field) {
            $rules[$field['name']] = ['required', 'string', 'max:'.($field['max'] ?? 255)];
        }

        foreach (self::identityFields($channelTypeCode) as $field) {
            $rules[$field['name']] = [
                // İsteğe bağlı alan boş gelirse `pick()` onu ATLAR ve
                // adapter varsayılanı kullanır.
                ($field['optional'] ?? false) ? 'nullable' : 'required',
                'string', 'max:255', ...$field['rules'] ?? [],
            ];
        }

        return $rules;
    }

    /**
     * Panele gönderilen tanım — alan ADLARI ve etiketleri; değer YOK.
     *
     * @return array<string, mixed>
     */
    public static function present(string $channelTypeCode): array
    {
        if (! self::isDefined($channelTypeCode)) {
            // ⚠️ SESSİZCE BOŞ FORM ÜRETİLMEZ ama EKRAN DA ÇÖKMEZ.
            // Tanımsız kanal panelde "bağlanamıyor" diye görünür; bu,
            // `PanelConnectSupport`'un dürüst uyarısının yerini alan
            // KALICI hâldir ve yeni bir kanal `is_active = true`
            // yapılıp tanımı unutulursa satıcı sebebi görür.
            return [
                'secretFields' => [],
                'identityFields' => [],
                'oauth' => false,
                'help' => null,
                'steps' => [],
                'writesOnConnect' => false,
                'asksStoreUrl' => true,
                'connectable' => false,
            ];
        }

        // Doğrulama kuralları sunucunun işidir; ekrana gitmez.
        //
        // Etiket, ipucu ve örnek değer BURADA, çalışma anında çevrilir:
        // `CHANNELS` bir sınıf sabitidir ve içinde `__()` çağrılamaz.
        // Anahtar Türkçe metnin kendisidir (`lang/en.json`).
        $forScreen = static fn (array $fields): array => array_map(
            static function (array $field): array {
                $field = array_diff_key($field, ['rules' => true, 'enabled_by' => true, 'max' => true]);

                foreach (['label', 'hint', 'placeholder'] as $key) {
                    if (isset($field[$key]) && $field[$key] !== '') {
                        $field[$key] = __($field[$key]);
                    }
                }

                return $field;
            },
            $fields,
        );

        $help = self::help($channelTypeCode);

        // Satıcının kendi panelinde kaydettiği dönüş adresi (IdeaSoft).
        $callbackRoute = self::definition($channelTypeCode)['callback_route'] ?? null;
        $stepValues = [
            'ip' => (string) config('entegrasyon.outbound_ip'),
            ...$callbackRoute !== null ? ['callback' => route($callbackRoute)] : [],
        ];

        return [
            'secretFields' => $forScreen(self::secretFields($channelTypeCode)),
            'identityFields' => $forScreen(self::identityFields($channelTypeCode)),
            'oauth' => self::usesOauth($channelTypeCode),
            'help' => $help !== null ? __($help) : null,
            'steps' => array_map(static fn (string $step): string => __($step, $stepValues), self::steps($channelTypeCode)),
            'writesOnConnect' => (self::definition($channelTypeCode)['writes_on_connect'] ?? false) === true,
            'asksStoreUrl' => self::asksStoreUrl($channelTypeCode),
            // Uygulaması sunucuda tanımsız kanal formu göstermez; ekran
            // sebebini ayrıca yazar (`appMissing`).
            'connectable' => self::appConfigured($channelTypeCode),
            'appMissing' => ! self::appConfigured($channelTypeCode),
            'installUrl' => self::installUrl($channelTypeCode),
            'wizardUrl' => isset(self::definition($channelTypeCode)['wizard_route'])
                ? route(self::definition($channelTypeCode)['wizard_route'], [], false)
                : null,
        ];
    }

    /**
     * @return array{
     *     secrets: array<int, array<string, mixed>>,
     *     identity: array<int, array<string, mixed>>,
     *     oauth: bool,
     *     help?: string,
     * }
     */
    private static function definition(string $channelTypeCode): array
    {
        if (! isset(self::CHANNELS[$channelTypeCode])) {
            // ⚠️ BOŞ DİZİ DÖNMEZ — İSTİSNA FIRLATIR.
            //
            // Boş dönseydi doğrulama kuralı da boş olur, `store()` hiçbir
            // anahtar sormadan kasaya BOŞ bir kimlik yazar ve bağlantı
            // kimliksiz kalırdı: kanal 401 döner, `AUTHENTICATION`
            // KALICI sayılır ve satır "anahtarın yanlış" diyerek ölür —
            // oysa anahtar hiç SORULMAMIŞTIR.
            throw new InvalidArgumentException(
                "`{$channelTypeCode}` kanalı için bağlanma formu tanımı yok. "
                .'Kanal açılırken `ChannelConnectForm::CHANNELS` içine '
                .'kimlik biçimi eklenmelidir.'
            );
        }

        return self::CHANNELS[$channelTypeCode];
    }
}
