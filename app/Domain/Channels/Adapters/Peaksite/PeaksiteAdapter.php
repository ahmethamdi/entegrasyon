<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Peaksite;

use App\Domain\Channels\Contracts\AdapterResult;
use App\Domain\Channels\Contracts\ChannelAdapter;
use App\Domain\Channels\Contracts\DeclaresRequestQuota;
use App\Domain\Channels\Contracts\HealthResult;
use App\Domain\Channels\Contracts\MapsOrderState;
use App\Domain\Channels\Contracts\RateLimitProfile;
use App\Domain\Channels\Contracts\SupportsCatalogImport;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Contracts\SupportsInventory;
use App\Domain\Channels\Contracts\SupportsOrderReconciliation;
use App\Domain\Channels\Contracts\SupportsOrders;
use App\Domain\Channels\Contracts\SupportsPricing;
use App\Domain\Channels\Contracts\SupportsWebhookRegistration;
use App\Domain\Channels\Contracts\VerifiesWebhookSender;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Channels\Support\MapsOrderStateFromTable;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderRefund;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\NormalizedOrderEvent;
use App\Domain\Sync\Support\OrderPage;
use App\Domain\Sync\Support\PricePushBatch;
use App\Domain\Sync\Support\RecoveredOrderEvent;
use App\Domain\Sync\Support\RecoveredOrderPage;
use App\Domain\Sync\Support\RemoteInventorySnapshot;
use App\Domain\Sync\Support\RemotePriceSnapshot;
use App\Domain\Sync\Support\RemoteProductPage;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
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
 * YETENEKLER (seeder ile AYNI tutulur): içe aktarma, stok, fiyat, sipariş
 * (webhook + mutabakat), kargo. ÜRÜN AÇMA (`SupportsCatalog`) YOK: Peaksite
 * API'sinde ürün yaratma yoktur ve Peaksite satıcının KENDİ mağazasıdır —
 * ürünler oradan 34Pazar'a gelir, 34Pazar oraya ürün açmaz (ikas/Ticimax
 * profili).
 */
final class PeaksiteAdapter implements ChannelAdapter, MapsOrderState, SupportsCatalogImport, SupportsFulfillment, SupportsInventory, SupportsOrderReconciliation, SupportsOrders, SupportsPricing, SupportsWebhookRegistration, VerifiesWebhookSender
{
    use DeclaresRequestQuota;
    use MapsOrderStateFromTable;

    /**
     * Ham durum → kanonik durum (ADR-001). Durum `PeaksiteOrderNormalizer::
     * status()`'tan gelir — tam iade, kargo, sonra ödeme. TAM iade
     * (`refunded`) siparişi kapatır: stoğa dönmeyen iadede kalem sayaçları
     * değişmez ve sipariş yoksa "kargolanacak" kalırdı. KISMİ iade
     * (`partially_refunded`) yok: kalanı hâlâ gönderilecek, sonuç kalem
     * sayaçlarından türer.
     *
     * @var array<string, string>
     */
    private const ORDER_STATE_MAP = [
        'pending' => 'awaiting_payment',
        'authorized' => 'awaiting_payment',
        'partially_paid' => 'awaiting_shipment',
        'paid' => 'awaiting_shipment',
        'cash_on_delivery' => 'awaiting_shipment',
        'partial' => 'awaiting_shipment',
        'fulfilled' => 'shipped',
        'cancelled' => 'cancelled',
        'refunded' => 'returned',
    ];

    /**
     * İçe aktarma sayfası: 4 ürün × 10 varyant ≈ 695 maliyet puanı (sınır
     * 1.000, Peaksite şemasıyla ölçüldü). Maliyet `first` değerlerinden
     * hesaplanır, gerçek sayıdan değil; 10'dan çok varyantlı ürünün kalanı
     * ayrı sorguyla (`MORE_VARIANTS`, 40'lık) okunur.
     */
    private const IMPORT_PRODUCTS = 4;

    private const IMPORT_VARIANTS = 10;

    private const MORE_VARIANTS = 40;

    /** Ürün başına en çok bu kadar ek varyant sayfası (10 + 10×40 = 410 varyant). */
    private const MAX_VARIANT_PAGES = 10;

    /** Mutabakat: 15 sipariş ≈ 661 puan. */
    private const RECONCILE_ORDERS = 15;

    /** Stok/fiyat okuması tek sorguda en çok bu kadar varyant (takma adla). */
    private const READ_BATCH = 50;

    /** Peaksite `productVariantsBulkUpdate` sınırı. */
    private const PRICE_VARIANTS_PER_CALL = 100;

    private const MAX_INVENTORY_BATCH = 100;

    /** Kova boşsa satır içinde en çok bu kadar beklenir; fazlası RATE_LIMITED. */
    private const MAX_INLINE_WAIT_SECONDS = 5;

    /** İçe aktarma kendi işinde koşar; sayfa arası daha uzun beklenebilir. */
    private const IMPORT_INLINE_WAIT_SECONDS = 20;

    /** @var array{available: float, restoreRate: float, lastCost: float}|null */
    private ?array $bucket = null;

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
     *
     * `orders/paid` KURULMAZ: Peaksite ödeme değişiminde `orders/updated`'i
     * de gönderir; ikisi kurulsaydı aynı değişiklik iki kez işlenirdi.
     */
    public const WEBHOOK_TOPICS = ['app/uninstalled', 'orders/create', 'orders/updated', 'orders/cancelled', 'orders/fulfilled', 'refunds/create'];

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

    // ------------------------------------------------------ ürün içe aktarma

    /**
     * Peaksite ürünlerini sayfa sayfa okur; her VARYANT bir `RemoteProduct`.
     * Arşivlenmiş ürün alınmaz, sayılır (`archived`).
     *
     * İmleç Peaksite'ın opak `endCursor`'ıdır; tur `hasNextPage` ile durur
     * (son sayfada da imleç döner).
     */
    public function fetchProductPage(?string $cursor = null): RemoteProductPage
    {
        $data = $this->gql(
            'query ImportProducts($cursor: String) { products(first: '.self::IMPORT_PRODUCTS.', after: $cursor) { edges { node { '
                .self::PRODUCT_FIELDS.' variants(first: '.self::IMPORT_VARIANTS.') { edges { node { '.self::VARIANT_FIELDS.' } } pageInfo { hasNextPage endCursor } } } } '
                .'pageInfo { hasNextPage endCursor } } shop { currencyCode } }',
            variables: ['cursor' => $cursor],
            operation: 'ImportProducts',
            maxWaitSeconds: self::IMPORT_INLINE_WAIT_SECONDS,
        );

        $currency = is_string($data['shop']['currencyCode'] ?? null) ? $data['shop']['currencyCode'] : null;
        $products = [];
        $archived = 0;

        foreach ((array) ($data['products']['edges'] ?? []) as $edge) {
            $product = is_array($edge) && is_array($edge['node'] ?? null) ? $edge['node'] : null;

            if ($product === null) {
                continue;
            }

            $variants = $this->allVariants($product);

            if (($product['status'] ?? null) === 'archived') {
                $archived += count($variants);

                continue;
            }

            foreach ($variants as $variant) {
                $products[] = PeaksiteProductMapper::toRemoteProduct($variant, $product, $this->shopDomain(), $currency);
            }
        }

        $pageInfo = (array) ($data['products']['pageInfo'] ?? []);
        $hasMore = ($pageInfo['hasNextPage'] ?? false) === true && is_string($pageInfo['endCursor'] ?? null);

        return new RemoteProductPage(
            products: $products,
            nextCursor: $hasMore ? $pageInfo['endCursor'] : null,
            hasMore: $hasMore,
            archived: $archived,
        );
    }

    /**
     * Tur başına en çok 500 sayfa (≈ 2.000 ürün). Sınır kota değil
     * emniyettir: bozuk `hasNextPage` turu sonsuza kadar sürdürmesin. Kalan
     * ürünler ikinci turda gelir; içe aktarma var olan SKU'yu günceller.
     */
    public function maxImportPages(): int
    {
        return 500;
    }

    private const PRODUCT_FIELDS = 'id title status vendor descriptionHtml images { url }';

    private const VARIANT_FIELDS = 'id sku barcode price { amount } inventoryQuantity selectedOptions { name value } image { url }';

    /**
     * Ürünün bütün varyantları: ilk 10 sayfadaydı, kalanı ayrı sorguyla.
     *
     * @param  array<string, mixed>  $product
     * @return list<array<string, mixed>>
     */
    private function allVariants(array $product): array
    {
        $variants = self::nodes($product['variants'] ?? null);
        $pageInfo = (array) ($product['variants']['pageInfo'] ?? []);
        $pages = 0;

        while (($pageInfo['hasNextPage'] ?? false) === true && is_string($pageInfo['endCursor'] ?? null) && $pages < self::MAX_VARIANT_PAGES) {
            $data = $this->gql(
                'query MoreVariants($id: ID!, $after: String) { product(id: $id) { variants(first: '.self::MORE_VARIANTS.', after: $after) { edges { node { '
                    .self::VARIANT_FIELDS.' } } pageInfo { hasNextPage endCursor } } } }',
                variables: ['id' => (string) $product['id'], 'after' => $pageInfo['endCursor']],
                operation: 'MoreVariants',
                maxWaitSeconds: self::IMPORT_INLINE_WAIT_SECONDS,
            );

            $variants = [...$variants, ...self::nodes($data['product']['variants'] ?? null)];
            $pageInfo = (array) ($data['product']['variants']['pageInfo'] ?? []);
            $pages++;
        }

        if (($pageInfo['hasNextPage'] ?? false) === true) {
            // Sessiz kırpma yok: kaç varyant alındığı iz bırakır.
            Log::warning('peaksite.import_variants_truncated', [
                'connection' => $this->connection->id,
                'product' => $product['id'] ?? null,
                'read' => count($variants),
            ]);
        }

        return $variants;
    }

    /**
     * Bağlantı (`edges { node }`) → düğümler.
     *
     * @return list<array<string, mixed>>
     */
    private static function nodes(mixed $connection): array
    {
        $out = [];

        foreach (is_array($connection) ? (array) ($connection['edges'] ?? []) : [] as $edge) {
            if (is_array($edge) && is_array($edge['node'] ?? null)) {
                $out[] = $edge['node'];
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------- stok

    /**
     * Stok yazar — MUTLAK DEĞER (`inventorySetQuantities`), delta ASLA
     * (`inventoryAdjustQuantities` yasak: kaybolan ya da iki kez işlenen
     * istek bakiyeyi kalıcı kaydırır). Hedef varyant gid'i + bağlantının
     * konumu.
     *
     * `Idempotency-Key` Peaksite'ta ZORUNLUDUR ve HER ÇAĞRIDA YENİDİR: mutlak
     * değeri tekrar yazmak zararsızdır; içerikten türetilen sabit anahtar ise
     * aynı sayının günler sonra BİLEREK yeniden yazılmasını (satıcı Peaksite'ta
     * elle değiştirdi, mutabakat düzeltiyor) Peaksite'ın önbelleğine takıp
     * sessizce yutardı.
     */
    public function pushInventory(InventoryPushBatch $batch): AdapterResult
    {
        if ($batch->isEmpty()) {
            return AdapterResult::success(['pushed' => 0]);
        }

        $locationGid = $this->locationGid();

        if ($locationGid === null) {
            throw new RuntimeException(__('Peaksite stok konumu (location_gid) tanımsız — stok hangi konuma yazılacağı bilinmeden gönderilemez.'));
        }

        $quantities = [];
        $missing = [];

        foreach ($batch->toArray() as $item) {
            if (! self::isVariantGid($item['external_id'] ?? null)) {
                $missing[] = (string) $item['sku'];

                continue;
            }

            $quantities[] = ['variantId' => $item['external_id'], 'locationId' => $locationGid, 'quantity' => (int) $item['quantity']];
        }

        if ($quantities === []) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Peaksite stok yükündeki hiçbir kalemin varyant kimliği yok: '.implode(', ', $missing));
        }

        $this->gql(
            <<<'GQL'
            mutation InventorySet($input: InventorySetQuantitiesInput!) {
              inventorySetQuantities(input: $input) {
                userErrors { field message code }
              }
            }
            GQL,
            variables: ['input' => ['reason' => 'correction', 'quantities' => $quantities]],
            operation: 'inventorySetQuantities',
            userErrorPath: 'inventorySetQuantities',
            idempotencyKey: 'inv-'.Str::lower(Str::random(40)),
        );

        return AdapterResult::success(array_filter([
            'pushed' => count($quantities),
            'skipped_without_variant' => $missing === [] ? null : $missing,
        ], static fn (mixed $v): bool => $v !== null));
    }

    /**
     * Uzak stok — bağlantının KONUMUNDAKİ eldeki adet (`onHand`; yazdığımız
     * değer de odur). Silinmiş varyant atlanır (REMOTE_MISSING); konumda
     * kaydı olmayan varyant 0'dır.
     *
     * @param  list<Listing>  $listings
     */
    public function fetchInventory(array $listings): RemoteInventorySnapshot
    {
        $location = $this->locationGid();
        $quantities = [];

        foreach ($this->readVariants($listings, 'id inventoryLevels { location { id } onHand }', 'FetchInventory') as $gid => $node) {
            $onHand = 0;

            foreach ((array) ($node['inventoryLevels'] ?? []) as $level) {
                if (is_array($level) && ($level['location']['id'] ?? null) === $location) {
                    $onHand = (int) ($level['onHand'] ?? 0);
                }
            }

            $quantities[$gid] = $onHand;
        }

        return new RemoteInventorySnapshot($quantities, new DateTimeImmutable);
    }

    public function maxInventoryBatchSize(): int
    {
        return self::MAX_INVENTORY_BATCH;
    }

    // --------------------------------------------------------------- fiyat

    /**
     * Fiyat yazar — MUTLAK DEĞER. `productVariantsBulkUpdate` ürün başınadır
     * (tekil `productId`) ve çağrı başına en çok 100 varyant alır; yük üst
     * ürüne göre gruplanır. `compareAtPrice` GÖNDERİLMEZ: Peaksite verilmeyen
     * alana dokunmaz ve üstü çizili fiyat satıcının kampanyasıdır.
     *
     * Peaksite fiyatı sayı (Float) bekler; string yük `VALIDATION` dönerdi.
     */
    public function pushPrices(PricePushBatch $batch): AdapterResult
    {
        if ($batch->isEmpty()) {
            return AdapterResult::success(['pushed' => 0]);
        }

        $productGids = $this->productGidsFor($batch);
        $byProduct = [];
        $missing = [];

        foreach ($batch->items as $item) {
            $productGid = $productGids[(string) $item['listing_id']] ?? null;

            if ($productGid === null || ! self::isVariantGid($item['external_id'] ?? null) || ! is_numeric($item['price'] ?? null)) {
                $missing[] = (string) $item['external_id'];

                continue;
            }

            $byProduct[$productGid][] = ['id' => (string) $item['external_id'], 'price' => (float) $item['price']];
        }

        if ($byProduct === []) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Peaksite fiyat yükündeki hiçbir kalemin ürün kimliği yok: '.implode(', ', $missing));
        }

        $pushed = 0;

        foreach ($byProduct as $productGid => $variants) {
            foreach (array_chunk($variants, self::PRICE_VARIANTS_PER_CALL) as $chunk) {
                $this->gql(
                    <<<'GQL'
                    mutation UpdateVariantPrices($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
                      productVariantsBulkUpdate(productId: $productId, variants: $variants) {
                        userErrors { field message code }
                      }
                    }
                    GQL,
                    variables: ['productId' => $productGid, 'variants' => $chunk],
                    operation: 'productVariantsBulkUpdate',
                    userErrorPath: 'productVariantsBulkUpdate',
                );

                $pushed += count($chunk);
            }
        }

        return AdapterResult::success(array_filter([
            'pushed' => $pushed,
            'skipped_without_product' => $missing === [] ? null : $missing,
        ], static fn (mixed $v): bool => $v !== null));
    }

    /**
     * Uzak fiyat — STRING kalır (kuruş karşılaştırması tam sayıdır).
     * Silinmiş varyant atlanır.
     *
     * @param  list<Listing>  $listings
     */
    public function fetchPrices(array $listings): RemotePriceSnapshot
    {
        $prices = [];

        foreach ($this->readVariants($listings, 'id price { amount }', 'FetchPrices') as $gid => $node) {
            $amount = $node['price']['amount'] ?? null;

            if (is_numeric($amount)) {
                $prices[$gid] = (string) $amount;
            }
        }

        return new RemotePriceSnapshot($prices, new DateTimeImmutable);
    }

    public function maxPriceBatchSize(): int
    {
        return self::MAX_INVENTORY_BATCH;
    }

    /**
     * Varyantları TOPLU okur: Peaksite'ta `nodes(ids:)` yok; her varyant
     * takma adlı `productVariant(id:)` olarak tek sorguda (50'lik grup ≈
     * 300 puan). Anahtar listing'in `external_id`'si (varyant gid).
     *
     * @param  list<Listing>  $listings
     * @return array<string, array<string, mixed>>
     */
    private function readVariants(array $listings, string $fields, string $operation): array
    {
        $gids = array_values(array_unique(array_filter(
            array_map(static fn (Listing $l): mixed => $l->external_id, $listings),
            static fn (mixed $gid): bool => self::isVariantGid($gid),
        )));

        $out = [];

        foreach (array_chunk($gids, self::READ_BATCH) as $chunk) {
            $declarations = [];
            $selections = [];
            $variables = [];

            foreach ($chunk as $i => $gid) {
                $declarations[] = '$id'.$i.': ID!';
                $selections[] = 'v'.$i.': productVariant(id: $id'.$i.') { '.$fields.' }';
                $variables['id'.$i] = $gid;
            }

            $data = $this->gql(
                'query '.$operation.'('.implode(', ', $declarations).') { '.implode(' ', $selections).' }',
                variables: $variables,
                operation: $operation,
            );

            foreach ($chunk as $i => $gid) {
                $node = $data['v'.$i] ?? null;

                if (is_array($node) && ($node['id'] ?? null) === $gid) {
                    $out[$gid] = $node;
                }
            }
        }

        return $out;
    }

    /**
     * Yükteki listing'lerin üst ürün gid'i — TEK sorgu, SİSTEM bağlamında
     * (mutabakat taramasında kiracı bağlamı yoktur; ShopifyAdapter gerekçesi).
     *
     * @return array<string, string> listing id → product gid
     */
    private function productGidsFor(PricePushBatch $batch): array
    {
        $listingIds = array_map(static fn (array $item): string => (string) $item['listing_id'], $batch->items);

        return TenantContext::runAsSystem(function () use ($listingIds): array {
            $map = [];

            foreach (Listing::query()->whereIn('id', $listingIds)->get() as $listing) {
                if (is_string($listing->external_parent_id) && str_starts_with($listing->external_parent_id, 'gid://peaksite/Product/')) {
                    $map[(string) $listing->id] = $listing->external_parent_id;
                }
            }

            return $map;
        });
    }

    private static function isVariantGid(mixed $gid): bool
    {
        return is_string($gid) && str_starts_with($gid, 'gid://peaksite/ProductVariant/');
    }

    // ------------------------------------------------------------- sipariş

    public function parseOrderEvent(InboxMessage $message): ?NormalizedOrderEvent
    {
        return PeaksiteOrderNormalizer::normalize($message);
    }

    /**
     * ⚠️ PEAKSITE YOKLANMAZ — siparişler webhook ile gelir
     * (`supports_webhooks`); kaçanları `fetchOrdersForReconciliation` toplar.
     * Bu çağrı yoklama turunun kapısını atladığı anlamına gelir; sessizce boş
     * sayfa dönmek hatayı gizlerdi.
     */
    public function fetchOrders(CarbonInterface $since, ?string $cursor = null): OrderPage
    {
        throw new RuntimeException('Peaksite siparişleri webhook ile gelir ve YOKLANMAZ; boş sayfa dönmek hatayı gizlerdi.');
    }

    /** @param  array<string, mixed>  $order */
    public function pollingEventIdFor(array $order): ?string
    {
        throw new RuntimeException('Peaksite siparişleri webhook ile gelir; olay kimliği X-Peaksite-Event-Id başlığından okunur.');
    }

    /** Vitrin siparişinde ayrı bir onay adımı yoktur. */
    public function acknowledgeOrder(Order $order): AdapterResult
    {
        return AdapterResult::success(['acknowledged' => true]);
    }

    /**
     * Sipariş mutabakatı — kaybolan webhook'un siparişini kurtarır.
     *
     * Sonuç WEBHOOK `resource` BİÇİMİNDEDİR (snake_case, sayısal kimlikler):
     * aynı normalizer işler, eşleme ikinci kez yazılmaz. İptal edilmiş
     * sipariş iki olay üretir (yaratma + iptal). Müşteri bilgisi okunmaz.
     */
    public function fetchOrdersForReconciliation(CarbonInterface $since, ?string $cursor = null): RecoveredOrderPage
    {
        $data = $this->gql(
            <<<'GQL'
            query ReconcileOrders($first: Int!, $after: String, $query: String) {
              orders(first: $first, after: $after, query: $query) {
                edges { node {
                  id name status financialStatus fulfillmentStatus currencyCode sourceName paymentGateway
                  subtotalPrice { amount } totalShipping { amount } totalTax { amount } totalPrice { amount }
                  cancelledAt createdAt updatedAt
                  lineItems { id title variantTitle sku quantity price { amount } totalPrice { amount } variantId }
                  fulfillments { id status shipmentStatus trackingCompany trackingNumber createdAt }
                  refunds { id note createdAt totalRefunded { amount } shippingRefunded { amount } refundLineItems { lineItemId quantity restocked subtotal { amount } } }
                } }
                pageInfo { hasNextPage endCursor }
              }
            }
            GQL,
            variables: [
                'first' => self::RECONCILE_ORDERS,
                'after' => $cursor,
                // Peaksite karşılaştırması dize olarak yapar; saat dilimi farkına
                // karşı 3 saat geriden başlanır (fazlası tekilleştirmeye takılır).
                'query' => 'updated_at_min:'.$since->copy()->utc()->subHours(3)->format('Y-m-d\TH:i:s'),
            ],
            operation: 'ReconcileOrders',
        );

        $events = [];
        $nodes = self::nodes($data['orders'] ?? null);
        $known = $this->recordedRefundIds($nodes);

        foreach ($nodes as $node) {
            $order = self::resourceFromGraphql($node);

            if ($order === null || ! PeaksiteOrderNormalizer::isOwnOrder($order)) {
                continue;
            }

            $id = (string) $order['legacy_resource_id'];
            $events[] = new RecoveredOrderEvent('orders/create', "reconcile:{$id}:create", $id, $order);

            if ($order['cancelled_at'] !== null) {
                $events[] = new RecoveredOrderEvent('orders/cancelled', "reconcile:{$id}:cancelled", $id, $order);
            }

            // Kaçan iade: bizde kaydı olmayan her iade, webhook gövdesi
            // biçiminde. Kayıtlı olan atlanır — referansı `refund:{id}`'ye
            // geçmeden işlenmiş iade yeniden uygulanıp stok İKİ KEZ artmasın.
            foreach (self::refundsFromGraphql($node, $order) as $refund) {
                if (! isset($known[(string) $refund['legacy_resource_id']])) {
                    $events[] = new RecoveredOrderEvent('refunds/create', "reconcile:refund:{$refund['legacy_resource_id']}", $id, $refund);
                }
            }
        }

        $pageInfo = (array) ($data['orders']['pageInfo'] ?? []);
        $hasMore = ($pageInfo['hasNextPage'] ?? false) === true && is_string($pageInfo['endCursor'] ?? null);

        return new RecoveredOrderPage(events: $events, nextCursor: $hasMore ? $pageInfo['endCursor'] : null, hasMore: $hasMore);
    }

    /**
     * Sayfadaki iadelerden 34Pazar'da kaydı olanlar (`order_refunds`).
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return array<string, true>
     */
    private function recordedRefundIds(array $nodes): array
    {
        $ids = [];

        foreach ($nodes as $node) {
            foreach ((array) ($node['refunds'] ?? []) as $refund) {
                $id = is_array($refund) ? PeaksiteOrderNormalizer::numericTail($refund['id'] ?? null) : null;

                if ($id !== null) {
                    $ids[] = $id;
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        return array_fill_keys(TenantContext::runAsSystem(fn (): array => OrderRefund::query()
            ->where('channel_connection_id', $this->connection->id)
            ->whereIn('external_refund_id', $ids)
            ->pluck('external_refund_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all()), true);
    }

    /**
     * GraphQL siparişinin iadeleri → `refunds/create` webhook `resource` biçimi.
     *
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $order  `resourceFromGraphql` çıktısı
     * @return list<array<string, mixed>>
     */
    public static function refundsFromGraphql(array $node, array $order): array
    {
        $amount = static fn (mixed $money): ?string => is_array($money) && is_numeric($money['amount'] ?? null) ? (string) $money['amount'] : null;
        $refunds = [];

        foreach ((array) ($node['refunds'] ?? []) as $refund) {
            $id = is_array($refund) ? PeaksiteOrderNormalizer::numericTail($refund['id'] ?? null) : null;

            if ($id === null) {
                continue;
            }

            $refunds[] = [
                'id' => $refund['id'],
                'legacy_resource_id' => (int) $id,
                'order_id' => $order['legacy_resource_id'],
                'order_source_name' => $order['source_name'],
                'order_created_at' => $order['created_at'],
                'amount' => $amount($refund['totalRefunded'] ?? null),
                'shipping_amount' => $amount($refund['shippingRefunded'] ?? null),
                'note' => $refund['note'] ?? null,
                'created_at' => $refund['createdAt'] ?? null,
                'line_items' => array_map(static fn (array $item): array => [
                    'order_item_id' => PeaksiteOrderNormalizer::numericTail($item['lineItemId'] ?? null),
                    'quantity' => (int) ($item['quantity'] ?? 0),
                    'subtotal' => $amount($item['subtotal'] ?? null),
                    'restock' => ($item['restocked'] ?? false) === true,
                ], array_values(array_filter((array) ($refund['refundLineItems'] ?? []), 'is_array'))),
            ];
        }

        return $refunds;
    }

    /**
     * GraphQL sipariş düğümü → webhook `resource` biçimi.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>|null
     */
    public static function resourceFromGraphql(array $node): ?array
    {
        $id = PeaksiteOrderNormalizer::numericTail($node['id'] ?? null);

        if ($id === null) {
            return null;
        }

        $amount = static fn (mixed $money): ?string => is_array($money) && is_numeric($money['amount'] ?? null) ? (string) $money['amount'] : null;

        return [
            'id' => $node['id'],
            'legacy_resource_id' => (int) $id,
            'order_number' => ltrim((string) ($node['name'] ?? ''), '#') ?: null,
            'status' => $node['status'] ?? null,
            'financial_status' => $node['financialStatus'] ?? null,
            'fulfillment_status' => $node['fulfillmentStatus'] ?? null,
            'gateway' => $node['paymentGateway'] ?? null,
            'source_name' => $node['sourceName'] ?? null,
            'currency' => $node['currencyCode'] ?? null,
            'subtotal_price' => $amount($node['subtotalPrice'] ?? null),
            'total_shipping' => $amount($node['totalShipping'] ?? null),
            'total_tax' => $amount($node['totalTax'] ?? null),
            'total_price' => $amount($node['totalPrice'] ?? null),
            'created_at' => $node['createdAt'] ?? null,
            'updated_at' => $node['updatedAt'] ?? null,
            'cancelled_at' => $node['cancelledAt'] ?? null,
            'line_items' => array_map(static fn (array $item): array => [
                'id' => PeaksiteOrderNormalizer::numericTail($item['id'] ?? null),
                'variant_id' => PeaksiteOrderNormalizer::numericTail($item['variantId'] ?? null),
                'title' => $item['title'] ?? null,
                'variant_title' => $item['variantTitle'] ?? null,
                'sku' => $item['sku'] ?? null,
                'quantity' => (int) ($item['quantity'] ?? 0),
                'price' => $amount($item['price'] ?? null) ?? '0',
                'total_price' => $amount($item['totalPrice'] ?? null),
            ], array_values(array_filter((array) ($node['lineItems'] ?? []), 'is_array'))),
            'fulfillments' => array_map(static fn (array $f): array => [
                'id' => PeaksiteOrderNormalizer::numericTail($f['id'] ?? null),
                'status' => $f['status'] ?? null,
                'shipment_status' => $f['shipmentStatus'] ?? null,
                'tracking_company' => $f['trackingCompany'] ?? null,
                'tracking_number' => $f['trackingNumber'] ?? null,
                'created_at' => $f['createdAt'] ?? null,
            ], array_values(array_filter((array) ($node['fulfillments'] ?? []), 'is_array'))),
        ];
    }

    // ---------------------------------------------------------------- kargo

    /**
     * Kargoyu Peaksite siparişine yazar (`fulfillmentCreate`, kalan bütün
     * kalemler, bağlantının konumundan). Müşteri Peaksite'ın kargo mailini
     * takip numarasıyla alır.
     *
     * Önce sipariş okunur: zaten kargolandıysa istek atılmaz (başarı,
     * `already_fulfilled`); iptal edilmiş ya da Peaksite'ta bekletilen
     * sipariş kargolanamaz ve sebebiyle döner.
     *
     * `Idempotency-Key` paketin KENDİ kimliğidir: yeniden deneme ikinci
     * paket açmaz.
     */
    public function pushFulfillment(Fulfillment $fulfillment): AdapterResult
    {
        $externalOrderId = $fulfillment->order?->external_id;

        if (! is_string($externalOrderId) || $externalOrderId === '') {
            return AdapterResult::failure(ErrorClass::VALIDATION, __('Kargo bildirimi için siparişin Peaksite kimliği yok.'));
        }

        $orderGid = str_starts_with($externalOrderId, 'gid://') ? $externalOrderId : 'gid://peaksite/Order/'.$externalOrderId;

        $state = $this->gql(
            'query OrderState($id: ID!) { order(id: $id) { id fulfillmentStatus holdReason cancelledAt } }',
            variables: ['id' => $orderGid],
            operation: 'OrderState',
        )['order'] ?? null;

        if (! is_array($state)) {
            return AdapterResult::failure(ErrorClass::NOT_FOUND, __('Sipariş Peaksite\'ta bulunamadı.'));
        }

        if (($state['cancelledAt'] ?? null) !== null) {
            return AdapterResult::failure(ErrorClass::VALIDATION, __('Sipariş Peaksite\'ta iptal edilmiş; kargolanamaz.'));
        }

        if (($state['fulfillmentStatus'] ?? null) === 'fulfilled') {
            return AdapterResult::success(['already_fulfilled' => true]);
        }

        if (is_string($state['holdReason'] ?? null) && $state['holdReason'] !== '') {
            return AdapterResult::failure(ErrorClass::VALIDATION, __('Sipariş Peaksite\'ta beklemede (:reason); beklemeyi kaldırıp tekrar dene.', ['reason' => $state['holdReason']]));
        }

        $tracking = array_filter([
            'company' => $fulfillment->carrier,
            'number' => $fulfillment->tracking_number,
        ], static fn (mixed $v): bool => is_string($v) && trim($v) !== '');

        $data = $this->gql(
            <<<'GQL'
            mutation FulfillmentCreate($input: FulfillmentCreateInput!) {
              fulfillmentCreate(input: $input) {
                fulfillment { id status }
                userErrors { field message code }
              }
            }
            GQL,
            variables: ['input' => array_filter([
                'orderId' => $orderGid,
                'locationId' => $this->locationGid(),
                'trackingInfo' => $tracking === [] ? null : $tracking,
                // Takip numarası varsa müşteri Peaksite'ın kargo mailini alır.
                'notifyCustomer' => $tracking !== [] && isset($tracking['number']),
            ], static fn (mixed $v): bool => $v !== null)],
            operation: 'fulfillmentCreate',
            userErrorPath: 'fulfillmentCreate',
            idempotencyKey: 'ful-'.$fulfillment->getKey(),
        );

        $created = $data['fulfillmentCreate']['fulfillment'] ?? null;

        return AdapterResult::success(array_filter([
            // Webhook yankısı paketi SAYISAL kimlikle taşır; aynı biçim yazılır.
            'external_id' => is_array($created) ? PeaksiteOrderNormalizer::numericTail($created['id'] ?? null) : null,
            'status' => is_array($created) && is_string($created['status'] ?? null) ? $created['status'] : null,
        ], static fn (mixed $v): bool => $v !== null));
    }

    /** Peaksite'ta kargo firması serbest metindir; uydurma liste dönülmez. */
    public function fetchCarriers(): array
    {
        return [];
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
        int $maxWaitSeconds = self::MAX_INLINE_WAIT_SECONDS,
    ): array {
        $headers = $this->defaultHeaders();

        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = self::idempotencyKey($idempotencyKey);
        }

        $this->waitForBucket($operation, $maxWaitSeconds);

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

        $this->rememberBucket($response);

        return $this->assertNoGraphqlErrors($response, $operation, $userErrorPath);
    }

    /**
     * KOVA ÖNCEDEN GÖZETİLİR. Sınır istek sayısı değil sorgu maliyetidir ve
     * kova durumu her yanıtta gelir (`extensions.cost.throttleStatus`). Son
     * çağrının maliyeti kalan puanı aşıyorsa yenilenene kadar beklenir;
     * bekleme uzunsa istek HİÇ ATILMAZ, THROTTLED fırlatılır (RATE_LIMITED,
     * iş hesaplanan süre sonra yeniden dener) — kovayı boşaltıp 429 almaktan
     * iyidir.
     */
    private function waitForBucket(string $operation, int $maxWaitSeconds): void
    {
        if ($this->bucket === null || $this->bucket['available'] >= $this->bucket['lastCost']) {
            return;
        }

        $seconds = (int) ceil(($this->bucket['lastCost'] - $this->bucket['available']) / max($this->bucket['restoreRate'], 1.0));

        if ($seconds > $maxWaitSeconds) {
            throw new PeaksiteGraphqlException(
                $operation,
                [['message' => 'Maliyet kovası boş — istek atılmadı.', 'extensions' => ['code' => PeaksiteGraphqlException::THROTTLED]]],
                retryAfter: $seconds,
            );
        }

        Sleep::for($seconds)->seconds();
        $this->bucket = null;
    }

    private function rememberBucket(Response $response): void
    {
        $cost = $response->json('extensions.cost');

        if (! is_array($cost)) {
            return;
        }

        $available = $cost['throttleStatus']['currentlyAvailable'] ?? null;
        $restore = $cost['throttleStatus']['restoreRate'] ?? null;
        $spent = $cost['actualQueryCost'] ?? $cost['requestedQueryCost'] ?? null;

        if (! is_numeric($available) || ! is_numeric($restore) || ! is_numeric($spent)) {
            return;
        }

        $this->bucket = ['available' => (float) $available, 'restoreRate' => (float) $restore, 'lastCost' => (float) $spent];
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
