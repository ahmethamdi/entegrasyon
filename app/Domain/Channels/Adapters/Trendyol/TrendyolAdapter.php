<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Trendyol;

use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Adapters\Trendyol\Catalog\ListingContext;
use App\Domain\Channels\Adapters\Trendyol\Catalog\ListingMapper;
use App\Domain\Channels\Adapters\Trendyol\Taxonomy\TaxonomyClient;
use App\Domain\Channels\Contracts\AdapterResult;
use App\Domain\Channels\Contracts\ChannelAdapter;
use App\Domain\Channels\Contracts\DeclaresChannelCurrency;
use App\Domain\Channels\Contracts\DeclaresImageLimit;
use App\Domain\Channels\Contracts\DeclaresRequestQuota;
use App\Domain\Channels\Contracts\HealthResult;
use App\Domain\Channels\Contracts\MapsOrderState;
use App\Domain\Channels\Contracts\RateLimitProfile;
use App\Domain\Channels\Contracts\SupportsApprovalWorkflow;
use App\Domain\Channels\Contracts\SupportsBatchStatus;
use App\Domain\Channels\Contracts\SupportsCatalog;
use App\Domain\Channels\Contracts\SupportsCatalogImport;
use App\Domain\Channels\Contracts\SupportsCommonLabel;
use App\Domain\Channels\Contracts\SupportsFinancialLedger;
use App\Domain\Channels\Contracts\SupportsInventory;
use App\Domain\Channels\Contracts\SupportsInvoiceData;
use App\Domain\Channels\Contracts\SupportsInvoiceUpload;
use App\Domain\Channels\Contracts\SupportsOrders;
use App\Domain\Channels\Contracts\SupportsPricing;
use App\Domain\Channels\Contracts\SupportsQuestions;
use App\Domain\Channels\Contracts\SupportsReturnDecisions;
use App\Domain\Channels\Contracts\SupportsTaxonomy;
use App\Domain\Channels\Exceptions\ListingNotPublishable;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\MapsOrderStateFromTable;
use App\Domain\Finance\Support\RemoteFinancialPage;
use App\Domain\Finance\Support\RemoteFinancialTransaction;
use App\Domain\Finance\Support\TrendyolFinancialTypes;
use App\Domain\Fulfillment\Enums\FulfillmentReason;
use App\Domain\Fulfillment\Exceptions\LabelRejected;
use App\Domain\Fulfillment\Support\CommonLabel;
use App\Domain\Fulfillment\Support\ShipmentInfo;
use App\Domain\Invoicing\Exceptions\InvoiceDataUnavailable;
use App\Domain\Invoicing\Models\Invoice;
use App\Domain\Invoicing\Support\InvoiceBuyer;
use App\Domain\Invoicing\Support\InvoiceDraft;
use App\Domain\Invoicing\Support\InvoiceLine;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Enums\ExportType;
use App\Domain\Orders\Enums\OrderState;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Support\LineFinancials;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Enums\SyncDomain;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Support\ApprovalStatusBatch;
use App\Domain\Sync\Support\BatchItemFailure;
use App\Domain\Sync\Support\BatchStatus;
use App\Domain\Sync\Support\CategoryTreeSnapshot;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\ListingPayload;
use App\Domain\Sync\Support\NormalizedOrderEvent;
use App\Domain\Sync\Support\OrderPage;
use App\Domain\Sync\Support\PricePushBatch;
use App\Domain\Sync\Support\RemoteInventorySnapshot;
use App\Domain\Sync\Support\RemoteListing;
use App\Domain\Sync\Support\RemotePriceSnapshot;
use App\Domain\Sync\Support\RemoteProduct;
use App\Domain\Sync\Support\RemoteProductPage;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Trendyol kanal adapter'ı — apigw entegrasyon API'si.
 *
 * Mimari Karar Dokümanı v2.2 · §14 · Trendyol, §7 · Adapter Architecture,
 * §13 · Faz 2 ilk maddesi ("Trendyol istemcisi, kimlik doğrulama, dinamik
 * rate limit profili").
 *
 * PAZARYERİ KANALI: Woo'dan farklı olarak taksonomi ve onay süreci VARDIR.
 * §14'ün tasarım hedefi bu karmaşıklığın stok çekirdeğine hiç dokunmaması:
 * kategori ağacı, zorunlu öznitelikler ve onay durumu yetenek arayüzleriyle
 * taşınır; `InventoryBatchBuilder` yalnızca `lifecycle_status = 'live'`
 * kontrolü yapar ve listing'in nasıl oluştuğunu BİLMEZ.
 *
 * DEĞİŞMEZ KURAL — WEBHOOK YOK, YOKLAMA VAR:
 *   Trendyol webhook göndermez (`supports_webhooks = false`). İmza
 *   doğrulaması bu yüzden HER ZAMAN false döner — doğrulanacak imza hiç
 *   gelmez ve `true` dönmek, Trendyol adına sahte sipariş enjekte etmenin
 *   kapısını açardı. Sipariş yoklamayla çekilir; olay kimliği sipariş
 *   numarasından türer (§4).
 *
 * DEĞİŞMEZ KURAL — SATICI KİMLİĞİ HESABIN KİMLİĞİDİR:
 *   Woo'da hesap kimliği mağaza alan adıdır; Trendyol'da tek bir API adresi
 *   vardır ve tüm satıcılar onu paylaşır. Alan adı kimlik sayılsaydı her
 *   Trendyol satıcısı aynı `external_account_id` ile çakışır ve
 *   `(tenant, type, account)` tekilliği ikinci satıcıyı reddederdi.
 *
 * DEĞİŞMEZ KURAL — DİNAMİK RATE LIMIT (§14):
 *   Sınır satıcı seviyesine göre değişir ve yanıt başlığından öğrenilir.
 *   Profili ADAPTER bildirir, uygulamayı ÇEKİRDEK yapar — kova mantığı
 *   ortaktır ve `ChannelRateLimiter` bu kanal için değişmez.
 *
 * DEĞİŞMEZ KURAL — ADAPTER YAN ETKİSİZDİR:
 *   Veritabanına senkron DURUMU yazmaz, kuyruğa iş atmaz. Öğrenilen hız
 *   sınırının bağlantıya yazılması bu kuralın istisnası değildir: o bir
 *   senkron durumu değil, bağlantının kendi YAPILANDIRMASIDIR ve hiçbir
 *   operasyonun sonucunu değiştirmez.
 *
 * KAPSAM (Faz 2 · ilk madde): istemci, kimlik doğrulama, sağlık kontrolü,
 * hata sınıflandırma ve dinamik hız sınırı. Katalog aktarımı, taksonomi
 * çekme, sipariş yoklaması ve stok/fiyat itme SONRAKİ maddelerdir; burada
 * uygulanmış gibi görünmeleri, panelde çalışmayan sekmeler açardı.
 * Yetenek arayüzleri §14'teki sözleşmeyi ilan eder, gövdeler açıkça
 * "henüz yazılmadı" der ve SESSİZCE BAŞARILI DÖNMEZ.
 */
final class TrendyolAdapter implements ChannelAdapter, DeclaresChannelCurrency, DeclaresImageLimit, MapsOrderState, SupportsApprovalWorkflow, SupportsBatchStatus, SupportsCatalog, SupportsCatalogImport, SupportsCommonLabel, SupportsFinancialLedger, SupportsInventory, SupportsInvoiceData, SupportsInvoiceUpload, SupportsOrders, SupportsPricing, SupportsQuestions, SupportsReturnDecisions, SupportsTaxonomy
{
    use HandlesCustomerService;

    /** Türkiye mağazası TL; ülke mağazası bağlantısında o ülkenin birimi. */
    public function channelCurrency(): string
    {
        return $this->storefront()?->currency() ?? 'TRY';
    }

    use DeclaresRequestQuota;
    use MapsOrderStateFromTable;

    /**
     * Ham durum → kanonik durum (ADR-001). Trendyol paket durumları. `UnPacked` = paket bölündü, kalemler yeni paketlerde gelir → `superseded`. `UnDelivered` kargonun alt durumu. `Returned` YOK: kalem sayaçlarından (kısmi/tam) türer.
     *
     * @var array<string, string>
     */
    private const ORDER_STATE_MAP = [
        'awaiting' => 'awaiting_payment',
        'created' => 'awaiting_shipment',
        'picking' => 'awaiting_shipment',
        'invoiced' => 'awaiting_shipment',
        'readytoship' => 'awaiting_shipment',
        'shipped' => 'shipped',
        'atcollectionpoint' => 'shipped',
        'undelivered' => 'shipped',
        'delivered' => 'delivered',
        'cancelled' => 'cancelled',
        'unsupplied' => 'cancelled',
        'unpacked' => 'superseded',
    ];

    /**
     * Satıcı kimliğinin `settings` içindeki adı — bağlanma formu da
     * bunu okur (`ChannelConnectForm`). Bağlantının hesap kimliği de odur.
     */
    public const SELLER_ID_KEY = 'supplier_id';

    /**
     * Ülke mağazası (`storeFrontCode`) — yoksa bağlantı Türkiye mağazasıdır
     * ve hiçbir istek bu başlığı taşımaz (bugünkü davranış).
     */
    public const STOREFRONT_KEY = 'storefront_code';

    /**
     * `User-Agent`'taki entegratör adının `settings` içindeki yeri.
     * Boşsa {@see DEFAULT_INTEGRATOR_NAME}.
     */
    public const INTEGRATOR_NAME_KEY = 'integrator_name';

    /**
     * Kendi entegrasyonunu yazan satıcının adı (Trendyol dokümanı).
     * Kayıtlı entegratör olunca firma adı formdan girilir.
     */
    public const DEFAULT_INTEGRATOR_NAME = 'SelfIntegration';

    /** KDV oranı ayarı (%); Trendyol 0, 1, 10, 20 kabul eder. */
    public const VAT_RATE_KEY = 'vat_rate';

    public const DEFAULT_VAT_RATE = 20;

    /** Desi ayarı — hacimsel ağırlık, gerçek ağırlık DEĞİL. */
    public const DIMENSIONAL_WEIGHT_KEY = 'dimensional_weight';

    public const DEFAULT_DIMENSIONAL_WEIGHT = 1.0;

    /**
     * Sevkiyat / iade adresi kimlikleri. Boşsa GÖNDERİLMEZ ve Trendyol
     * satıcının varsayılan adresini kullanır (gerçek hesapta doğrulanacak).
     */
    public const SHIPMENT_ADDRESS_KEY = 'shipment_address_id';

    public const RETURNING_ADDRESS_KEY = 'returning_address_id';

    /** Marka kimliği önbelleği — markalar nadiren değişir. */
    private const BRAND_CACHE_SECONDS = 86_400;

    /** Üretim entegrasyon adresi (apigw). Eski `sapigw` kapatıldı. */
    public const BASE_URL = 'https://apigw.trendyol.com/integration';

    /**
     * Toplu iş sonucunun sorgulanabildiği süre. DOĞRULANMADI: ürün işleri
     * için ~4 saat gözlendi (`batchFailure` notu); stok-fiyat işi için
     * resmi bir süre bulunamadı, aynısı varsayıldı. Kanal işi unutursa 404
     * döner ve yoklama zaten bırakılır.
     */
    private const BATCH_RETENTION_SECONDS = 4 * 3600;

    /** Trendyol sınırı dakika penceresinde bildirir. */
    private const RATE_LIMIT_WINDOW_SECONDS = 60;

    /** Öğrenilen sınırın `settings` içindeki yeri. */
    private const LEARNED_RATE_LIMIT_KEY = 'learned_rate_limit';

    /** V2 ürün filtresi: istek başına en fazla 50 barkod. */
    private const BARCODES_PER_REQUEST = 50;

    /** `products/approved` sayfa üst sınırı. */
    private const APPROVED_PAGE_SIZE = 100;

    /** `products/unapproved` sayfa üst sınırı. */
    private const UNAPPROVED_PAGE_SIZE = 1000;

    /** Yoklama sayfa boyutu — kanalın üst sınırı 200. */
    private const ORDER_PAGE_SIZE = 200;

    /** `seller-invoice-file` dosya sınırı (belge: 10 MB). */
    private const INVOICE_FILE_MAX_BYTES = 10 * 1024 * 1024;

    /** Fatura numarası: 3 alfanümerik + 13 rakam (yıl + 9 hane sıra). */
    private const INVOICE_NUMBER_PATTERN = '/^[A-Za-z0-9]{3}\d{13}$/';

    /**
     * Trendyol paket durumu → kanonik olay tipi.
     *
     * LİSTEDE OLMAYAN DURUM `updated` SAYILIR (bkz. `parseOrderEvent`):
     * kanal durum listesini genişletebilir ve bilinmeyeni `created` ya da
     * `cancelled` saymak bakiyeyi bozardı.
     *
     * `Delivered` ve `Shipped` stok hareketi ÜRETMEZ: stok sipariş
     * oluştuğunda zaten düşülmüştür; kargo aşamaları yalnızca anlık
     * görüntüyü tazeler.
     */
    /** `orderDate` Türkiye saatini UTC gibi taşır (`placedAt`). */
    private const ORDER_DATE_OFFSET_HOURS = 3;

    private const STATUS_TO_TYPE = [
        'Created' => 'created',
        'Awaiting' => 'created',
        'Picking' => 'updated',
        // Gerçek hesapta görüldü (6 Eki 2026): haritada yoktu, "bilinmeyen"
        // dalından `updated` sayılıyordu. Davranış aynı, artık bilinçli:
        // stok sipariş oluşunca düşülmüştür; ilk kez bu durumda görülen
        // sipariş `adoptMissedOrder` ile alınır.
        'ReadyToShip' => 'updated',
        'Invoiced' => 'updated',
        'Shipped' => 'updated',
        'Delivered' => 'updated',
        'AtCollectionPoint' => 'updated',
        'Cancelled' => 'cancelled',
        'UnDelivered' => 'updated',
        'Returned' => 'returned',
        // ⚠️ BÖLÜNEN PAKET İPTAL SAYILIR. Paket bölünürse eskisi
        // `UnPacked` olur ve kalemler YENİ `shipmentPackageId`'li paketlerde
        // `Created` olarak yeniden gelir. Eski paket stoğu geri vermeseydi
        // yeni paketler aynı satışı İKİNCİ kez düşerdi. Gerçek hesapta
        // doğrulanmalı (A11 · gerçek hesap pilotu).
        'UnPacked' => 'cancelled',
    ];

    public function __construct(
        private readonly ChannelConnection $connection,
        private readonly ChannelHttpClient $client,
    ) {}

    /** Trendyol: barkod başına en fazla 8 görsel. */
    public function maxImages(): int
    {
        return ListingMapper::MAX_IMAGES;
    }

    public function connection(): ChannelConnection
    {
        return $this->connection;
    }

    // ---------------------------------------------------------------- sağlık

    /**
     * Satıcı adresine gider ve gecikmeyi ölçer.
     *
     * Sağlık kontrolü geçmeden bağlantı `active` OLMAZ: aktif ama çalışmayan
     * bağlantı en pahalı hata biçimidir — kullanıcı ürün göndermeye başlar
     * ve hepsi AUTHENTICATION ile kalıcı hataya düşer.
     */
    public function healthCheck(): HealthResult
    {
        $startedAt = hrtime(true);

        try {
            $response = $this->get($this->sellerUrl('', 'addresses'));

            $latency = (int) round((hrtime(true) - $startedAt) / 1_000_000);

            // Sınır her yanıtta öğrenilebilir; sağlık kontrolü de bir yanıttır.
            $this->learnRateLimit($response);

            return $response->successful()
                ? HealthResult::healthy(latencyMs: $latency)
                : HealthResult::unhealthy("HTTP {$response->status()}");
        } catch (Throwable $e) {
            return HealthResult::unhealthy($e->getMessage());
        }
    }

    // ------------------------------------------------------------ hız sınırı

    /**
     * Hız sınırı profili — önce ÖĞRENİLEN, sonra kanal türündeki.
     *
     * Trendyol'da sınır satıcı seviyesine göre değişir: sabit bir profil
     * yüksek seviyeli satıcıyı gereksiz yavaşlatır, düşük seviyeliyi ise
     * sürekli 429'a sokar.
     */
    public function rateLimitProfile(): RateLimitProfile
    {
        $learned = $this->connection->settings[self::LEARNED_RATE_LIMIT_KEY] ?? null;

        if (is_array($learned) && ($learned['requests_per_second'] ?? 0) > 0) {
            return RateLimitProfile::fromArray($learned);
        }

        $profile = $this->connection->channelType?->rate_limit_profile;

        return is_array($profile) && $profile !== []
            ? RateLimitProfile::fromArray($profile)
            : RateLimitProfile::conservative();
    }

    /**
     * Yanıt başlığından sınırı öğrenir ve bağlantıya yazar.
     *
     * SÜREÇLE ÖLMEZ: her worker kendi başına yeniden öğrenseydi ilk istekler
     * daima varsayılan profille giderdi ve yüksek seviyeli satıcı kotasının
     * çoğunu hiç kullanamazdı.
     *
     * ANLAMSIZ BAŞLIK YOK SAYILIR: bozuk bir değer profili sıfırlayıp
     * kanalı tamamen durdurabilirdi. Bilinmeyen karşısında mevcut profil
     * korunur.
     */
    private function learnRateLimit(Response $response): void
    {
        $header = $response->header('X-RateLimit-Limit');

        if ($header === '' || ! ctype_digit(trim($header))) {
            return;
        }

        $perMinute = (int) trim($header);

        if ($perMinute <= 0) {
            return;
        }

        $perSecond = max(1, intdiv($perMinute, self::RATE_LIMIT_WINDOW_SECONDS));

        $profile = new RateLimitProfile(
            requestsPerSecond: $perSecond,
            // Kova, saniyelik hızın iki katına kadar ani yüke izin verir;
            // pencere başında biriken jetonlar bu şekilde kullanılabilir.
            burstCapacity: $perSecond * 2,
        );

        $current = $this->connection->settings[self::LEARNED_RATE_LIMIT_KEY] ?? null;
        $next = $profile->toArray();

        // Değişmediyse yazma: her sağlık kontrolü bir UPDATE atmamalı.
        if ($current === $next) {
            return;
        }

        $this->connection->forceFill([
            'settings' => [...$this->connection->settings ?? [], self::LEARNED_RATE_LIMIT_KEY => $next],
        ])->save();
    }

    // -------------------------------------------------------- sınıflandırma

    /**
     * Trendyol hatasını çekirdeğin anladığı sınıfa çevirir.
     *
     * SINIFLANDIRMA BURADA, KARAR ÇEKİRDEKTE: ne yapılacağına `RetryPolicy`
     * karar verir. `VALIDATION` ve `AUTHENTICATION` kalıcıdır.
     */
    public function classifyError(Throwable $e): ErrorClass
    {
        // Yanıt hiç gelmedi; sonuç BELİRSİZ. TIMEOUT/NETWORK ayrımı mesaj
        // metnine göre yapılmaz (Woo'daki gerekçenin aynısı: cURL metni
        // sürüme ve dile göre değişir ve ikisi aynı politikaya tabidir).
        if ($e instanceof ConnectionException) {
            return ErrorClass::NETWORK;
        }

        // Eksik VERİ (marka yok, görsel yok, kategori eşleşmemiş): satıcı
        // düzeltene kadar yeniden denemek boşunadır ve sebebi geciktirir.
        if ($e instanceof ListingNotPublishable) {
            return ErrorClass::VALIDATION;
        }

        if (! $e instanceof RequestException) {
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
            // Kalan 4xx iş kuralı ihlalidir: kullanıcı müdahalesi gerekir ve
            // yeniden denemek bütçe israfıdır.
            $status >= 400 => ErrorClass::VALIDATION,
            default => ErrorClass::SERVER_ERROR,
        };
    }

    // ------------------------------------------------------------- webhook

    /**
     * TRENDYOL WEBHOOK GÖNDERMEZ — HER ZAMAN FALSE.
     *
     * `true` dönseydi Trendyol adına imzasız sipariş enjekte etmenin kapısı
     * açılırdı. Doğrulanacak imza hiç gelmediği için doğru cevap "hayır"dır.
     *
     * @param  array<string, array<int, string|null>>  $headers
     */
    public function verifyWebhookSignature(string $raw, array $headers): bool
    {
        return false;
    }

    /**
     * Olay kimliği BAŞLIKTAN gelmez.
     *
     * Yoklamada kimlik sipariş numarası + durumdan türer (§4 · tekilleştirme
     * tablosu) ve onu yoklama işi üretir; burada uydurulacak bir değer yok.
     *
     * @param  array<string, array<int, string|null>>  $headers
     */
    public function extractEventId(array $headers): ?string
    {
        return null;
    }

    /** @param array<string, array<int, string|null>> $headers */
    public function extractEventType(array $headers): string
    {
        return 'order.polled';
    }

    // ------------------------------------------------------------- stok

    public function maxInventoryBatchSize(): int
    {
        // Stok-fiyat güncelleme uç noktası (§14 · adapter taslağı).
        return 1000;
    }

    /**
     * Stoğu MUTLAK değer olarak iter.
     *
     * Mimari Karar Dokümanı v2.2 · §1 · Karar 25, §7 · SupportsInventory,
     * §13 · Faz 2 ("Stok ve fiyat itme").
     *
     * DEĞİŞMEZ KURAL — MUTLAK DEĞER, DELTA ASLA:
     *   Kaybolan veya iki kez işlenen bir delta isteği kanaldaki bakiyeyi
     *   KALICI olarak kaydırır ve fark geri kazanılamaz. Mutlak değerde
     *   tekrar zararsızdır — yeniden denemenin güvenli olmasının ve
     *   mutabakatın çalışabilmesinin dayanağı budur.
     *
     * DEĞİŞMEZ KURAL — KİMLİK BARKODDUR, SAYIYA ÇEVRİLMEZ:
     *   Woo'da kimlik sayısal ürün kimliğidir ve o adapter `(int)` dönüşümü
     *   yapar. Aynı satır buraya kopyalansaydı harf içeren her barkod
     *   (`TSH-201`) `0`'a düşer ve istek yanlış ürüne giderdi ya da hiçbir
     *   şeyi güncellemezdi — kanal 200 döndüğü için senkron BAŞARILI
     *   görünürdü ve hata ancak mutabakat turunda ortaya çıkardı.
     *
     * DEĞİŞMEZ KURAL — STOK YÜKÜ FİYAT ALANI TAŞIMAZ:
     *   Uç nokta stok ve fiyatla paylaşılır ve KISMİ güncellemeyi
     *   destekler. Stok yükünde fiyat da gönderilseydi, panelden yapılmış
     *   ama henüz kanala gitmemiş bir fiyat değişikliği eski değerle
     *   EZİLİRDİ: stok her satışta gider, fiyat nadiren değişir — ezme
     *   sessiz ve sürekli olurdu.
     *
     * ASENKRON KABUL "UYGULANDI" DEMEK DEĞİLDİR: kanal `batchRequestId`
     * döner ve işi kuyruğuna alır. Kimlik sonuçta taşınır; gerçekten
     * uygulanıp uygulanmadığını mutabakat turu doğrular.
     */
    public function pushInventory(InventoryPushBatch $batch): AdapterResult
    {
        if ($batch->isEmpty()) {
            // Boş yükte çağrı yapılmaz: kota boşa gitmez ve kanal boş
            // `items` dizisini VALIDATION ile reddederdi — o hata KALICIDIR.
            return AdapterResult::success(['pushed' => 0]);
        }

        $items = array_map(
            static fn (array $item): array => [
                // Barkod OLDUĞU GİBİ; `(int)` dönüşümü YOK.
                'barcode' => (string) $item['external_id'],
                // MUTLAK değer. Kırpma OutboundQuantity'de yapıldı.
                'quantity' => $item['quantity'],
            ],
            $batch->toArray(),
        );

        $response = $this->post(
            $this->sellerUrl('inventory', 'products/price-and-inventory'),
            ['items' => $items],
        );

        // Başarısızlık İSTİSNA olarak yükselir (§7): sınıflandırma ve
        // yeniden deneme kararı PushInventory'deki tek try/catch'te toplanır.
        $response->throw();

        return AdapterResult::success([
            'pushed' => $batch->count(),
            'batch_request_id' => $response->json('batchRequestId'),
        ]);
    }

    /**
     * Uzak stok durumunu TOPLU okur — mutabakatın karşılaştırma girdisi.
     *
     * KİMLİĞİ OLMAYAN LISTING SORULMAZ: `external_id` NULL ise ürün kanala
     * hiç gitmemiştir. Hiç kimlik kalmazsa çağrı da YAPILMAZ — filtresiz
     * istek kanalın TÜM kataloğunu geri getirirdi.
     *
     * BAŞARISIZ YANIT YÜKSELTİLİR: `json()` bir 500 gövdesinde de dizi
     * döndürür ve boş snapshot mutabakatta "kanalda ürün yok" diye okunup
     * `REMOTE_MISSING` üretirdi — oysa olan yalnızca geçici bir hatadır.
     *
     * @param  list<Listing>  $listings
     */
    public function fetchInventory(array $listings): RemoteInventorySnapshot
    {
        $rows = $this->fetchRemoteRows($listings);

        if ($rows === null) {
            return new RemoteInventorySnapshot([]);
        }

        $quantities = [];

        foreach ($rows as $barcode => $row) {
            $quantities[$barcode] = $row['quantity'];
        }

        // Okuma anı taşınır: gecikmeli okuma sürüklenme sanılmamalı (§10).
        return new RemoteInventorySnapshot($quantities, new DateTimeImmutable);
    }

    // ------------------------------------------------------------- fiyat

    public function maxPriceBatchSize(): int
    {
        return 1000;
    }

    /**
     * Fiyatı MUTLAK değer olarak iter — stokla AYNI uç nokta.
     *
     * Yüzde indirim veya delta gönderilmez; gerekçe stoktakiyle aynıdır.
     *
     * FİYAT YÜKÜ STOK ALANI TAŞIMAZ: simetrik kural. `quantity` de
     * gönderilseydi, yükü kuran taraf güncel bakiyeyi bilmediği için
     * kanaldaki stoğu bayat bir değerle ezerdi — üstelik satılmış ürünü
     * yeniden satışa açarak.
     *
     * `listPrice` ZORUNLUDUR: alan atlanırsa kanal `VALIDATION` döner ve o
     * hata KALICIDIR. Satıcı üstü çizili fiyat girmemişse satış fiyatı
     * kullanılır — kampanyasız ürün "düzeltilemez" damgasıyla ölmemeli.
     */
    public function pushPrices(PricePushBatch $batch): AdapterResult
    {
        if ($batch->isEmpty()) {
            return AdapterResult::success(['pushed' => 0]);
        }

        $items = array_map(
            static function (array $item): array {
                $salePrice = (float) $item['price'];

                return [
                    'barcode' => (string) $item['external_id'],
                    'salePrice' => $salePrice,
                    // Üstü çizili fiyat yoksa satış fiyatı: alan zorunlu.
                    'listPrice' => isset($item['compare_at_price'])
                        ? (float) $item['compare_at_price']
                        : $salePrice,
                ];
            },
            $batch->items,
        );

        $response = $this->post(
            $this->sellerUrl('inventory', 'products/price-and-inventory'),
            ['items' => $items],
        );

        $response->throw();

        return AdapterResult::success([
            'pushed' => $batch->count(),
            'batch_request_id' => $response->json('batchRequestId'),
        ]);
    }

    // ------------------------------------------------------- toplu iş sonucu

    public function batchIdFrom(AdapterResult $result): ?string
    {
        $id = $result->data['batch_request_id'] ?? null;

        return is_scalar($id) && trim((string) $id) !== '' ? (string) $id : null;
    }

    public function batchRetentionSeconds(SyncDomain $domain): int
    {
        return self::BATCH_RETENTION_SECONDS;
    }

    /**
     * Stok-fiyat toplu işinin satır sonucu — `getBatchRequestResult`.
     *
     * Ürün yaratmada zaten kullanılan uç nokta (`batchFailure`): stok-fiyat
     * işi de AYNI `products/batch-requests/{id}` altında sorgulanır
     * (V3.0 §09.3 "batchRequestId yoklaması").
     *
     * - 404 → iş unutuldu, `expired` (red UYDURULMAZ).
     * - Üst düzey `status` `COMPLETED` değilse iş sürüyor.
     * - DOĞRULANMADI: stok-fiyat yanıtında üst düzey `status` alanının hep
     *   geldiği. Gelmezse iş yalnız HER satır SUCCESS/FAILED olduğunda
     *   bitmiş sayılır.
     * - Satır anahtarı `requestItem.barcode` (gönderdiğimiz barkod), yoksa
     *   satırın kendi `barcode`'u. DOĞRULANMADI: alan adı resmi örnekten,
     *   gerçek hesapta ölçülmedi.
     * - `failureReasons` metin listesi; nesne gelirse `message`/`reason`.
     */
    public function fetchBatchStatus(string $batchId, SyncDomain $domain): BatchStatus
    {
        $response = $this->get($this->sellerUrl('product', 'products/batch-requests/'.rawurlencode($batchId)));

        if ($response->status() === 404) {
            return BatchStatus::expired();
        }

        $response->throw();

        $items = array_values(array_filter((array) ($response->json('items') ?? []), 'is_array'));
        $status = strtoupper(trim((string) ($response->json('status') ?? '')));
        $terminal = static fn (array $item): bool => in_array(
            strtoupper((string) ($item['status'] ?? '')),
            ['SUCCESS', 'FAILED'],
            true,
        );

        if ($status !== '' && $status !== 'COMPLETED') {
            return BatchStatus::pending();
        }

        if ($status === '' && ($items === [] || count(array_filter($items, $terminal)) !== count($items))) {
            return BatchStatus::pending();
        }

        $failed = [];
        $succeeded = [];
        $unmatched = [];

        foreach ($items as $item) {
            $request = is_array($item['requestItem'] ?? null) ? $item['requestItem'] : [];
            $barcode = trim((string) ($request['barcode'] ?? $item['barcode'] ?? ''));
            $itemStatus = strtoupper((string) ($item['status'] ?? ''));

            if ($itemStatus === 'SUCCESS' && $barcode !== '') {
                $succeeded[] = $barcode;

                continue;
            }

            if ($itemStatus !== 'FAILED') {
                continue;
            }

            $reason = self::failureText($item['failureReasons'] ?? [])
                ?? 'Trendyol toplu işi satırı reddetti (sebep belirtilmedi).';

            if ($barcode === '') {
                $unmatched[] = $reason;

                continue;
            }

            $failed[$barcode] = new BatchItemFailure($reason);
        }

        return BatchStatus::completed(failed: $failed, succeeded: $succeeded, unmatched: $unmatched);
    }

    /**
     * Sebep listesi → tek metin; boşsa null.
     */
    private static function failureText(mixed $reasons): ?string
    {
        $out = [];

        foreach ((array) $reasons as $reason) {
            if (is_array($reason)) {
                $reason = $reason['message'] ?? $reason['reason'] ?? null;
            }

            if (is_string($reason) && trim($reason) !== '') {
                $out[] = trim($reason);
            }
        }

        return $out === [] ? null : implode(' · ', array_unique($out));
    }

    /**
     * Uzak fiyatı TOPLU okur.
     *
     * Fiyat STRING taşınır: float para birimi için güvenilir değildir ve
     * yuvarlama hataları kuruş kayması üretir.
     *
     * @param  list<Listing>  $listings
     */
    public function fetchPrices(array $listings): RemotePriceSnapshot
    {
        $rows = $this->fetchRemoteRows($listings);

        if ($rows === null) {
            return new RemotePriceSnapshot([]);
        }

        $prices = [];

        foreach ($rows as $barcode => $row) {
            $prices[$barcode] = $row['sale_price'];
        }

        return new RemotePriceSnapshot($prices, new DateTimeImmutable);
    }

    /**
     * Uzak ürün satırlarını barkodla toplu okur — stok ve fiyat ORTAK.
     *
     * İki okuma yolu aynı uç noktayı ve aynı filtreyi kullanır; ayrı
     * yazılsalardı "kimliksiz listing sorulmaz" ve "başarısız yanıt
     * yükseltilir" kurallarının biri değişince diğeri sessizce geride
     * kalırdı.
     *
     * @param  list<Listing>  $listings
     * @return array<string, array<string, mixed>>|null Sorulacak kimlik yoksa null
     */
    private function fetchRemoteRows(array $listings): ?array
    {
        $barcodes = $this->barcodesOf($listings);

        // Filtresiz istek kanalın TÜM kataloğunu getirirdi.
        if ($barcodes === []) {
            return null;
        }

        return $this->approvedVariants($barcodes);
    }

    /**
     * Onaylı ürünlerin varyantları, barkoda göre — Product V2.
     *
     * Mimari değişiklik (A11 ④): V1 `product/sellers/{id}/products` düz
     * satır dönüyordu; V2 `products/approved` İÇERİK → `variants[]`
     * döner, stok `stock.quantity`, fiyat `price.salePrice` altındadır.
     * Eski adlarla okunsaydı her ürün stok 0 / fiyat 0 görünür ve
     * mutabakat bütün kataloğu "sürüklenmiş" sanıp yeniden iterdi.
     *
     * ⚠️ İSTEK BAŞINA EN FAZLA 50 BARKOD, sayfa en fazla 100 (doküman).
     * V1 kodu bütün barkodları virgülle tek `barcode` parametresine
     * koyuyordu — kanal onu TEK barkod sayar ve hiçbirini bulmazdı.
     *
     * İçerik, sorulmayan kardeş varyantları da döndürür; yalnızca
     * sorulan barkodlar alınır.
     *
     * @param  list<string>  $barcodes
     * @return array<string, array{barcode: string, content_id: string|null, title: string|null, url: string|null, quantity: int, sale_price: string, sellable: bool, lock_reason: string|null, raw: array<string, mixed>}>
     */
    private function approvedVariants(array $barcodes): array
    {
        $found = [];

        foreach (array_chunk($barcodes, self::BARCODES_PER_REQUEST) as $chunk) {
            $wanted = array_flip($chunk);

            foreach ($this->pages('products/approved', ['barcodes' => implode(',', $chunk)], self::APPROVED_PAGE_SIZE) as $product) {
                foreach ((array) ($product['variants'] ?? []) as $variant) {
                    $barcode = is_array($variant) ? (string) ($variant['barcode'] ?? '') : '';

                    if ($barcode === '' || ! isset($wanted[$barcode])) {
                        continue;
                    }

                    $found[$barcode] = [
                        'barcode' => $barcode,
                        'content_id' => isset($product['contentId']) ? (string) $product['contentId'] : null,
                        'title' => isset($product['title']) ? (string) $product['title'] : null,
                        'url' => isset($variant['productUrl']) ? (string) $variant['productUrl'] : null,
                        // `stock` nesnesi miktarsız gelebilir (hiç stok
                        // girilmemiş varyant) — o 0'dır.
                        'quantity' => (int) ($variant['stock']['quantity'] ?? 0),
                        'sale_price' => (string) ($variant['price']['salePrice'] ?? '0'),
                        'sellable' => (bool) ($variant['onSale'] ?? false)
                            && ! ($variant['archived'] ?? false)
                            && ! ($variant['locked'] ?? false)
                            && ! ($variant['blacklisted'] ?? false),
                        'lock_reason' => isset($variant['lockReason']) ? (string) $variant['lockReason'] : null,
                        'raw' => [...$variant, 'contentId' => $product['contentId'] ?? null],
                    ];
                }
            }
        }

        return $found;
    }

    /**
     * Onaysız ürünler, barkoda göre — Product V2 `products/unapproved`.
     *
     * Onaysız gövdede `variants[]` YOKTUR; barkod satırın kendisindedir.
     * `status` verilirse (`rejected`, `pendingApproval`) yalnızca o
     * durumdakiler döner.
     *
     * @param  list<string>  $barcodes
     * @return array<string, array<string, mixed>>
     */
    private function unapprovedProducts(array $barcodes, ?string $status = null): array
    {
        $found = [];

        foreach (array_chunk($barcodes, self::BARCODES_PER_REQUEST) as $chunk) {
            $wanted = array_flip($chunk);
            $query = array_filter(['barcodes' => implode(',', $chunk), 'status' => $status]);

            foreach ($this->pages('products/unapproved', $query, self::UNAPPROVED_PAGE_SIZE) as $row) {
                $barcode = (string) ($row['barcode'] ?? '');

                if ($barcode !== '' && isset($wanted[$barcode])) {
                    $found[$barcode] = $row;
                }
            }
        }

        return $found;
    }

    /**
     * Ürün filtresinin bütün sayfaları.
     *
     * BAŞARISIZ YANIT YÜKSELTİLİR: `json()` bir 500 gövdesinde de dizi
     * döndürür ve boş sonuç "kanalda ürün yok" diye okunurdu.
     *
     * @param  array<string, mixed>  $query
     * @return \Generator<int, array<string, mixed>>
     */
    private function pages(string $endpoint, array $query, int $size): \Generator
    {
        $page = 0;

        do {
            $response = $this->get($this->sellerUrl('product', $endpoint), [...$query, 'page' => $page, 'size' => $size]);

            $response->throw();

            foreach ((array) ($response->json('content') ?? []) as $row) {
                if (is_array($row)) {
                    yield $row;
                }
            }

            $page++;
        } while ($page < (int) ($response->json('totalPages') ?? 1));
    }

    /**
     * @param  list<Listing>  $listings
     * @return list<string>
     */
    private function barcodesOf(array $listings): array
    {
        $barcodes = [];

        foreach ($listings as $listing) {
            if ($listing->external_id !== null && $listing->external_id !== '') {
                $barcodes[] = (string) $listing->external_id;
            }
        }

        return array_values(array_unique($barcodes));
    }

    // ------------------------------------------------- katalog içe aktarma

    /**
     * Satıcının Trendyol'daki onaylı ürünlerini sayfa sayfa okur — §7 ·
     * SupportsCatalogImport. 6 Eki 2026'ya kadar YOKTU: Trendyol satıcısı
     * mevcut kataloğunu 34Pazar'a hiç çekemiyordu (panel "ürün çekmeyi
     * destekleyen kanal yok" diyordu).
     *
     * Trendyol'da bir İÇERİK (`contentId`) altında birden çok VARYANT
     * (beden/renk) durur; kanonik model 1 ürün = 1 varyanttır. Her varyant
     * ayrı ürün olur, içerik kimliği `external_parent_id`'ye yazılır ve
     * panel bunları ekranda gruplar (Shopify ile aynı).
     *
     * KİMLİK BARKODDUR: gönderim (`batchResult`) ve okuma
     * (`approvedVariants`) ilanı barkodla tanır. İçe aktarılan ürün bu
     * barkodla CANLI ilana bağlanmazsa ilk gönderim Trendyol'da KOPYA
     * ürün yaratırdı.
     *
     * SKU: satıcının `stockCode`'u, yoksa barkod. Gerçek hesapta (2.918
     * ürün) `stockCode` boş geldi — barkod Trendyol'da zaten benzersizdir.
     *
     * ARŞİVLİ VARYANT ALINMAZ: satıcı onu Trendyol'da kaldırmıştır; stok
     * gönderilse bile satılamaz.
     *
     * İmleç sayfa numarasıdır (Trendyol `page`, 0'dan başlar).
     */
    public function fetchProductPage(?string $cursor = null): RemoteProductPage
    {
        $page = $cursor === null ? 0 : (int) $cursor;

        $response = $this->get($this->sellerUrl('product', 'products/approved'), [
            'page' => $page,
            'size' => self::APPROVED_PAGE_SIZE,
        ]);

        $response->throw();

        $products = [];
        $archived = 0;

        foreach ((array) ($response->json('content') ?? []) as $content) {
            if (! is_array($content)) {
                continue;
            }

            foreach ((array) ($content['variants'] ?? []) as $variant) {
                if (! is_array($variant)) {
                    continue;
                }

                if (self::flag($variant['archived'] ?? false)) {
                    $archived++;

                    continue;
                }

                $products[] = $this->toRemoteProduct($content, $variant);
            }
        }

        $totalPages = (int) ($response->json('totalPages') ?? 1);

        return new RemoteProductPage(
            products: $products,
            nextCursor: $page + 1 < $totalPages ? (string) ($page + 1) : null,
            hasMore: $page + 1 < $totalPages,
            archived: $archived,
        );
    }

    /**
     * Tur başına en fazla 50 sayfa — 100'lük sayfayla 5.000 içerik.
     *
     * Emniyet sınırıdır (bkz. Woo). Trendyol `page` ile 10.000 kaydın
     * ötesine geçmez; o büyüklükte `nextPageToken` gerekir — ayrı madde.
     */
    public function maxImportPages(): int
    {
        return 50;
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $variant
     */
    private function toRemoteProduct(array $content, array $variant): RemoteProduct
    {
        $barcode = trim((string) ($variant['barcode'] ?? ''));
        $stockCode = trim((string) ($variant['stockCode'] ?? ''));
        $contentId = isset($content['contentId']) ? (string) $content['contentId'] : null;
        $brand = is_array($content['brand'] ?? null) ? trim((string) ($content['brand']['name'] ?? '')) : '';
        $description = trim((string) ($content['description'] ?? ''));
        $url = isset($variant['productUrl']) ? (string) $variant['productUrl'] : null;

        return new RemoteProduct(
            externalId: $barcode,
            sku: $stockCode !== '' ? $stockCode : ($barcode !== '' ? $barcode : null),
            title: isset($content['title']) ? (string) $content['title'] : null,
            // Fiyat STRING kalır — float dönüşümü kuruş kayması üretir.
            price: isset($variant['price']['salePrice']) ? (string) $variant['price']['salePrice'] : null,
            // Stok nesnesi miktarsız gelebilir (hiç stok girilmemiş) — o 0'dır.
            quantity: (int) ($variant['stock']['quantity'] ?? 0),
            description: $description !== '' ? $description : null,
            brand: $brand !== '' ? $brand : null,
            barcode: $barcode !== '' ? $barcode : null,
            status: self::flag($variant['onSale'] ?? false) ? 'on_sale' : 'not_on_sale',
            images: array_values(array_filter(array_map(
                static fn (mixed $image): string => is_array($image) ? (string) ($image['url'] ?? '') : '',
                (array) ($content['images'] ?? []),
            ), static fn (string $url): bool => str_starts_with($url, 'https://'))),
            raw: [...$variant, 'contentId' => $contentId],
            listingIdentity: $barcode === '' ? [] : array_filter([
                'external_id' => $barcode,
                'external_parent_id' => $contentId,
                'external_url' => $url,
            ], static fn (?string $value): bool => $value !== null && $value !== ''),
            currency: $this->channelCurrency(),
            options: self::variantOptions($variant),
            // Ülke mağazasının fiyatı başka birimde, metni başka dildedir:
            // aynı SKU'lu mevcut ürünü EZMEZ, yalnız ilan bağı kurulur.
            overwritesExisting: $this->storefront() === null,
        );
    }

    /**
     * Varyantı kardeşlerinden ayıran öznitelikler (ADR-003): Beden, Renk…
     *
     * Product V2 `products/approved` yanıtında `variants[].attributes[]`
     * `{attributeId, attributeName, attributeValue, attributeValueId}`
     * taşır (developers.trendyol.com · Ürün Filtreleme - Onaylı Ürün v2,
     * 11 Eki 2026 okundu). İçerik düzeyindeki `attributes` (materyal, yaş
     * grubu…) bütün varyantlarda aynıdır ve seçenek DEĞİLDİR — alınmaz.
     *
     * @param  array<string, mixed>  $variant
     * @return array<string, string>
     */
    private static function variantOptions(array $variant): array
    {
        $options = [];

        foreach ((array) ($variant['attributes'] ?? []) as $attribute) {
            if (! is_array($attribute)) {
                continue;
            }

            $name = trim((string) ($attribute['attributeName'] ?? ''));
            $value = trim((string) ($attribute['attributeValue'] ?? ''));

            if ($name !== '' && $value !== '') {
                $options[$name] = $value;
            }
        }

        return $options;
    }

    /** Trendyol bayrakları JSON'da bool, bazı uçlarda "true"/"false" metni gelir. */
    private static function flag(mixed $value): bool
    {
        return $value === true || (is_string($value) && strtolower($value) === 'true');
    }

    // ------------------------------------------------------------- katalog

    /**
     * Ürünü kanala aktarır — Product V2 `v2/products`.
     *
     * TRENDYOL ÜRÜN YARATMAYI ASENKRON YAPAR: yanıt `batchRequestId`
     * döner, ürün kimliği DEĞİL. Kimlik BARKODDUR ve onu biz belirleriz —
     * bu yüzden `external_id` yükten okunur, yanıttan değil.
     *
     * ⚠️ TOPLU İŞ KİMLİĞİ SAKLANIR (`channel_metadata.batch_request_ids`).
     * Kanal kalemi toplu işin İÇİNDE reddederse HTTP yanıtı yine 200'dür;
     * kimlik saklanmasaydı red hiçbir yerde görünmez ve ürün sonsuza dek
     * "onay bekliyor" kalırdı. Onay takibi bu kimlikle sonucu okur.
     *
     * BAŞARISIZLIKTA İSTİSNA FIRLATILIR, `failure()` DÖNMEZ (§7).
     */
    public function createListing(ListingPayload $payload): AdapterResult
    {
        $this->assertContentPublishable();

        $mapper = new ListingMapper;
        $item = $mapper->toChannelItem($payload, $this->listingContext($payload, $mapper));

        $response = $this->post($this->sellerUrl('product', 'v2/products'), ['items' => [$item]]);

        $response->throw();

        return $this->batchResult($item['barcode'], [$response->json('batchRequestId')]);
    }

    /**
     * Var olan ürünü günceller — ürünün DURUMUNA göre farklı uç nokta.
     *
     * Onaylı ürün: içerik `content-bulk-update` (contentId ile) + varyant
     * alanları `variant-bulk-update` (barkod ile). Onaysız (bekleyen ya da
     * reddedilmiş) ürün: `unapproved-bulk-update`, yaratmayla aynı gövde.
     *
     * V1 kodu güncellemeyi YARATMA uç noktasına yolluyordu; V2'de aynı
     * barkodla ikinci yaratma kalıcı hata verir.
     */
    public function updateListing(ListingPayload $payload): AdapterResult
    {
        $this->assertContentPublishable();

        $mapper = new ListingMapper;
        $context = $this->listingContext($payload, $mapper);
        $variantItem = $mapper->toVariantUpdate($payload, $context);
        $barcode = (string) ($payload->listing->external_id ?? $variantItem['barcode']);

        $approved = $this->approvedVariants([$barcode])[$barcode] ?? null;

        if ($approved !== null && $approved['content_id'] !== null) {
            $content = $this->post(
                $this->sellerUrl('product', 'products/content-bulk-update'),
                ['items' => [$mapper->toContentUpdate($payload, (int) $approved['content_id'])]],
            );
            $content->throw();

            $variant = $this->post(
                $this->sellerUrl('product', 'products/variant-bulk-update'),
                ['items' => [[...$variantItem, 'barcode' => $barcode]]],
            );
            $variant->throw();

            return $this->batchResult(
                $barcode,
                [$content->json('batchRequestId'), $variant->json('batchRequestId')],
                ['content_id' => $approved['content_id']],
            );
        }

        $item = [...$mapper->toChannelItem($payload, $context), 'barcode' => $barcode];

        $response = $this->post($this->sellerUrl('product', 'products/unapproved-bulk-update'), ['items' => [$item]]);

        $response->throw();

        return $this->batchResult($barcode, [$response->json('batchRequestId')]);
    }

    /**
     * Ülke mağazasına İÇERİK gönderilmez; stok ve fiyat gider.
     *
     * KDV oranları, kategori ağacı ve zorunlu alanlar ülkeye göre değişir;
     * bizdeki ağaç ve eşleştirmeler Türkiye mağazasınındır. TR oranıyla
     * (%20) açılan ürün ya reddedilir ya da yanlış vergiyle yayına girerdi.
     */
    private function assertContentPublishable(): void
    {
        if ($this->storefront() !== null) {
            throw new ListingNotPublishable(
                'Trendyol ülke mağazasına ürün açma ve içerik güncelleme desteklenmiyor; '
                .'ürünü Trendyol satıcı panelinden açıp buraya içe aktarın. Stok ve fiyat gönderilir.'
            );
        }
    }

    /**
     * @param  list<mixed>  $batchIds
     * @param  array<string, mixed>  $metadata
     */
    private function batchResult(string $barcode, array $batchIds, array $metadata = []): AdapterResult
    {
        $batchIds = array_values(array_filter(
            array_map(static fn (mixed $id): string => is_scalar($id) ? (string) $id : '', $batchIds),
            static fn (string $id): bool => $id !== '',
        ));

        return AdapterResult::success([
            // Kimlik BARKODDUR — yanıttaki batch kimliği değil.
            'external_id' => $barcode,
            'batch_request_id' => $batchIds[0] ?? null,
            // SON gönderimin toplu işleri: eski kimlikler EZİLİR, çünkü
            // onay takibi yalnızca güncel gönderimin sonucunu sormalı.
            'channel_metadata' => [...$metadata, 'batch_request_ids' => $batchIds],
        ]);
    }

    /**
     * Ürün yükünün katalog dışı kısmı: kanaldaki marka kimliği ve bağlantı
     * ayarları (KDV, desi, adresler).
     */
    private function listingContext(ListingPayload $payload, ListingMapper $mapper): ListingContext
    {
        $settings = $this->connection->settings ?? [];

        $vatRate = $settings[self::VAT_RATE_KEY] ?? null;
        // Türkçe ondalık virgülü: "1,5" sessizce varsayılana düşmemeli.
        $weight = str_replace(',', '.', (string) ($settings[self::DIMENSIONAL_WEIGHT_KEY] ?? ''));
        $shipment = $settings[self::SHIPMENT_ADDRESS_KEY] ?? null;
        $returning = $settings[self::RETURNING_ADDRESS_KEY] ?? null;

        return new ListingContext(
            brandId: $this->brandId($mapper->brandName($payload)),
            vatRate: is_numeric($vatRate) ? (int) $vatRate : self::DEFAULT_VAT_RATE,
            dimensionalWeight: is_numeric($weight) && (float) $weight > 0
                ? (float) $weight
                : self::DEFAULT_DIMENSIONAL_WEIGHT,
            shipmentAddressId: is_numeric($shipment) ? (int) $shipment : null,
            returningAddressId: is_numeric($returning) ? (int) $returning : null,
        );
    }

    /**
     * Marka ADINDAN Trendyol marka kimliği (`product/brands/by-name`).
     *
     * ⚠️ TAM EŞLEŞME, harf duyarlı (kanal da öyle arar). "Nike" için
     * "Nike Kids" seçilseydi ürün YANLIŞ markayla açılır ve marka
     * onaydan sonra değiştirilemez. Bulunamazsa ürün durur ve satıcı
     * kanaldaki adayları görür.
     *
     * Yalnızca BULUNAN kimlik önbelleğe alınır: "yok" önbelleklenseydi
     * satıcı markayı Trendyol'a başvurup açtırdıktan sonra bir gün boyunca
     * hâlâ "yok" görürdü.
     */
    private function brandId(string $name): int
    {
        $cacheKey = 'trendyol:brand:'.sha1($name);
        $cached = Cache::get($cacheKey);

        if (is_int($cached)) {
            return $cached;
        }

        $response = $this->get(self::baseUrl().'/product/brands/by-name', ['name' => $name]);

        $response->throw();

        $candidates = [];

        foreach ((array) $response->json() as $brand) {
            if (! is_array($brand) || ! isset($brand['id'], $brand['name'])) {
                continue;
            }

            if ((string) $brand['name'] === $name) {
                Cache::put($cacheKey, (int) $brand['id'], self::BRAND_CACHE_SECONDS);

                return (int) $brand['id'];
            }

            $candidates[] = (string) $brand['name'];
        }

        throw new ListingNotPublishable($candidates === []
            ? "\"{$name}\" markası Trendyol'da yok; markayı Trendyol satıcı panelinden açtırmanız gerekir."
            : "\"{$name}\" markası Trendyol'da birebir bulunamadı. Benzerleri: ".implode(', ', array_slice($candidates, 0, 5)).'. Üründeki marka adını bunlardan biriyle aynı yazın.');
    }

    public function delist(Listing $listing): AdapterResult
    {
        throw $this->notImplemented('listeden çıkarma');
    }

    /**
     * Kanalda aynı barkodlu ürün var mı — KOPYA LİSTELEME KORUMASI.
     *
     * Satıcı ürünü daha önce Trendyol panelinden açmış olabilir.
     * Sormadan yaratmak kopya listeleme üretir ve geri alınamaz: yorumlar,
     * sıralama ve SEO geçmişi ilk üründe kalır.
     */
    public function findExistingListing(Variant $variant): ?RemoteListing
    {
        $barcode = $variant->barcode ?? $variant->sku;

        if ($barcode === null || trim((string) $barcode) === '') {
            return null;
        }

        $barcode = (string) $barcode;

        $approved = $this->approvedVariants([$barcode])[$barcode] ?? null;

        if ($approved !== null) {
            return new RemoteListing(
                externalId: $barcode,
                title: $approved['title'],
                url: $approved['url'],
                raw: $approved['raw'],
            );
        }

        // ⚠️ ONAY BEKLEYEN ÜRÜN DE "VAR" SAYILIR. Yalnızca onaylılara
        // bakılsaydı satıcının panelden açtığı ama henüz onaylanmamış
        // ürün görünmez, aynı barkod ikinci kez gönderilir ve kanal onu
        // kalıcı `VALIDATION` ile reddederdi.
        $pending = $this->unapprovedProducts([$barcode])[$barcode] ?? null;

        if ($pending !== null) {
            return new RemoteListing(
                externalId: $barcode,
                title: isset($pending['title']) ? (string) $pending['title'] : null,
                url: null,
                raw: $pending,
            );
        }

        return null;
    }

    public function fetchListing(Listing $listing): ?RemoteListing
    {
        throw $this->notImplemented('uzak listing okuma');
    }

    // ------------------------------------------------------------- sipariş

    /**
     * Siparişleri YOKLAMA ile çeker — webhook yoktur.
     *
     * Mimari Karar Dokümanı v2.2 · §13 · Faz 2 ("Sipariş yoklaması"),
     * §7 · SupportsOrders, §14.
     *
     * TARİH MİLİSANİYE EPOCH'TUR: Trendyol saniye kabul etmez. Saniye
     * gönderilseydi pencere 1970'e düşer ve kanal TÜM sipariş geçmişini
     * döndürürdü — ilk turda binlerce sipariş, tükenen kota ve saatlerce
     * süren bir tur.
     *
     * HAM GÖVDE DÖNER: ayrıştırma `parseOrderEvent` ile SONRA yapılır.
     * Sıra bilinçlidir — ayrıştırma hatası siparişin kaybolmasına değil,
     * inbox satırının hata durumuna düşmesine yol açar.
     *
     * BAŞARISIZ YANIT YÜKSELTİLİR: `json()` bir 500 gövdesinde de dizi
     * döndürür ve boş sayfa "yeni sipariş yok" diye okunurdu; imleç
     * ilerler ve o penceredeki siparişler bir daha HİÇ sorulmazdı.
     */
    public function fetchOrders(CarbonInterface $since, ?string $cursor = null): OrderPage
    {
        $page = $cursor === null ? 0 : max(0, (int) $cursor);

        $response = $this->get($this->sellerUrl('order', 'v2/orders'), [
            // MİLİSANİYE — saniye değil.
            'startDate' => $since->getTimestampMs(),
            'page' => $page,
            'size' => self::ORDER_PAGE_SIZE,
            // Eskiden yeniye: tur yarıda kalırsa imleç en eski işlenmemiş
            // siparişin gerisinde kalır ve hiçbir şey atlanmaz.
            'orderByField' => 'PackageLastModifiedDate',
            'orderByDirection' => 'ASC',
        ]);

        // Sessizce boş sayfaya düşme — yükselt.
        $response->throw();

        $orders = array_values(array_filter(
            (array) ($response->json('content') ?? []),
            'is_array',
        ));

        if ($this->recognisesExports()) {
            $orders = array_map(self::withDestinationCountry(...), $orders);
        }

        $totalPages = (int) ($response->json('totalPages') ?? 1);
        $hasMore = $page + 1 < $totalPages;

        return new OrderPage(
            orders: $orders,
            nextCursor: $hasMore ? (string) ($page + 1) : null,
            hasMore: $hasMore,
        );
    }

    /**
     * Yoklanan siparişin olay kimliği — `{orderNumber}:{status}`.
     *
     * ⚠️ KİMLİK DURUMU TAŞIR. Yalnızca sipariş numarasına bağlansaydı aynı
     * siparişin sonraki İPTALİ birincil tekillik indeksine takılır ve
     * `insertOrIgnore` tarafından SESSİZCE YUTULURDU — stok geri
     * eklenmez, bakiye kalıcı eksik kalırdı (§1 · Karar 24).
     *
     * `parseOrderEvent()` ile AYNI biçimi üretir ve bu bir tesadüf
     * değildir: normalizer `external_event_id`'yi çıpası olarak kullanır,
     * ayrışsalardı inbox satırı ile `order_events` satırı farklı
     * kimliklere bağlanırdı.
     *
     * @param  array<string, mixed>  $order
     */
    public function pollingEventIdFor(array $order): ?string
    {
        $package = self::packageId($order);

        if ($package === null) {
            return null;
        }

        $status = self::packageStatus($order);

        return $status === '' ? $package : "{$package}:{$status}";
    }

    /**
     * Ham Trendyol siparişini kanonik olaya çevirir — TİP dahil.
     *
     * DEĞİŞMEZ KURAL — TİP AYRIMI (§1 · Karar 24):
     *   created / updated / cancelled / returned AYRI yollara gider. Tek
     *   yola sokulsaydı iptal ve iade siparişin yeniden yaratılması gibi
     *   işlenir ve stok İKİ KEZ düşerdi.
     *
     * DEĞİŞMEZ KURAL — BİLİNMEYEN DURUM `updated`:
     *   Trendyol durum listesini genişletebilir. Bilinmeyen bir durumu
     *   `created` saymak var olan siparişi yeniden yaratmayı denerdi;
     *   `cancelled` saymak satılmış stoğu geri eklerdi. İkisi de bakiyeyi
     *   bozar. `updated` stok hareketi ÜRETMEZ ve güvenli olanıdır.
     *
     * ÇIPA DURUMU TAŞIR: `externalRef` stok hareketi idempotency
     * anahtarının çıpasıdır ve yalnızca sipariş numarasına bağlansaydı
     * aynı siparişin iptali ile iadesi `order_events` üzerinde çakışır,
     * ikincisi sessizce yutulurdu.
     */
    public function parseOrderEvent(InboxMessage $message): ?NormalizedOrderEvent
    {
        /** @var array<string, mixed> $payload */
        $payload = is_array($message->payload) ? $message->payload : [];

        $package = self::packageId($payload);

        if ($package === null) {
            // Kimliksiz gövdeden sipariş yaratılamaz; satır hata durumuna
            // düşer ve elle incelenir — sessizce yutulmaz.
            return null;
        }

        $orderNumber = (string) ($payload['orderNumber'] ?? $package);
        $status = self::packageStatus($payload);
        $type = self::STATUS_TO_TYPE[$status] ?? 'updated';

        return new NormalizedOrderEvent(
            type: $type,
            // ⚠️ SİPARİŞ BİRİMİ PAKETTİR, sipariş numarası DEĞİL. Bir
            // sipariş birden çok pakete bölünebilir; numaraya bağlansaydı
            // ikinci paketin `created`'ı "bu sipariş zaten alınmış" diye
            // atlanır ve o paketin stoğu HİÇ düşmezdi. Numara
            // `external_number` olarak görünür kalır.
            externalOrderId: $package,
            // Çıpa DURUMU taşır — aynı paketin iki olayı çakışamaz.
            externalRef: $message->external_event_id ?? "{$package}:{$status}",
            payload: $this->toCanonicalOrderPayload($payload, $type, $orderNumber, $status),
            // Olay anı = paketin son değişikliği (gerçek UTC); sipariş
            // anı ayrı. İkisi aynı alandan okunuyordu: iptal de siparişin
            // verildiği dakikada görünüyordu.
            occurredAt: self::epochMs($payload['lastModifiedDate'] ?? null) ?? $this->placedAt($payload),
            placedAt: $this->placedAt($payload),
        );
    }

    /**
     * Trendyol gövdesini `OrderPayloadMapper`'ın beklediği biçime çevirir.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function toCanonicalOrderPayload(array $payload, string $type, string $orderNumber, string $status): array
    {
        // v2 alanları `package*` önekini taşır; eski adlar geri düşüş.
        $total = $payload['packageTotalPrice'] ?? $payload['totalPrice'] ?? '0';

        return [
            'type' => $type,
            'external_number' => $orderNumber,
            'status' => $status !== '' ? $status : 'pending',
            'financial_status' => $status === 'Returned' ? 'refunded' : null,
            // S4 · İADE STOĞU TALEP (claim) YOLUNDAN döner: paket `Returned`
            // tüm paketi ve hiçbir birim kimliğini taşımaz; ürünün depoya
            // döndüğünü de kanıtlamaz. Bu yol stoğa dokunsaydı aynı iade
            // claim yolunda İKİNCİ kez stoklanırdı (farklı olay kimliği).
            'returns_restocked_via_claims' => true,
            'currency' => (string) ($payload['currencyCode'] ?? $this->channelCurrency()),
            'subtotal' => (string) $total,
            'shipping_total' => (string) ($payload['totalShippingPrice'] ?? '0'),
            'tax_total' => '0',
            'grand_total' => (string) ($payload['packageGrossAmount'] ?? $payload['grossAmount'] ?? $total),
            'lines' => $this->orderLines($payload),
            // Kişisel veri taşınmaz; yalnızca referans.
            'customer_ref' => array_filter([
                'external_customer_id' => isset($payload['customerId'])
                    ? (string) $payload['customerId']
                    : null,
            ]),
            ...$this->exportFields($payload),
        ];
    }

    /**
     * Yurt dışı siparişi tanınıyor mu?
     *
     * Ülke mağazası bağlantısı zaten yenidir. Türkiye mağazasında ise
     * `services.trendyol.export_orders` açılana kadar yük bugünküyle
     * BİREBİR aynı kalır: açmak bu siparişlerin faturasını durdurur ve o
     * karar canlı satıcıları etkiler.
     */
    private function recognisesExports(): bool
    {
        return $this->storefront() !== null || (bool) config('services.trendyol.export_orders', false);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    private function exportFields(array $payload): array
    {
        if (! $this->recognisesExports()) {
            return [];
        }

        return array_filter([
            'export_type' => $this->exportType($payload)?->value,
            'destination_country' => self::destinationCountry($payload),
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * ⚠️ TÜR ÜLKEDEN TÜRETİLMEZ: belge "micro alanı countryCode'dan
     * bağımsızdır, eşlemeyin" der. Yalnız kanalın bayrakları okunur
     * (`is4P`, `3pByTrendyol`, `micro`). Aracılık önce gelir: orada fatura
     * ALICISI değişir ve mikro ihracat uyarısı satıcıyı yanlış yönlendirirdi.
     *
     * @param  array<string, mixed>  $package
     */
    private function exportType(array $package): ?ExportType
    {
        return match (true) {
            $this->storefront() !== null => ExportType::FOREIGN_STOREFRONT,
            self::flag($package['is4P'] ?? false) => ExportType::CHANNEL_INTERMEDIARY,
            self::flag($package['3pByTrendyol'] ?? false) => ExportType::EXPORT_PARTNER,
            self::flag($package['micro'] ?? false) => ExportType::MICRO_EXPORT,
            default => null,
        };
    }

    /**
     * Siparişin ülkesi: `orderCountryCode`, yoksa teslimat adresininki.
     *
     * @param  array<string, mixed>  $package
     */
    private static function destinationCountry(array $package): ?string
    {
        $address = is_array($package['shipmentAddress'] ?? null) ? $package['shipmentAddress'] : [];

        foreach ([$package['orderCountryCode'] ?? null, $package['destinationCountryCode'] ?? null, $address['countryCode'] ?? null] as $code) {
            if (is_string($code) && preg_match('/^[A-Za-z]{2}$/', trim($code)) === 1) {
                return strtoupper(trim($code));
            }
        }

        return null;
    }

    /**
     * Ülke kodunu adresin DIŞINA kopyalar.
     *
     * Gelen kutusu adres nesnesini bütünüyle maskeler (`PersonalDataMask`);
     * ülke yalnız orada gelirse ayrıştırma onu hiç göremezdi. Ülke kodu tek
     * başına kişisel veri değildir, adresin kalanı maskeli kalır.
     *
     * @param  array<string, mixed>  $package
     * @return array<string, mixed>
     */
    private static function withDestinationCountry(array $package): array
    {
        $country = self::destinationCountry($package);

        return $country === null ? $package : [...$package, 'destinationCountryCode' => $country];
    }

    /**
     * Sipariş kalemleri.
     *
     * SKU `stockCode`, boşsa barkod (`lineSku`). Eşleşmezse
     * `order_lines.variant_id` NULL kalır, satır PENDING olur ve sipariş
     * KAYBEDİLMEZ (Karar 24).
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function orderLines(array $payload): array
    {
        $lines = [];

        foreach ((array) ($payload['lines'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $quantity = (int) ($item['quantity'] ?? 0);

            // v2: `lineId`, `lineUnitPrice`, `lineGrossAmount`, `stockCode`.
            $lines[] = [
                'external_line_id' => (string) ($item['lineId'] ?? $item['id'] ?? ''),
                // İÇE AKTARMAYLA AYNI KURAL: `stockCode`, boşsa barkod.
                // Önce barkod okunuyordu; 34Pazar'dan gönderilen üründe
                // stockCode = varyant SKU'su, barkod ayrıdır ve kalem hiçbir
                // varyantla eşleşmez, stok SESSİZCE düşmezdi (gerçek
                // siparişte bulundu, 6 Eki).
                'sku' => self::lineSku($item),
                'title' => (string) ($item['productName'] ?? $item['barcode'] ?? ''),
                'quantity' => $quantity,
                'unit_price' => (string) ($item['lineUnitPrice'] ?? $item['price'] ?? $item['amount'] ?? '0'),
                'line_total' => (string) ($item['lineGrossAmount'] ?? $item['amount'] ?? '0'),
                // FİNANS GÖRÜNTÜSÜ (ADR-002): `lineUnitPrice` indirim düşülmüş,
                // KDV dahil birim (fatura yolu da bunu brüt birim sayar);
                // `lineGrossAmount` kanalın brüt kalem tutarı. İndirim ikisinin
                // farkından türer. ⚠️ Anlam gerçek indirimli pakette DOĞRULANMALI.
                ...LineFinancials::from(
                    gross: $item['lineGrossAmount'] ?? null,
                    net: LineFinancials::times($item['lineUnitPrice'] ?? null, $quantity),
                    vatRate: $item['vatRate'] ?? null,
                    includesVat: true,
                    source: [
                        'lineUnitPrice' => $item['lineUnitPrice'] ?? null,
                        'lineGrossAmount' => $item['lineGrossAmount'] ?? null,
                        'vatRate' => $item['vatRate'] ?? null,
                        'quantity' => $quantity,
                    ],
                ),
            ];
        }

        return $lines;
    }

    /**
     * Sipariş kaleminin SKU'su — içe aktarmadaki kuralla AYNI.
     *
     * @param  array<string, mixed>  $item
     */
    private static function lineSku(array $item): string
    {
        foreach (['stockCode', 'merchantSku', 'barcode'] as $key) {
            $value = trim((string) ($item[$key] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * Paket kimliği — v2'de `shipmentPackageId`, eski gövdede `id`.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function packageId(array $payload): ?string
    {
        $id = $payload['shipmentPackageId'] ?? $payload['id'] ?? null;

        return $id === null || (string) $id === '' ? null : (string) $id;
    }

    /**
     * Paket durumu — v2'de `shipmentPackageStatus`, yoksa `status`.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function packageStatus(array $payload): string
    {
        return (string) ($payload['shipmentPackageStatus'] ?? $payload['status'] ?? '');
    }

    /**
     * Siparişin verildiği an.
     *
     * ⚠️ `orderDate` TÜRKİYE SAATİNİ UTC GİBİ taşır (+3 saat ileri). Gerçek
     * siparişte ölçüldü (6 Eki): `orderDate` 16:51:50Z, aynı anın
     * `lastModifiedDate`'i 13:52:11Z, sipariş gerçekte 16:52 TR'de
     * verildi. Düzeltilmeseydi panel saati 3 saat ileri gösterir ve
     * "bağlantıdan sonra mı verildi" kararı (A14) 3 saatlik pencerede
     * yanlış tarafa düşerdi — bağlantıdan önce verilmiş sipariş yeniden
     * yaratılıp stok iki kez düşebilirdi.
     *
     * @param  array<string, mixed>  $payload
     */
    private function placedAt(array $payload): ?DateTimeImmutable
    {
        $orderDate = self::epochMs($payload['orderDate'] ?? null);

        return $orderDate?->modify('-'.self::ORDER_DATE_OFFSET_HOURS.' hours')
            ?? self::epochMs($payload['lastModifiedDate'] ?? null);
    }

    /** Kanal milisaniye epoch gönderir. */
    private static function epochMs(mixed $raw): ?DateTimeImmutable
    {
        if (! is_numeric($raw)) {
            return null;
        }

        return new DateTimeImmutable('@'.intdiv((int) $raw, 1000));
    }

    /**
     * Fatura taslağı — paket Trendyol'dan ANLIK okunur, hiçbir yere yazılmaz.
     *
     * Alıcı (ad, fatura adresi, TCKN/VKN) sipariş alımında maskelenir
     * (`PersonalDataMask`); fatura anında yalnız bu paket istenir ve
     * `InvoiceDraft` bellekte entegratöre gider.
     *
     * KALEMLER DE BURADAN: `vatRate` ve `lineUnitPrice` (indirim düşülmüş,
     * KDV dahil) yalnız kanal yanıtında vardır; `order_lines`'ta KDV oranı
     * tutulmaz. İptal/tedarik edilemeyen kalem faturaya girmez.
     *
     * ⚠️ KURUMSAL ALICI: `commercial` + 10 haneli VKN → firma adına fatura
     * (`invoiceAddress.company`). Bireyselde TCKN paylaşılmamışsa
     * 11111111111 (GİB'in kabul ettiği anonim kimlik).
     *
     * ⚠️ TARİH PENCERESİ: Trendyol filtre verilse bile tarih aralığı
     * olmadan yalnız son günlere bakar; paket sipariş anının çevresinde
     * aranır (gerçek hesapta doğrulanacak).
     */
    public function fetchInvoiceDraft(Order $order): InvoiceDraft
    {
        $package = $this->findPackage($order);

        if ($package === null) {
            throw new InvoiceDataUnavailable('Paket Trendyol\'da bulunamadı.');
        }

        if (in_array(self::packageStatus($package), ['Cancelled', 'UnSupplied'], true)) {
            throw new InvoiceDataUnavailable('Paket iptal edilmiş; fatura kesilmez.');
        }

        // Sipariş kaydında tür boş olabilir (ayar sonradan açıldı); canlı
        // paket son sözü söyler.
        $export = $this->recognisesExports() ? $this->exportType($package) : null;

        if ($export !== null) {
            throw new InvoiceDataUnavailable($export->invoiceNotice());
        }

        $lines = [];

        foreach ((array) ($package['lines'] ?? []) as $item) {
            if (! is_array($item) || in_array($item['orderLineItemStatusName'] ?? null, ['Cancelled', 'UnSupplied'], true)) {
                continue;
            }

            if (! is_numeric($item['vatRate'] ?? null)) {
                // Yanlış KDV'li fatura yasal hatadır — varsayılanla kesilmez.
                throw new InvoiceDataUnavailable('Trendyol kalemde KDV oranı göndermedi.');
            }

            $lines[] = new InvoiceLine(
                description: (string) ($item['productName'] ?? $item['barcode'] ?? 'Ürün'),
                quantity: max(1, (int) ($item['quantity'] ?? 1)),
                grossUnitPrice: (string) ($item['lineUnitPrice'] ?? $item['price'] ?? '0'),
                vatRate: (int) round((float) $item['vatRate']),
                sku: self::lineSku($item) ?: null,
            );
        }

        if ($lines === []) {
            throw new InvoiceDataUnavailable('Pakette faturalanacak kalem yok.');
        }

        return new InvoiceDraft(
            buyer: self::invoiceBuyer($package),
            lines: $lines,
            orderNumber: (string) ($package['orderNumber'] ?? $order->external_number ?? $order->external_id),
            orderedAt: $this->placedAt($package) ?? new DateTimeImmutable,
            platformName: 'Trendyol',
            platformUrl: 'https://www.trendyol.com',
            currency: (string) ($package['currencyCode'] ?? $this->channelCurrency()),
        );
    }

    /** @param array<string, mixed> $package */
    private static function invoiceBuyer(array $package): InvoiceBuyer
    {
        $address = is_array($package['invoiceAddress'] ?? null) ? $package['invoiceAddress'] : [];

        $text = static fn (mixed $v): ?string => is_scalar($v) && trim((string) $v) !== '' ? trim((string) $v) : null;

        $vkn = preg_replace('/\D/', '', (string) ($text($package['taxNumber'] ?? null) ?? $text($address['taxNumber'] ?? null) ?? ''));
        $company = $text($address['company'] ?? null);
        $isCompany = (bool) ($package['commercial'] ?? false) && strlen((string) $vkn) === 10;

        $tckn = preg_replace('/\D/', '', (string) ($text($package['identityNumber'] ?? null) ?? ''));

        $person = $text($address['fullName'] ?? null)
            ?? $text(trim(($address['firstName'] ?? '').' '.($address['lastName'] ?? '')))
            ?? $text(trim(($package['customerFirstName'] ?? '').' '.($package['customerLastName'] ?? '')))
            ?? 'Nihai Tüketici';

        return new InvoiceBuyer(
            name: $isCompany ? ($company ?? $person) : $person,
            isCompany: $isCompany,
            taxNumber: $isCompany ? (string) $vkn : (strlen((string) $tckn) === 11 ? (string) $tckn : InvoiceBuyer::ANONYMOUS_TCKN),
            taxOffice: $isCompany ? $text($address['taxOffice'] ?? null) : null,
            address: $text($address['fullAddress'] ?? null)
                ?? $text(trim(($address['address1'] ?? '').' '.($address['address2'] ?? '')))
                ?? '-',
            city: $text($address['city'] ?? null),
            district: $text($address['district'] ?? null),
            email: $text($package['customerEmail'] ?? null),
            countryCode: strtoupper($text($address['countryCode'] ?? null) ?? 'TR'),
        );
    }

    /** Trendyol belgesi: dosya en fazla 10 MB. */
    public function maxInvoiceFileBytes(): int
    {
        return self::INVOICE_FILE_MAX_BYTES;
    }

    /**
     * Kesilen faturanın PDF'ini pakete ekler — `seller-invoice-file`.
     *
     * Belgeden ölçüldü (developers.trendyol.com v2.0 · uploadInvoiceFile,
     * 10 Eki 2026): `POST {taban}/sellers/{id}/seller-invoice-file`, servis
     * öneki YOK (`order/` değil), multipart alanları `shipmentPackageId`
     * (zorunlu), `file` (PDF/JPEG/PNG, ≤10 MB), `invoiceDateTime` (unix sn
     * ya da ms) ve `invoiceNumber` (`^[A-Za-z0-9]{3}\d{13}$`). Son ikisi
     * belgede yalnız MİKRO İHRACAT siparişinde zorunlu.
     *
     * ⚠️ DOSYA ALANININ ADI `file` — OpenAPI referansı böyle der; rehber
     * sayfası "form-data (file)" yazar ama bir yerde "invoiceFile" geçer.
     * GERÇEK HESAPTA DOĞRULANACAK: yanlış adda kanal 400 döner ve yükleme
     * kalıcı "reddetti" görünür.
     *
     * ⚠️ NUMARA VE TARİH YURT İÇİ PAKETTE DE GÖNDERİLİR — biçime uyuyorsa.
     * Mikro ihracat paketi yalnız `services.trendyol.export_orders` açıkken
     * ayırt edilir (ve ona fatura kesilmez); kapalıyken numara atlansaydı o
     * paket "Invoice information is required for Micro export types" ile
     * kalıcı reddedilirdi. Yurt içinde fazladan alanın kabul edildiği
     * GERÇEK HESAPTA DOĞRULANACAK. Biçime uymayan numara (seri ayarı
     * farklı entegratör) hiç gönderilmez: yanlış biçim 400'dür ve kalıcıdır.
     *
     * ⚠️ İLERİ TARİHLİ FATURA REDDEDİLİR ("A future-dated invoice cannot be
     * added"): tarih kesim anıdır, saat farkına karşı şimdiden ileri olamaz.
     *
     * ⚠️ 409 = PAKETİN FATURASI ZATEN VAR → BAŞARI. Yanıtı kaybolan başarılı
     * yükleme yeniden denenince 409 alır; hata sayılsaydı satıcı yüklenmiş
     * faturayı "yüklenemedi" görür ve elle yüklemeye kalkardı. Satıcı
     * Trendyol panelinden kendisi yüklediyse de paketin faturası vardır.
     * Silme ucu yalnız LİNK için var (`seller-invoice-links/delete`);
     * dosyanın değiştirilmesi bizden yapılamaz.
     *
     * v3.0 belgesindeki aynı uç `storeFrontCode` başlığı ister — o sürüm
     * Körfez (uluslararası) mağazaları içindir; TR satıcısı v2.0'ı kullanır.
     */
    public function uploadInvoice(Order $order, Invoice $invoice, string $pdf, string $filename): AdapterResult
    {
        // İş indirmeyi zaten sınırlar; burada yine bakılır çünkü kanal
        // büyük dosyayı 400 ile reddeder ve istek kotası boşa gider.
        if (strlen($pdf) > self::INVOICE_FILE_MAX_BYTES) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Fatura dosyası Trendyol sınırını (10 MB) aşıyor.');
        }

        $fields = ['shipmentPackageId' => (string) $order->external_id];

        $number = trim((string) $invoice->invoice_number);

        if (preg_match(self::INVOICE_NUMBER_PATTERN, $number) === 1) {
            $issuedAt = $invoice->issued_at === null ? now() : CarbonImmutable::instance($invoice->issued_at);

            $fields['invoiceNumber'] = $number;
            // Saniye; ileri tarih reddedilir.
            $fields['invoiceDateTime'] = (string) min($issuedAt->getTimestamp(), now()->getTimestamp());
        }

        $response = $this->client->upload(
            $this->sellerUrl('', 'seller-invoice-file'),
            $fields,
            'file',
            $pdf,
            $filename,
            headers: $this->defaultHeaders(),
        );

        if ($response->status() === 409) {
            return AdapterResult::success(['already_uploaded' => true]);
        }

        $response->throw();

        return AdapterResult::success(['already_uploaded' => false]);
    }

    /**
     * Siparişin paketini Trendyol'dan ANLIK okur (fatura taslağı ve kargo
     * etiketi ortak kullanır); bulunamazsa null.
     *
     * @return array<string, mixed>|null
     */
    private function findPackage(Order $order): ?array
    {
        $placed = $order->placed_at === null ? null : CarbonImmutable::instance($order->placed_at);

        $response = $this->get($this->sellerUrl('order', 'v2/orders'), array_filter([
            'shipmentPackageIds' => $order->external_id,
            'orderNumber' => $order->external_number,
            'startDate' => $placed?->subDay()->getTimestampMs(),
            'endDate' => $placed === null ? null : min($placed->addDays(13)->getTimestampMs(), now()->getTimestampMs()),
            'page' => 0,
            'size' => 50,
        ], static fn (mixed $v): bool => $v !== null && $v !== ''));

        $response->throw();

        $package = null;

        foreach ((array) ($response->json('content') ?? []) as $row) {
            if (is_array($row) && self::packageId($row) === $order->external_id) {
                $package = $row;
            }
        }

        return $package;
    }

    /**
     * Ortak etiket sürecindeki taşıyıcılar (belge: "TEX ve Aras Kargo by
     * Trendyol", Trendyol ödemeli). Eşleşme adapter İÇİNDE kalır; çekirdek
     * yalnız `commonLabelEligible` okur.
     *
     * ⚠️ NOT LIVE VERIFIED: canlı hesabımızın tek paketi "Yurtiçi Kargo
     * Marketplace" ile geldi (11 Eki); TEX/Aras paketinin `cargoProviderName`
     * metni görülmedi. Ad tanınmazsa satır "kargo firması desteklenmiyor"
     * olur — yanlış pozitifle istek gönderilmez; kesin karar yine kanalın
     * cevabıdır.
     */
    private const COMMON_LABEL_CARRIERS = ['trendyol express', 'tex', 'aras'];

    public function fetchShipment(Order $order): ShipmentInfo
    {
        $package = $this->findPackage($order);

        if ($package === null) {
            throw new LabelRejected(FulfillmentReason::SHIPMENT_NOT_FOUND, 'Paket Trendyol\'da bulunamadı.');
        }

        $provider = trim((string) ($package['cargoProviderName'] ?? ''));
        $tracking = trim((string) ($package['cargoTrackingNumber'] ?? ''));
        $key = mb_strtolower($provider);
        $eligible = false;

        foreach (self::COMMON_LABEL_CARRIERS as $carrier) {
            if ($key === $carrier || str_starts_with($key, $carrier.' ')) {
                $eligible = true;
            }
        }

        $state = self::ORDER_STATE_MAP[self::orderStateKey(self::packageStatus($package))] ?? null;
        $boxes = (int) ($package['boxQuantity'] ?? 0);

        return new ShipmentInfo(
            packageId: (string) $order->external_id,
            trackingNumber: $tracking === '' || $tracking === '0' ? null : $tracking,
            cargoProvider: $provider === '' ? null : $provider,
            commonLabelEligible: $eligible,
            state: $state === null ? null : OrderState::from($state),
            boxQuantity: max($boxes, 1),
        );
    }

    /**
     * `POST /sellers/{id}/common-label/{cargoTrackingNumber}` — gövde
     * `{format: ZPL, boxQuantity}`; başarı 200, gövdesiz (belge, 11 Eki).
     * Belge "PICKING ya da INVOICED durumundan sonra" istenmesini önerir.
     */
    public function requestCommonLabel(ShipmentInfo $shipment, int $boxQuantity): void
    {
        $response = $this->post(
            $this->sellerUrl('', 'common-label/'.rawurlencode((string) $shipment->trackingNumber)),
            ['format' => 'ZPL', 'boxQuantity' => max($boxQuantity, 1)],
        );

        $this->rejectCommonLabelError($response);
        $response->throw();
    }

    /**
     * `GET /sellers/{id}/common-label/{cargoTrackingNumber}` →
     * `{data: [{label, format}]}`, kutu başına bir etiket. Boş liste ya da
     * 404 = henüz hazır değil.
     */
    public function fetchCommonLabel(ShipmentInfo $shipment): ?CommonLabel
    {
        $response = $this->get($this->sellerUrl('', 'common-label/'.rawurlencode((string) $shipment->trackingNumber)));

        if ($response->status() === 404) {
            return null;
        }

        $this->rejectCommonLabelError($response);
        $response->throw();

        $labels = [];

        foreach ((array) ($response->json('data') ?? []) as $row) {
            $label = is_array($row) ? ($row['label'] ?? null) : null;

            if (is_string($label) && $label !== '') {
                $labels[] = ['format' => strtoupper((string) ($row['format'] ?? 'ZPL')), 'label' => $label];
            }
        }

        return $labels === [] ? null : new CommonLabel($labels);
    }

    /**
     * Kanalın KESİN retlerini sebep koduna çevirir; geçici hataları
     * (5xx, 429) çağırana `throw()` ile bırakır.
     *
     * Canlıda gözlenen (11 Eki, GET): 400 `{"error":{"errors":[{"type":
     * "COMMON_LABEL_NOT_ALLOWED","title":"Bu servisi kullanmak için
     * yetkiniz bulunmamaktadır…"}]}}`. Belgedeki diğerleri: 400 "kargo takip
     * numarasını kontrol edin", 404 "Shipment not found".
     */
    private function rejectCommonLabelError(Response $response): void
    {
        $status = $response->status();

        if ($status < 400 || $status >= 500 || $status === 429) {
            return;
        }

        $body = $response->body();
        $type = '';

        foreach ((array) ($response->json('error.errors') ?? $response->json('errors') ?? []) as $error) {
            if (is_array($error) && isset($error['type'])) {
                $type = (string) $error['type'];
            }
        }

        $detail = mb_substr($body, 0, 500);

        throw match (true) {
            $type === 'COMMON_LABEL_NOT_ALLOWED' => new LabelRejected(FulfillmentReason::COMMON_LABEL_NOT_AUTHORIZED, $detail),
            $status === 404 => new LabelRejected(FulfillmentReason::SHIPMENT_NOT_FOUND, $detail),
            $status === 401, $status === 403 => new LabelRejected(FulfillmentReason::CHANNEL_UNAVAILABLE, $detail),
            default => new LabelRejected(FulfillmentReason::LABEL_CREATION_FAILED, $detail),
        };
    }

    public function acknowledgeOrder(Order $order): AdapterResult
    {
        throw $this->notImplemented('sipariş onaylama');
    }

    // ------------------------------------------------------------ taksonomi

    public function fetchCategoryTree(): CategoryTreeSnapshot
    {
        return $this->taxonomy()->fetchTree();
    }

    /** @return array<string, mixed> */
    public function fetchCategoryAttributes(string $categoryId): array
    {
        return $this->taxonomy()->fetchAttributes($categoryId);
    }

    /**
     * Taksonomi sürümü — AĞACI ÇEKİP İÇERİĞİNDEN türetir.
     *
     * Kanal bir sürüm numarası vermediği için "sürüm değişti mi" sorusu
     * ancak ağaç okunarak cevaplanabilir. Çağıran zaten ağacı çekecekse
     * `fetchCategoryTree()` kullanmalı ve sürümü snapshot'tan okumalıdır;
     * bu metot iki kez çekmeye yol açar.
     */
    public function taxonomyVersion(): string
    {
        return $this->fetchCategoryTree()->version;
    }

    // ---------------------------------------------------------------- onay

    /**
     * Onay durumlarını TOPLU okur.
     *
     * Mimari Karar Dokümanı v2.2 · §7 · SupportsApprovalWorkflow, §14.
     *
     * TOPLU OKUNUR: listing başına ayrı istek, 500 ürünlü katalogda 500
     * istek demektir ve kotayı anlamsızca tüketir.
     *
     * KİMLİĞİ OLMAYAN LISTING SORULMAZ: `external_id` NULL ise ürün kanala
     * hiç gitmemiştir. Hiç kimlik kalmazsa çağrı da YAPILMAZ — boş bir
     * filtreyle istek atmak kanalın TÜM kataloğunu geri getirirdi.
     *
     * YANITTA OLMAYAN LISTING İÇİN DURUM UYDURULMAZ: Trendyol yeni
     * gönderilen ürünü listeye hemen koymaz ve yokluğu red saymak satıcıyı
     * var olmayan bir hatayı düzeltmeye gönderirdi. Anahtar yoksa
     * `statusFor()` null döner ve çekirdek satıra dokunmaz.
     *
     * BAŞARISIZ YANIT YÜKSELTİLİR: `json()` bir 500 gövdesinde de dizi
     * döndürür ve boş sonuç "hiçbiri onaylanmadı" diye yorumlanırdı —
     * taksonomide bire bir aynı hata yaşandı.
     *
     * @param  list<Listing>  $listings
     */
    public function fetchApprovalStatus(array $listings): ApprovalStatusBatch
    {
        $barcodes = $this->barcodesOf($listings);

        // Sorulacak kimlik yoksa çağrı yapılmaz: filtresiz istek kanalın
        // tüm kataloğunu getirirdi.
        if ($barcodes === []) {
            return new ApprovalStatusBatch([]);
        }

        $statuses = [];

        // ⚠️ `onSale` ONAY ÖLÇÜSÜ DEĞİLDİR. Ürün stok 0 ile yaratılır ve
        // Trendyol stoksuz ürünü `onSale: false` gösterir. Onu "inactive"
        // saymak listing'i `pending_approval`'da tutardı; canlı olmayan
        // listing'e stok gitmez, stok gitmeyen ürün de hiç satışa açılmaz —
        // her Trendyol ürünü sonsuza dek kilitli kalırdı (gerçek hesapta
        // bulundu, 6 Eki). Yalnız kanalın kendi engelleri satışı kapatır.
        foreach ($this->approvedVariants($barcodes) as $barcode => $row) {
            $raw = $row['raw'];
            $blocked = (bool) ($raw['archived'] ?? false)
                || (bool) ($raw['locked'] ?? false)
                || (bool) ($raw['blacklisted'] ?? false);

            $statuses[$barcode] = [
                'status' => $blocked ? 'inactive' : 'approved',
                'reason' => $blocked ? $row['lock_reason'] : null,
            ];
        }

        $remaining = array_values(array_diff($barcodes, array_keys($statuses)));

        // ⚠️ YALNIZCA `rejected` SORULUR. V1 kodu `approved: false` olan
        // HER satırı red sayıyordu — onay BEKLEYEN ürün de "reddedildi"
        // görünür ve satıcı var olmayan bir hatayı düzeltmeye giderdi.
        // Bekleyen ürün için durum uydurulmaz (sınıf notu).
        if ($remaining !== []) {
            foreach ($this->unapprovedProducts($remaining, 'rejected') as $barcode => $row) {
                $statuses[$barcode] = [
                    'status' => 'rejected',
                    'reason' => $this->rejectionReason($row),
                ];
            }
        }

        // ⚠️ TOPLU İŞTE REDDEDİLEN KALEM ÜRÜN OLARAK HİÇ OLUŞMAZ ve iki
        // filtrede de görünmez. Sonucu okunmasaydı satıcı "onay bekliyor"
        // yazısına sonsuza dek bakardı (A11 ④b).
        foreach ($listings as $listing) {
            $barcode = (string) $listing->external_id;

            if ($barcode === '' || isset($statuses[$barcode])) {
                continue;
            }

            $failure = $this->batchFailure((array) ($listing->channel_metadata['batch_request_ids'] ?? []));

            if ($failure !== null) {
                $statuses[$barcode] = ['status' => 'rejected', 'reason' => $failure];
            }
        }

        return new ApprovalStatusBatch($statuses, new DateTimeImmutable);
    }

    /**
     * Toplu işlerin başarısız kalem sebepleri; hepsi başarılı ya da henüz
     * bitmemişse null.
     *
     * Kanal sonucu sınırlı süre saklar (ürün işlerinde ~4 saat): süresi
     * dolmuş iş 404 döner ve "bilinmiyor" sayılır — red UYDURULMAZ.
     *
     * @param  list<mixed>  $batchIds
     */
    private function batchFailure(array $batchIds): ?string
    {
        $reasons = [];

        foreach ($batchIds as $batchId) {
            if (! is_scalar($batchId) || (string) $batchId === '') {
                continue;
            }

            $response = $this->get($this->sellerUrl('product', 'products/batch-requests/'.rawurlencode((string) $batchId)));

            if ($response->status() === 404) {
                continue;
            }

            $response->throw();

            if ($response->json('status') !== 'COMPLETED') {
                continue;
            }

            foreach ((array) ($response->json('items') ?? []) as $item) {
                if (! is_array($item) || ($item['status'] ?? null) !== 'FAILED') {
                    continue;
                }

                foreach ((array) ($item['failureReasons'] ?? []) as $reason) {
                    if (is_string($reason) && $reason !== '') {
                        $reasons[] = $reason;
                    }
                }

                // Sebepsiz başarısızlık da başarısızlıktır.
                if ($reasons === []) {
                    $reasons[] = 'Trendyol toplu işi kalemi reddetti (sebep belirtilmedi).';
                }
            }
        }

        return $reasons === [] ? null : implode(' · ', array_unique($reasons));
    }

    /**
     * Red sebebi — kanal onu iç içe bir listede taşır.
     *
     * SEBEP GÖSTERİLMEK ZORUNDADIR: "reddedildi" tek başına satıcıya ne
     * düzelteceğini söylemez. Birden çok sebep varsa hepsi birleştirilir;
     * ilkini almak satıcıyı düzeltip yeniden reddedilmeye gönderirdi.
     * V2: `{rejectReason, rejectReasonDetail}` — ikisi de gösterilir;
     * ayrıntı ne yapılacağını söyler.
     *
     * @param  array<string, mixed>  $row
     */
    private function rejectionReason(array $row): ?string
    {
        $details = $row['rejectReasonDetails'] ?? [];

        if (! is_array($details) || $details === []) {
            return null;
        }

        $reasons = [];

        foreach ($details as $detail) {
            $reason = is_array($detail)
                ? implode(': ', array_filter([
                    $detail['rejectReason'] ?? $detail['reason'] ?? null,
                    $detail['rejectReasonDetail'] ?? null,
                ], static fn (mixed $v): bool => is_string($v) && $v !== ''))
                : $detail;

            if (is_string($reason) && $reason !== '') {
                $reasons[] = $reason;
            }
        }

        return $reasons === [] ? null : implode(' · ', $reasons);
    }

    // ------------------------------------------------------------------ iç

    /**
     * Taksonomi istemcisi.
     *
     * Ağaç uç noktası satıcıya özgü DEĞİLDİR (kategori ağacı tüm satıcılar
     * için aynıdır), bu yüzden `supplierPath()` kullanılmaz.
     *
     * ⚠️ ÜLKE MAĞAZASI BAŞLIĞI GÖNDERİLMEZ: ağaç kiracısızdır ve bütün
     * Trendyol satıcılarınca paylaşılır. Bir satıcının SA bağlantısı
     * taramaya denk gelseydi Türkiye satıcılarının ağacı değişirdi.
     */
    private function taxonomy(): TaxonomyClient
    {
        return new TaxonomyClient($this->client, self::baseUrl(), $this->userAgentHeader());
    }

    // ------------------------------------------------ finans defteri (S1)

    /** @return list<string> */
    public function financialSources(): array
    {
        return ['settlements', 'otherfinancials'];
    }

    /** Cari hesap ekstresi: `startDate`–`endDate` en fazla 15 gün. */
    public function financialWindowDays(): int
    {
        return 15;
    }

    /**
     * Cari hesap ekstresi — `finance/che/sellers/{id}/{settlements|otherfinancials}`.
     *
     * Canlıda doğrulandı (11 Eki 2026): `transactionTypes` virgüllü enum
     * listesi kabul edilir, tarih milisaniye, sayfa zarfı
     * `{page,size,totalPages,totalElements,content}`. Yanıtta tür TÜRKÇE
     * etiketle döner ve belgede olmayan `currency` alanı vardır.
     *
     * Tutarlar JSON sayısıdır; decimal string'e çevrilir, float hesap
     * yapılmaz. Alan yoksa NULL — 0 uydurulmaz.
     */
    public function fetchFinancialPage(string $source, CarbonInterface $from, CarbonInterface $to, int $page): RemoteFinancialPage
    {
        $types = TrendyolFinancialTypes::QUERY_TYPES[$source]
            ?? throw new RuntimeException("Bilinmeyen Trendyol finans kaynağı: {$source}");

        $response = $this->get($this->sellerUrl('finance/che', $source), [
            'transactionTypes' => $types,
            'startDate' => $from->getTimestampMs(),
            'endDate' => $to->getTimestampMs(),
            'page' => $page,
            'size' => 500,
        ]);

        // HATA SAYFASI BOŞ SAYFA SAYILMAZ: 5xx/4xx sessizce geçilseydi imleç
        // o pencerenin ötesine ilerler ve penceredeki işlemler bir daha
        // sorulmazdı (testte yakalandı).
        $response->throw();

        $transactions = [];

        foreach ((array) ($response->json('content') ?? []) as $row) {
            if (! is_array($row) || ! isset($row['id'])) {
                continue;
            }

            $transactions[] = new RemoteFinancialTransaction(
                source: $source,
                externalId: (string) $row['id'],
                typeRaw: (string) ($row['transactionType'] ?? ''),
                debt: self::financeAmount($row['debt'] ?? null),
                credit: self::financeAmount($row['credit'] ?? null),
                commissionAmount: self::financeAmount($row['commissionAmount'] ?? null),
                commissionRate: self::financeAmount($row['commissionRate'] ?? null, 4),
                sellerRevenue: self::financeAmount($row['sellerRevenue'] ?? null),
                currency: self::financeText($row['currency'] ?? null),
                orderNumber: self::financeText($row['orderNumber'] ?? null),
                shipmentPackageId: self::financeText($row['shipmentPackageId'] ?? null),
                barcode: self::financeText($row['barcode'] ?? null),
                transactionDate: self::financeTime($row['transactionDate'] ?? null),
                paymentDate: self::financeTime($row['paymentDate'] ?? null),
                paymentOrderId: self::financeText($row['paymentOrderId'] ?? null),
                receiptId: self::financeText($row['receiptId'] ?? null),
                commissionInvoiceSerial: self::financeText($row['commissionInvoiceSerialNumber'] ?? null),
                description: self::financeText($row['description'] ?? null),
                raw: $row,
            );
        }

        return new RemoteFinancialPage(
            transactions: $transactions,
            page: (int) ($response->json('page') ?? $page),
            totalPages: (int) ($response->json('totalPages') ?? 0),
        );
    }

    private static function financeAmount(mixed $value, int $scale = 2): ?string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        // JSON sayısı float gelir; dizeye çevirip decimal olarak ölçeklenir
        // (339.91 → "339.91"), float aritmetiği yapılmaz.
        return Money::normalize(is_float($value) ? self::floatString($value) : (string) $value, $scale);
    }

    private static function floatString(float $value): string
    {
        // En kısa gidiş-dönüş gösterimi (serialize_precision = -1).
        return (string) json_encode($value);
    }

    private static function financeText(mixed $value): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return is_scalar($value) ? trim((string) $value) : null;
    }

    private static function financeTime(mixed $value): ?CarbonImmutable
    {
        return is_numeric($value) ? CarbonImmutable::createFromTimestampMsUTC((int) $value) : null;
    }

    /**
     * Her isteğe eklenen başlıklar.
     *
     * ⚠️ `User-Agent` ZORUNLUDUR: Trendyol başlıksız ya da biçimsiz
     * isteği 403 ile reddeder — anahtar DOĞRU olsa bile. 403 bizde
     * `AUTHENTICATION` sayılır ve KALICIDIR: satıcı "anahtarın yanlış"
     * uyarısıyla anahtarını defalarca yeniden girer, hiçbiri işe yaramaz
     * (`97a7eb7` hata biçimi). Biçim: `{satıcı ID} - {entegratör adı}`.
     *
     * İstekler YALNIZCA `get()`/`post()` üzerinden gider; doğrudan
     * `$this->client` çağrısı başlığı atlardı.
     *
     * @return array<string, string>
     */
    private function defaultHeaders(): array
    {
        $storefront = $this->storefront();

        return [
            ...$this->userAgentHeader(),
            ...$storefront === null ? [] : ['storeFrontCode' => $storefront->value],
        ];
    }

    /**
     * Bağlantının ülke mağazası; ayar yoksa null (Türkiye).
     *
     * ⚠️ TANINMAYAN KOD İSTİSNADIR, TÜRKİYE'YE DÜŞÜLMEZ: başlıksız isteği
     * Trendyol TR sayar. Sessizce düşülseydi Suudi Arabistan için girilen
     * 99 SAR, Türkiye mağazasında 99 TL olurdu.
     */
    private function storefront(): ?TrendyolStorefront
    {
        $code = trim((string) ($this->connection->settings[self::STOREFRONT_KEY] ?? ''));

        if ($code === '') {
            return null;
        }

        return TrendyolStorefront::tryFrom($code)
            ?? throw new RuntimeException("Tanınmayan Trendyol ülke mağazası: {$code}");
    }

    /** @return array<string, string> */
    private function userAgentHeader(): array
    {
        $name = trim((string) ($this->connection->settings[self::INTEGRATOR_NAME_KEY] ?? ''));

        return ['User-Agent' => $this->sellerId().' - '.($name !== '' ? $name : self::DEFAULT_INTEGRATOR_NAME)];
    }

    /** @param array<string, mixed> $query */
    private function get(string $endpoint, array $query = []): Response
    {
        return $this->client->get($endpoint, $query, headers: $this->defaultHeaders());
    }

    /** @param array<string, mixed> $body */
    private function post(string $endpoint, array $body): Response
    {
        return $this->client->post($endpoint, $body, headers: $this->defaultHeaders());
    }

    /** Satıcı kimliği; yoksa istisna — kimliksiz istek 403 alırdı. */
    private function sellerId(): string
    {
        $sellerId = (string) ($this->connection->settings[self::SELLER_ID_KEY] ?? '');

        if ($sellerId === '') {
            throw new RuntimeException(
                "Trendyol bağlantısında satıcı kimliği yok: {$this->connection->id}"
            );
        }

        return $sellerId;
    }

    /**
     * Satıcıya özgü TAM adres: `{taban}/{servis}/sellers/{id}/{uç}`.
     *
     * Satıcı kimliği YOL ÜZERİNDEDİR: doğru anahtarla yanlış kimlik başka
     * bir satıcının kaynağını ister ve 403 alır.
     *
     * ⚠️ ADRES TAM VERİLİR, `settings.base_url` OKUNMAZ. Eski yollar
     * (`sapigw/suppliers/{id}/...`) Trendyol'da kapatıldı ve panelden
     * kurulan bağlantının `base_url`'ü Woo ayrıştırıcısından
     * geliyordu — taban adresi satıcı değil kanal belirler.
     */
    private function sellerUrl(string $service, string $endpoint): string
    {
        $service = $service === '' ? '' : trim($service, '/').'/';

        return self::baseUrl()."/{$service}sellers/{$this->sellerId()}/".ltrim($endpoint, '/');
    }

    /**
     * Entegrasyon taban adresi. Yalnızca `services.trendyol.base_url` ile
     * (stage ortamı: `https://stageapigw.trendyol.com/integration`)
     * değişir; satıcı formundan GELMEZ — gelseydi anahtarlar satıcının
     * yazdığı herhangi bir adrese Basic auth ile gönderilirdi.
     */
    public static function baseUrl(): string
    {
        return rtrim((string) (config('services.trendyol.base_url') ?: self::BASE_URL), '/');
    }

    /**
     * Henüz yazılmamış yetenek — SESSİZCE BAŞARILI DÖNMEZ.
     *
     * `AdapterResult::success()` dönseydi senkron operasyonu tamamlandı
     * sanılır, `synced_version` ilerler ve kanalda hiçbir şey değişmemişken
     * satır "senkron" görünürdü — mutabakat bunu sürüklenme olarak bulana
     * kadar sessiz kalırdı.
     */
    private function notImplemented(string $what): RuntimeException
    {
        return new RuntimeException(
            "Trendyol {$what} henüz yazılmadı (§13 · Faz 2)."
        );
    }
}
