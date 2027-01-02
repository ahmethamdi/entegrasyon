<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Shopier;

use App\Domain\Catalog\Models\Variant;
use App\Domain\Catalog\Support\ChannelImages;
use App\Domain\Channels\Contracts\AdapterResult;
use App\Domain\Channels\Contracts\ChannelAdapter;
use App\Domain\Channels\Contracts\DeclaresChannelCurrency;
use App\Domain\Channels\Contracts\DeclaresConnectionSettings;
use App\Domain\Channels\Contracts\DeclaresImageLimit;
use App\Domain\Channels\Contracts\DeclaresRequestQuota;
use App\Domain\Channels\Contracts\GuardsAmbiguousCreate;
use App\Domain\Channels\Contracts\HealthResult;
use App\Domain\Channels\Contracts\MapsOrderState;
use App\Domain\Channels\Contracts\RateLimitProfile;
use App\Domain\Channels\Contracts\SupportsCatalog;
use App\Domain\Channels\Contracts\SupportsCatalogImport;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Contracts\SupportsInventory;
use App\Domain\Channels\Contracts\SupportsOrders;
use App\Domain\Channels\Contracts\SupportsPricing;
use App\Domain\Channels\Exceptions\ListingNotPublishable;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\ConnectionSettingField;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Channels\Support\MapsOrderStateFromTable;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Enums\OrderState;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Enums\PublishReason;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\ListingPayload;
use App\Domain\Sync\Support\ListingPayloadBuilder;
use App\Domain\Sync\Support\ListingProjection;
use App\Domain\Sync\Support\NormalizedOrderEvent;
use App\Domain\Sync\Support\OrderPage;
use App\Domain\Sync\Support\PricePushBatch;
use App\Domain\Sync\Support\RemoteInventorySnapshot;
use App\Domain\Sync\Support\RemoteListing;
use App\Domain\Sync\Support\RemotePriceSnapshot;
use App\Domain\Sync\Support\RemoteProduct;
use App\Domain\Sync\Support\RemoteProductPage;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Shopier kanal adapter'ı — REST API v1 (JSON).
 *
 * Belge, kaynak adresleri ve doğrulanmayanlar: `docs/SHOPIER-API-NOTLARI.md`.
 *
 * ─────────────────────────────────────────────────────────────────────
 * ⚠️ SHOPIER'DE SKU YOKTUR
 * ─────────────────────────────────────────────────────────────────────
 * Ne üründe, ne varyantta, ne sipariş satırında stok kodu var. Eşleşmenin tek
 * anahtarı bizim kurduğumuz kimliktir: varyantsız üründe `{ürün}`, varyantta
 * `{ürün}-{seçim}-{seçim}` (seçim kimlikleri SIRALI). Sipariş satırı da aynı
 * biçimi üretir ve `listings.external_id` ile eşleşir.
 *
 * Seçim kimlikleri MAĞAZA GENELİDİR ("Kırmızı" bütün ürünlerde aynı kimlik).
 * SKU bu yüzden tam kimlikten üretilir; çekirdeğin `autoSku()`'su yalnız son
 * sayıyı alır ve iki ayrı ürünün kırmızısını TEK ürün sanırdı.
 *
 * ─────────────────────────────────────────────────────────────────────
 * ⚠️ PUT'UN KISMİ OLDUĞU BELGESİZ (DOĞRULANMADI)
 * ─────────────────────────────────────────────────────────────────────
 * Şemada zorunlu alan yok; gönderilmeyen alanın korunduğu yazmıyor. Üst düzey
 * alanlardan yalnız değişeni gönderilir, ama iç içe yapılar (`priceData`,
 * `variants`) OKUNUP TAM gönderilir: eksik varyant silinmiş, eksik
 * `discountedPrice` kampanyayı kaldırmış olabilir. Yanıt denetlenir; ad,
 * varyant ya da fiyat kaybolmuşsa iş KALICI hatayla durur.
 */
final class ShopierAdapter implements ChannelAdapter, DeclaresChannelCurrency, DeclaresConnectionSettings, DeclaresImageLimit, GuardsAmbiguousCreate, MapsOrderState, SupportsCatalog, SupportsCatalogImport, SupportsFulfillment, SupportsInventory, SupportsOrders, SupportsPricing
{
    use DeclaresRequestQuota;
    use MapsOrderStateFromTable;

    /**
     * Ham durum → kanonik durum (ADR-001). Shopier'de yalnız iki sipariş
     * durumu var; `cancelled` bizim türettiğimizdir (`recordsFor`).
     *
     * @var array<string, string>
     */
    private const ORDER_STATE_MAP = [
        'unfulfilled' => 'awaiting_shipment',
        'fulfilled' => 'shipped',
        'cancelled' => 'cancelled',
    ];

    /** Mağaza adı (shopier.com/{ad}) — hesap kimliği. SIR DEĞİL. */
    public const SHOP_KEY = 'shopier_shop';

    public const CURRENCY_KEY = 'shopier_currency';

    public const DEFAULT_CURRENCY = 'TRY';

    /** Yeni ürünlerde kargo bedelini kim öder (`shippingPayer`). */
    public const SETTING_SHIPPING_PAYER = 'shopier_shipping_payer';

    /** `ChannelHttpClient` bu adı `Bearer` olarak gönderir. */
    public const TOKEN_SECRET = 'access_token';

    /** Abonelik oluştururken Shopier'in verdiği imza anahtarı. */
    public const WEBHOOK_TOKEN_SECRET = 'webhook_token';

    private const BASE_URL = 'https://api.shopier.com/v1/';

    /** Belgedeki üst sınır. */
    private const PAGE_SIZE = 50;

    private const MAX_IMAGES = 5;

    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'bmp'];

    /** Bu kadar ürüne kadar tek tek okunur; fazlasında liste taranır. */
    private const SINGLE_READ_LIMIT = 40;

    private const DATE_FORMAT = 'Y-m-d\TH:i:sO';

    private const CHANNEL_TIMEZONE = 'Europe/Istanbul';

    /** Bizde açık duran siparişin kargosu en çok bu kadar geriye sorulur. */
    private const OPEN_ORDER_DAYS = 60;

    private const OPEN_ORDER_READS = 50;

    /** `shippingCompany` değerleri (belgedeki sabit liste). */
    private const CARRIERS = [
        'yurtici' => 'Yurtiçi Kargo',
        'mng' => 'MNG Kargo',
        'ptt' => 'PTT Kargo',
        'aras' => 'Aras Kargo',
        'surat' => 'Sürat Kargo',
        'ups' => 'UPS',
        'fedex' => 'FedEx',
        'dhl' => 'DHL',
        'tnt' => 'TNT',
        'pts' => 'PTS',
        'aramex' => 'Aramex',
        'interGlobal' => 'Inter Global',
        'hepsijet' => 'HepsiJet',
        'other' => 'Diğer',
    ];

    public function __construct(
        private readonly ChannelConnection $connection,
        private readonly ChannelHttpClient $client,
    ) {}

    public function connection(): ChannelConnection
    {
        return $this->connection;
    }

    public function channelCurrency(): ?string
    {
        return strtoupper($this->setting(self::CURRENCY_KEY) ?? self::DEFAULT_CURRENCY);
    }

    // ---------------------------------------------------------------- sağlık

    /**
     * Anahtarın girilen mağazaya ait olduğu doğrulanır: mağaza adı hesap
     * çıpasıdır ve başka mağazanın anahtarı yanlış mağazaya yazardı.
     *
     * `/shop/owner` KULLANILMAZ: IBAN ve kişisel veri döndürür.
     */
    public function healthCheck(): HealthResult
    {
        $startedAt = hrtime(true);

        foreach (['shop/settings' => 'mağaza', 'products' => 'ürün', 'orders' => 'sipariş', 'refunds' => 'iade'] as $resource => $label) {
            try {
                $response = $this->send('GET', $resource, query: $resource === 'shop/settings' ? [] : ['limit' => 1]);
            } catch (RequestException $e) {
                return HealthResult::unhealthy($e->response->status() === 403
                    ? "Shopier anahtarının {$label} bilgilerini okuma izni yok."
                    : $e->getMessage());
            } catch (Throwable $e) {
                return HealthResult::unhealthy($e->getMessage());
            }

            if ($resource !== 'shop/settings') {
                continue;
            }

            $name = trim((string) $response->json('name'));

            if ($name === '' || Str::lower($name) !== Str::lower((string) $this->setting(self::SHOP_KEY))) {
                return HealthResult::unhealthy($name === ''
                    ? 'Shopier mağaza adı okunamadı.'
                    : "Bu anahtar \"{$name}\" mağazasına ait. Mağaza adını ya da anahtarı düzelt.");
            }
        }

        return HealthResult::healthy((int) round((hrtime(true) - $startedAt) / 1_000_000));
    }

    /** Belgedeki sınır: kullanıcı başına dakikada 200 istek. Bir iş iki istek yapar. */
    public function rateLimitProfile(): RateLimitProfile
    {
        $profile = $this->connection->channelType?->rate_limit_profile;

        return is_array($profile) && $profile !== []
            ? RateLimitProfile::fromArray($profile)
            : new RateLimitProfile(requestsPerSecond: 1, burstCapacity: 5);
    }

    /** 403 eksik izindir, geçersiz anahtar değil: devre kesiciyi açmaz. */
    public function classifyError(Throwable $e): ErrorClass
    {
        if (! $e instanceof RequestException) {
            return ErrorClass::NETWORK;
        }

        $status = $e->response->status();

        return match (true) {
            $status === 401 => ErrorClass::AUTHENTICATION,
            $status === 429 => ErrorClass::RATE_LIMITED,
            $status === 404 => ErrorClass::NOT_FOUND,
            $status >= 400 && $status < 500 => ErrorClass::VALIDATION,
            default => ErrorClass::SERVER_ERROR,
        };
    }

    /**
     * `Shopier-Signature` = HEX hmac_sha256(ham gövde, abonelik token'ı).
     *
     * Webhook AKIŞI kullanılmıyor (notlar §6): her aboneliğin token'ını
     * Shopier üretir ve yalnız bir kez gösterir. Token yoksa REDDEDİLİR.
     *
     * @param  array<string, mixed>  $headers
     */
    public function verifyWebhookSignature(string $raw, array $headers): bool
    {
        $received = self::header($headers, 'Shopier-Signature');
        $token = $this->secrets()[self::WEBHOOK_TOKEN_SECRET] ?? null;

        return $received !== null && is_string($token) && $token !== ''
            && hash_equals(hash_hmac('sha256', $raw, $token), $received);
    }

    /** Tekrar gönderimlerde aynı kalır (belge). */
    public function extractEventId(array $headers): ?string
    {
        return self::header($headers, 'Shopier-Webhook-Id');
    }

    public function extractEventType(array $headers): string
    {
        return self::header($headers, 'Shopier-Event') ?? 'unknown';
    }

    /** @param array<string, mixed> $headers */
    private static function header(array $headers, string $wanted): ?string
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, $wanted) === 0) {
                $value = is_array($value) ? ($value[0] ?? null) : $value;

                return is_string($value) && $value !== '' ? $value : null;
            }
        }

        return null;
    }

    // ------------------------------------------------------------- ayarlar

    public function missingConnectionSettings(): array
    {
        return [];
    }

    public function connectionSettingFields(): array
    {
        return [
            new ConnectionSettingField(
                key: self::SETTING_SHIPPING_PAYER,
                label: __('Yeni ürünlerde kargo bedeli'),
                options: [
                    ['value' => 'buyerPays', 'label' => __('Alıcı öder'), 'usable' => true],
                    ['value' => 'sellerPays', 'label' => __('Satıcı öder'), 'usable' => true],
                ],
                value: $this->setting(self::SETTING_SHIPPING_PAYER),
                required: false,
                hint: __('34Pazar\'dan Shopier\'e açılan ürünlerde kargoyu kimin ödeyeceği. Ürün açmayacaksan boş bırak.'),
            ),
        ];
    }

    // ------------------------------------------------------------ içe aktarma

    /** En eski ürün önce: tur sürerken açılan ürün sayfaları kaydırmaz. */
    public function fetchProductPage(?string $cursor = null): RemoteProductPage
    {
        $page = max(1, (int) $cursor);
        [$rows, $hasMore] = $this->page('products', $page, ['sort' => 'dateAsc']);

        $products = [];

        foreach ($rows as $row) {
            $products = [...$products, ...$this->toRemoteProducts($row)];
        }

        return new RemoteProductPage(
            products: $products,
            nextCursor: $hasMore ? (string) ($page + 1) : null,
            hasMore: $hasMore,
        );
    }

    public function maxImportPages(): int
    {
        return 500;
    }

    /**
     * Varyantlı ürün varyant başına bir kayıt; varyantsız ürün tek kayıt.
     *
     * Fiyat LİSTE fiyatıdır (`price`). `discountedPrice` kampanyadır;
     * kanonik fiyata yazılsaydı kampanya bitince bütün kanallara yayılırdı.
     *
     * @param  array<string, mixed>  $row
     * @return list<RemoteProduct>
     */
    private function toRemoteProducts(array $row): array
    {
        $id = self::id($row['id'] ?? null);

        if ($id === null) {
            return [];
        }

        $images = self::mediaUrls($row['media'] ?? []);
        $variants = self::variants($row);
        $description = trim((string) ($row['description'] ?? ''));
        $url = trim((string) ($row['url'] ?? ''));
        $products = [];

        foreach ($variants === [] ? ['' => null] : $variants as $key => $variant) {
            $externalId = $variant === null ? $id : "{$id}-{$key}";

            $products[] = new RemoteProduct(
                externalId: $externalId,
                // Shopier'de SKU yok; tam kimlikten üretilir (sınıf notu).
                sku: 'SHOPIER-'.$externalId,
                title: trim((string) ($row['title'] ?? '')),
                price: self::listPrice($row, $variant),
                quantity: (int) (($variant ?? $row)['stockQuantity'] ?? 0),
                description: $description !== '' ? $description : null,
                status: 'active',
                images: $variant === null ? $images : array_values(array_unique([...self::mediaUrls($variant['media'] ?? []), ...$images])),
                raw: array_intersect_key($row, array_flip(['id', 'type', 'priceData', 'stockQuantity', 'customListing'])),
                listingIdentity: array_filter([
                    'external_id' => $externalId,
                    'external_parent_id' => $variant === null ? null : $id,
                    'external_url' => str_starts_with($url, 'https://') ? $url : null,
                ], static fn (?string $v): bool => $v !== null),
                currency: self::currencyOf($row, $variant) ?? $this->channelCurrency(),
                options: $variant === null ? [] : self::optionsOf($variant),
            );
        }

        return $products;
    }

    // ---------------------------------------------------------------- stok

    /** MUTLAK stok. Önce okunur: varyantta bütün dizi geri yazılmak zorunda. */
    public function pushInventory(InventoryPushBatch $batch): AdapterResult
    {
        $pushed = 0;

        foreach ($batch->toArray() as $item) {
            $quantity = (int) $item['quantity'];

            $failure = $this->modify(
                (string) $item['external_id'],
                static fn (array $product, ?string $key): array|AdapterResult => match (true) {
                    (int) ($key === null ? ($product['stockQuantity'] ?? -1) : (self::variants($product)[$key]['stockQuantity'] ?? -1)) === $quantity => [],
                    $key === null => ['stockQuantity' => $quantity],
                    default => ['variants' => self::variantRows($product, $key, ['stockQuantity' => $quantity])],
                },
            );

            if ($failure !== null) {
                return $failure;
            }

            $pushed++;
        }

        return AdapterResult::success(['pushed' => $pushed]);
    }

    /** Toplu uç YOK — iş başına tek ürün. */
    public function maxInventoryBatchSize(): int
    {
        return 1;
    }

    /** @param list<Listing> $listings */
    public function fetchInventory(array $listings): RemoteInventorySnapshot
    {
        $quantities = [];

        foreach ($this->remoteItems($listings) as $externalId => [$product, $variant]) {
            $quantities[$externalId] = (int) (($variant ?? $product)['stockQuantity'] ?? 0);
        }

        return new RemoteInventorySnapshot($quantities, new DateTimeImmutable);
    }

    // --------------------------------------------------------------- fiyat

    /**
     * MUTLAK liste fiyatı.
     *
     * ⚠️ KAMPANYAYA DOKUNULMAZ: `discount` / `discountedPrice` okunduğu gibi
     * geri yazılır. Yeni liste fiyatı kampanya fiyatının altına iniyorsa
     * YAZILMAZ — müşteri "indirimli" fiyatı daha pahalı görürdü.
     *
     * 34Pazar'ın üstü çizili fiyatı gönderilmez: onu karşılayan alan
     * kampanyanın kendisidir ve satıcınınkini ezerdi.
     */
    public function pushPrices(PricePushBatch $batch): AdapterResult
    {
        $pushed = 0;

        foreach ($batch->items as $item) {
            $price = self::money($item['price']);
            $expected = (string) $this->channelCurrency();

            $failure = $this->modify(
                (string) $item['external_id'],
                static function (array $product, ?string $key) use ($price, $expected): array|AdapterResult {
                    $variant = $key === null ? null : self::variants($product)[$key];
                    $currency = self::currencyOf($product, $variant);

                    if ($currency !== $expected) {
                        return AdapterResult::failure(ErrorClass::VALIDATION, $currency === null
                            ? 'Shopier\'deki ürünün para birimi okunamadı; fiyat yazılmadı.'
                            : "Shopier'deki ürün {$currency} fiyatlı; 34Pazar fiyatı {$expected}. Kanal fiyatı gir ya da para birimini eşitle.");
                    }

                    $priceData = (array) ($product['priceData'] ?? []);
                    $campaign = self::campaignPrice($product);

                    if ($campaign !== null && (float) $price <= (float) $campaign) {
                        return AdapterResult::failure(ErrorClass::VALIDATION, "Üründe Shopier kampanyası var ({$campaign}) ve yeni fiyat ({$price}) bunun altında. Kampanyayı Shopier'de bitir ya da fiyatı yükselt.");
                    }

                    if (self::listPrice($product, $variant) === $price) {
                        return [];
                    }

                    return $key === null
                        ? ['priceData' => [...self::writablePriceData($priceData), 'price' => $price]]
                        : ['variants' => self::variantRows($product, $key, ['priceData' => ['currency' => $expected, 'price' => $price]])];
                },
                priceMayChange: true,
            );

            if ($failure !== null) {
                return $failure;
            }

            $pushed++;
        }

        return AdapterResult::success(['pushed' => $pushed]);
    }

    public function maxPriceBatchSize(): int
    {
        return 1;
    }

    /** Liste fiyatı; kampanya düşülmez (gönderdiğimiz alan budur). @param list<Listing> $listings */
    public function fetchPrices(array $listings): RemotePriceSnapshot
    {
        $prices = [];

        foreach ($this->remoteItems($listings) as $externalId => [$product, $variant]) {
            $price = self::listPrice($product, $variant);

            if ($price !== null) {
                $prices[$externalId] = $price;
            }
        }

        return new RemotePriceSnapshot($prices, new DateTimeImmutable);
    }

    /**
     * Oku → değiştir → yaz → yanıtı denetle.
     *
     * Kilit ÜRÜN başınadır: stok ve fiyat işleri ayrı kuyrukta koşar ve ikisi
     * de varyant dizisinin tamamını yazar; aynı anda koşsalardı biri ötekinin
     * yazdığını eski değerle ezerdi.
     *
     * @param  Closure(array<string, mixed>, ?string): (array<string, mixed>|AdapterResult)  $change  boş dizi = zaten doğru
     */
    private function modify(string $externalId, Closure $change, bool $priceMayChange = false): ?AdapterResult
    {
        $identity = self::identity($externalId);

        if ($identity === null) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Shopier ürün kimliği geçersiz; ürünleri yeniden içe aktar.');
        }

        [$id, $key] = $identity;

        return Cache::lock("shopier:product:{$this->connection->id}:{$id}", 90)->block(30, function () use ($id, $key, $change, $priceMayChange): ?AdapterResult {
            $before = $this->product($id);

            if ($before === null) {
                return AdapterResult::failure(ErrorClass::NOT_FOUND, 'Ürün Shopier\'de bulunamadı.');
            }

            $variants = self::variants($before);

            if ($key !== null && ! isset($variants[$key])) {
                return AdapterResult::failure(ErrorClass::NOT_FOUND, 'Varyant Shopier\'de bulunamadı.');
            }

            // Ürüne Shopier'de sonradan varyant eklenmiş: toplam stoğu ya da
            // fiyatı yazmak hangi varyanta gideceği belirsiz bir istektir.
            if ($key === null && $variants !== []) {
                return AdapterResult::failure(ErrorClass::VALIDATION, 'Ürüne Shopier\'de varyant eklenmiş. Ürünleri Shopier\'den yeniden içe aktar.');
            }

            $body = $change($before, $key);

            if ($body instanceof AdapterResult) {
                return $body;
            }

            return $body === [] ? null : $this->put($before, $body, $priceMayChange);
        });
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $body
     */
    private function put(array $before, array $body, bool $priceMayChange = false): ?AdapterResult
    {
        $id = (string) self::id($before['id'] ?? null);
        $after = $this->send('PUT', "products/{$id}", $body)->json();

        if (! is_array($after) || self::id($after['id'] ?? null) !== $id) {
            throw new RuntimeException('Shopier güncellenen ürünü döndürmedi.');
        }

        $lost = trim((string) ($before['title'] ?? '')) !== '' && trim((string) ($after['title'] ?? '')) === ''
            || array_diff_key(self::variants($before), self::variants($after)) !== []
            || self::campaignPrice($before) !== self::campaignPrice($after)
            || (! $priceMayChange && self::listPrice($before, null) !== self::listPrice($after, null));

        return $lost
            ? AdapterResult::failure(ErrorClass::VALIDATION, 'Shopier güncelleme sonrası ürünün adını, varyantlarını ya da fiyatını farklı döndürdü. Ürünü Shopier panelinde kontrol et; gönderim durduruldu.')
            : null;
    }

    /**
     * Varyant dizisinin TAMAMI; yalnız hedef varyant değişir.
     *
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>  $changes
     * @return list<array<string, mixed>>
     */
    private static function variantRows(array $product, string $target, array $changes): array
    {
        $rows = [];

        foreach (self::variants($product) as $key => $variant) {
            $price = $variant['priceData'] ?? null;
            $media = array_map(static fn (string $url): array => ['type' => 'image', 'url' => $url], self::mediaUrls($variant['media'] ?? []));

            $rows[] = array_filter([
                'selectionId' => self::strings($variant['selectionId'] ?? null),
                'stockQuantity' => (int) ($variant['stockQuantity'] ?? 0),
                'priceData' => is_array($price) && is_numeric($price['price'] ?? null)
                    ? array_filter(['currency' => $price['currency'] ?? null, 'price' => (string) $price['price']], static fn (mixed $v): bool => $v !== null)
                    : null,
                'media' => $media !== [] ? $media : null,
                'primary' => isset($variant['primary']) ? (bool) $variant['primary'] : null,
                ...((string) $key === $target ? $changes : []),
            ], static fn (mixed $v): bool => $v !== null);
        }

        return $rows;
    }

    /** PUT şemasındaki alanlar (`currency` orada YOK). @param array<string, mixed> $priceData @return array<string, mixed> */
    private static function writablePriceData(array $priceData): array
    {
        return array_filter(
            array_intersect_key($priceData, array_flip(['vatPercent', 'discount', 'discountedPrice', 'shippingPrice'])),
            static fn (mixed $v): bool => $v !== null && $v !== '',
        );
    }

    /** @return array<string, mixed>|null */
    private function product(string $id): ?array
    {
        try {
            $product = $this->send('GET', "products/{$id}")->json();
        } catch (RequestException $e) {
            if ($e->response->status() === 404) {
                return null;
            }

            throw $e;
        }

        if (! is_array($product) || self::id($product['id'] ?? null) !== $id) {
            throw new RuntimeException('Shopier beklenen ürünü döndürmedi.');
        }

        return $product;
    }

    /**
     * Mutabakat okuması. Az üründe tek tek; çokta liste taranır (dakikada
     * 200 istek sınırı, listede sayfa başına 50 ürün).
     *
     * @param  list<Listing>  $listings
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>|null}>
     */
    private function remoteItems(array $listings): array
    {
        $wanted = [];

        foreach ($listings as $listing) {
            $identity = self::identity((string) $listing->external_id);

            if ($identity !== null) {
                $wanted[$identity[0]][(string) $listing->external_id] = $identity[1];
            }
        }

        $products = [];

        if (count($wanted) <= self::SINGLE_READ_LIMIT) {
            foreach (array_keys($wanted) as $id) {
                $product = $this->product((string) $id);

                if ($product !== null) {
                    $products[$id] = $product;
                }
            }
        } else {
            for ($page = 1, $hasMore = true; $hasMore && $page <= $this->maxImportPages() && count($products) < count($wanted); $page++) {
                [$rows, $hasMore] = $this->page('products', $page, ['sort' => 'dateAsc']);

                foreach ($rows as $row) {
                    $id = self::id($row['id'] ?? null);

                    if ($id !== null && isset($wanted[$id])) {
                        $products[$id] = $row;
                    }
                }
            }
        }

        $items = [];

        foreach ($products as $id => $product) {
            $variants = self::variants($product);

            foreach ($wanted[$id] as $externalId => $key) {
                if ($key === null ? $variants === [] : isset($variants[$key])) {
                    $items[$externalId] = [$product, $key === null ? null : $variants[$key]];
                }
            }
        }

        return $items;
    }

    // --------------------------------------------------------------- katalog

    public function maxImages(): int
    {
        return self::MAX_IMAGES;
    }

    /**
     * `POST /products` — yalnız TEK VARYANTLI ürün. Varyant açmak mağazanın
     * seçenek ve seçim kimliklerini ister; 34Pazar bunları eşleştirmiyor.
     *
     * KDV oranı gönderilmez (isteğe bağlı; 34Pazar bilmiyor).
     */
    public function createListing(ListingPayload $payload): AdapterResult
    {
        $variant = TenantContext::runAsSystem(static fn (): ?Variant => $payload->listing->loadMissing('variant')->variant)
            ?? throw ListingNotPublishable::because(PublishReason::INVALID_VARIANT);
        $sku = (string) $variant->sku;

        if (TenantContext::runAsSystem(static fn (): bool => Variant::query()
            ->where('product_id', $variant->product_id)->whereKeyNot($variant->id)->exists())) {
            throw ListingNotPublishable::because(PublishReason::INVALID_VARIANT, $sku);
        }

        $payer = $this->setting(self::SETTING_SHIPPING_PAYER);

        if (! in_array($payer, ['buyerPays', 'sellerPays'], true)) {
            throw ListingNotPublishable::because(PublishReason::CHANNEL_SETTING_REQUIRED, __('Yeni ürünlerde kargo bedeli'));
        }

        $title = trim($payload->title);

        if ($title === '') {
            throw ListingNotPublishable::because(PublishReason::TITLE_INVALID, $sku);
        }

        [$price, $quantity] = TenantContext::runAsSystem(static fn (): array => [
            ListingProjection::salePrice($payload->listing),
            ListingProjection::quantity($payload->listing),
        ]);

        if ((float) $price <= 0) {
            throw ListingNotPublishable::because(PublishReason::PRICE_INVALID, $sku);
        }

        // Belgede yalnız jpg, jpeg, png ve bmp yazıyor.
        $images = array_slice(array_values(array_filter(
            ChannelImages::urlsFor($variant, 'shopier'),
            static fn (string $url): bool => str_starts_with($url, 'https://')
                && in_array(strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true),
        )), 0, self::MAX_IMAGES);

        if ($images === []) {
            throw ListingNotPublishable::because(PublishReason::IMAGE_REQUIRED, 'JPG, PNG, BMP');
        }

        $description = trim((string) $payload->description);

        $product = $this->send('POST', 'products', [
            'title' => $title,
            ...($description !== '' ? ['description' => $description] : []),
            'type' => 'physical',
            'media' => array_map(
                static fn (string $url, int $i): array => ['type' => 'image', 'url' => $url, 'placement' => $i + 1],
                $images,
                array_keys($images),
            ),
            'priceData' => ['currency' => $this->channelCurrency(), 'price' => self::money($price)],
            // Yalnız AÇILIŞTA; sonrası stok akışının işi.
            'stockQuantity' => max(0, $quantity),
            'shippingPayer' => $payer,
        ])->json();

        $id = self::id(is_array($product) ? ($product['id'] ?? null) : null)
            ?? throw new RuntimeException('Shopier ürün kimliği döndürmedi.');

        return AdapterResult::success(array_filter([
            'external_id' => $id,
            'external_url' => $product['url'] ?? null,
        ]));
    }

    /**
     * Yalnız ad ve açıklama. Varyantta yazılmaz: ad ana ürünündür ve bir
     * varyantın adı bütün ürünü yeniden adlandırırdı.
     */
    public function updateListing(ListingPayload $payload): AdapterResult
    {
        $externalId = (string) $payload->listing->external_id;
        $identity = self::identity($externalId);

        if ($identity === null) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Shopier ürün kimliği geçersiz; ürünleri yeniden içe aktar.');
        }

        if ($identity[1] !== null) {
            throw ListingNotPublishable::because(PublishReason::LISTING_UPDATE_UNSUPPORTED, $externalId);
        }

        $body = array_filter([
            'title' => trim($payload->title),
            'description' => trim((string) $payload->description),
        ], static fn (string $v): bool => $v !== '');

        return ($body === [] ? null : $this->modify($externalId, static fn (): array => $body))
            ?? AdapterResult::success(['external_id' => $externalId]);
    }

    /** API'de ürünü gizlemek yok, yalnız kalıcı silme var; silme yapılmaz. */
    public function delist(Listing $listing): AdapterResult
    {
        return AdapterResult::failure(ErrorClass::VALIDATION, 'Shopier API\'sinde ürünü gizleme yok. Ürünü Shopier panelinden kaldır.');
    }

    /**
     * SKU olmadığı için ürün SKU ile aranamaz. Yalnız cevabı kaybolmuş bir
     * açma isteğinin ürünü aranır: isteğin gittiği andan beri açılan, aynı
     * adlı, başka listing'e bağlı olmayan TEK ürün.
     */
    public function findExistingListing(Variant $variant): ?RemoteListing
    {
        [$listing, $title] = TenantContext::runAsSystem(function () use ($variant): array {
            $listing = Listing::query()
                ->where('channel_connection_id', $this->connection->id)
                ->where('variant_id', $variant->id)
                ->whereNull('external_id')
                ->whereNotNull('create_requested_at')
                ->first();

            return [$listing, $listing === null ? '' : trim(app(ListingPayloadBuilder::class)->build($listing, 0)->title)];
        });

        if ($listing === null || $title === '') {
            return null;
        }

        [$rows] = $this->page('products', 1, [
            'sort' => 'dateAsc',
            'dateStart' => self::date($listing->create_requested_at->copy()->subMinutes(2)),
        ]);

        $matches = array_values(array_filter($rows, fn (array $row): bool => trim((string) ($row['title'] ?? '')) === $title
            && self::id($row['id'] ?? null) !== null
            && ! TenantContext::runAsSystem(fn (): bool => Listing::query()
                ->where('channel_connection_id', $this->connection->id)
                ->where('external_id', (string) $row['id'])
                ->exists())));

        return count($matches) === 1 ? self::toRemoteListing($matches[0], null, (string) $matches[0]['id']) : null;
    }

    public function fetchListing(Listing $listing): ?RemoteListing
    {
        foreach ($this->remoteItems([$listing]) as $externalId => [$product, $variant]) {
            return self::toRemoteListing($product, $variant, (string) $externalId);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>|null  $variant
     */
    private static function toRemoteListing(array $product, ?array $variant, string $externalId): RemoteListing
    {
        return new RemoteListing(
            externalId: $externalId,
            title: trim((string) ($product['title'] ?? '')),
            quantity: (int) (($variant ?? $product)['stockQuantity'] ?? 0),
            price: self::listPrice($product, $variant),
            status: 'active',
            url: isset($product['url']) ? (string) $product['url'] : null,
            observedAt: new DateTimeImmutable,
            parentExternalId: $variant === null ? null : (string) $product['id'],
        );
    }

    // ------------------------------------------------------------- siparişler

    /**
     * ÜÇ GEÇİŞ — Shopier'de "değişen siparişler" süzgeci YOK, `dateStart`
     * siparişin VERİLME tarihidir:
     *
     *   orders   → yeni verilen siparişler
     *   refunds  → iadesi işlenen siparişler (kendi tarihi var)
     *   open     → bizde kargo bekleyen ama Shopier'de artık beklemeyenler
     */
    public function fetchOrders(CarbonInterface $since, ?string $cursor = null): OrderPage
    {
        [$phase, $page] = [...explode(':', $cursor ?? 'orders:1', 2), '1'];
        $page = max(1, (int) $page);

        if ($phase === 'open') {
            return new OrderPage($this->closedOrderRecords());
        }

        $records = [];

        if ($phase === 'refunds') {
            // Bir günlük pay: iadenin listeye ne zaman düştüğü belgede yok.
            [$refunds, $hasMore] = $this->page('refunds', $page, [
                'status' => 'succeeded',
                'dateStart' => self::date($since->copy()->subDay()),
                'sort' => 'dateAsc',
            ]);

            foreach ($refunds as $refund) {
                $orderId = self::id($refund['orderId'] ?? null);
                $refundId = self::id($refund['id'] ?? null);

                if ($orderId === null || $refundId === null || $this->eventKnown("{$orderId}:refunded:{$refundId}") || ! $this->orderKnown($orderId)) {
                    continue;
                }

                $order = $this->order($orderId);

                if ($order !== null) {
                    $order['refunds'] = array_column([...array_filter((array) ($order['refunds'] ?? []), 'is_array'), $refund], null, 'id');
                    $records = [...$records, ...$this->recordsFor($order)];
                }
            }

            return new OrderPage($records, $hasMore ? 'refunds:'.($page + 1) : 'open', true);
        }

        // Bir günlük pay: liste yalnız ödenmişleri gösterir ama tarih siparişin
        // verilme anıdır; ödemesi geç onaylanan sipariş dar pencereden kaçardı.
        [$orders, $hasMore] = $this->page('orders', $page, [
            'dateStart' => self::date($since->copy()->subDay()),
            'sort' => 'dateAsc',
        ]);

        foreach ($orders as $order) {
            $records = [...$records, ...$this->recordsFor($order)];
        }

        return new OrderPage($records, $hasMore ? 'orders:'.($page + 1) : 'refunds:1', true);
    }

    /**
     * Bizde kargo bekleyen siparişlerden Shopier'in "kargo bekliyor"
     * listesinde OLMAYANLAR. Liste yarım okunabilseydi açık sipariş kapanmış
     * sanılırdı; bu yüzden her aday ayrıca tek tek okunur.
     *
     * @return list<array<string, mixed>>
     */
    private function closedOrderRecords(): array
    {
        $open = TenantContext::runAsSystem(fn (): array => Order::query()
            ->where('channel_connection_id', $this->connection->id)
            ->where('state', OrderState::AWAITING_SHIPMENT->value)
            ->where('placed_at', '>=', now()->subDays(self::OPEN_ORDER_DAYS))
            ->orderBy('placed_at')
            ->pluck('placed_at', 'external_id')
            ->all());

        if ($open === []) {
            return [];
        }

        $oldest = reset($open);

        for ($page = 1, $hasMore = true; $hasMore && $open !== [] && $page <= $this->maxImportPages(); $page++) {
            [$orders, $hasMore] = $this->page('orders', $page, [
                'fulfillmentStatus' => 'unfulfilled',
                'dateStart' => self::date($oldest->copy()->subHour()),
                'sort' => 'dateAsc',
            ]);

            foreach ($orders as $order) {
                unset($open[(string) ($order['id'] ?? '')]);
            }
        }

        $records = [];

        foreach (array_slice(array_keys($open), 0, self::OPEN_ORDER_READS) as $id) {
            $order = self::id((string) $id) === null ? null : $this->order((string) $id);

            if ($order !== null) {
                $records = [...$records, ...$this->recordsFor($order)];
            }
        }

        return $records;
    }

    /**
     * Siparişin o anki hâli → olay kayıtları.
     *
     * - Ödenmemiş sipariş alınmaz. Bağlantıdan ÖNCE verilen sipariş alınmaz:
     *   satışı içe aktarılan açılış stoğuna zaten yansımıştır.
     * - Shopier'de İPTAL DURUMU YOK. Kargolanmadan tamamı iade edilen sipariş
     *   iptaldir ve stok geri eklenir. İlk kez bu hâlde görülürse alınmaz
     *   (net etki sıfır).
     * - Kargolanmış siparişin iadesi ve her KISMİ iade yalnız para kaydıdır:
     *   iadede ürün satırı yok, malın döndüğünü de söylemez.
     *
     * İptal, iade kaydından ÖNCE üretilir: tur ortada kesilirse iade olayının
     * varlığı "bu sipariş işlendi" sayılır ve iptal kaybolurdu.
     *
     * @param  array<string, mixed>  $order
     * @return list<array<string, mixed>>
     */
    private function recordsFor(array $order): array
    {
        $id = self::id($order['id'] ?? null);

        if ($id === null) {
            return [];
        }

        $kept = self::withoutPersonalData($order);
        $fulfilled = ($order['status'] ?? null) === 'fulfilled';
        $refundedInFull = self::refundedInFull($kept);
        $records = [];

        if (! $this->orderKnown($id)) {
            $placedAt = self::channelDate($order['dateCreated'] ?? null);
            $connectedAt = $this->connection->connected_at;

            if (($order['paymentStatus'] ?? 'paid') !== 'paid'
                || ($refundedInFull && ! $fulfilled)
                || ($placedAt !== null && $connectedAt !== null && $placedAt < $connectedAt->toDateTimeImmutable())) {
                return [];
            }

            $records[] = ['_kind' => 'created', ...$kept];
        }

        if ($fulfilled) {
            $records[] = ['_kind' => 'updated', ...$kept];

            if (self::trackingOf($kept) !== null) {
                $records[] = ['_kind' => 'fulfilled', ...$kept];
            }
        } elseif ($refundedInFull && ! $this->shippedHere($id)) {
            $records[] = ['_kind' => 'cancelled', ...$kept];
        }

        foreach ($kept['refunds'] as $refund) {
            $records[] = ['_kind' => 'refunded', '_refund' => $refund['id'], ...$kept];
        }

        return $records;
    }

    /**
     * `{id}:created` · `{id}:updated:fulfilled` · `{id}:fulfilled:{takip}` ·
     * `{id}:cancelled` · `{id}:refunded:{iade}`.
     *
     * @param  array<string, mixed>  $order
     */
    public function pollingEventIdFor(array $order): ?string
    {
        $id = self::id($order['id'] ?? null);

        return $id === null ? null : match ($order['_kind'] ?? null) {
            'created' => "{$id}:created",
            'cancelled' => "{$id}:cancelled",
            'updated' => "{$id}:updated:".($order['status'] ?? ''),
            'fulfilled' => "{$id}:fulfilled:".self::trackingOf($order),
            'refunded' => "{$id}:refunded:".($order['_refund'] ?? ''),
            default => null,
        };
    }

    public function parseOrderEvent(InboxMessage $message): ?NormalizedOrderEvent
    {
        /** @var array<string, mixed> $payload */
        $payload = is_array($message->payload) ? $message->payload : [];
        $eventId = $this->pollingEventIdFor($payload);

        if ($eventId === null) {
            return null;
        }

        $id = (string) self::id($payload['id']);
        $kind = (string) $payload['_kind'];
        $placedAt = self::channelDate($payload['dateCreated'] ?? null);
        $refunds = (array) ($payload['refunds'] ?? []);
        $currency = strtoupper(trim((string) ($payload['currency'] ?? ''))) ?: (string) $this->channelCurrency();

        $body = [
            'external_number' => $id,
            'status' => $kind === 'cancelled' ? 'cancelled' : (string) ($payload['status'] ?? 'unfulfilled'),
            'financial_status' => match (true) {
                self::refundedInFull($payload) => 'refunded',
                $refunds !== [] => 'partially_refunded',
                default => 'paid',
            },
            'currency' => $currency,
            'subtotal' => self::money($payload['totals']['subtotal'] ?? 0),
            'shipping_total' => self::money($payload['totals']['shipping'] ?? 0),
            'grand_total' => self::money($payload['totals']['total'] ?? 0),
            'lines' => self::lines($payload),
            'customer_ref' => [],
        ];

        $occurredAt = null;

        if ($kind === 'created') {
            $occurredAt = $placedAt;
        } elseif ($kind === 'fulfilled') {
            $shipment = self::trackingRow($payload) ?? [];
            $tracking = (string) self::trackingOf($payload);
            $occurredAt = self::channelDate($shipment['dateDispatched'] ?? null);
            $body['fulfillment'] = array_filter([
                'external_id' => $tracking,
                'tracking_number' => $tracking,
                'carrier' => self::CARRIERS[$shipment['company'] ?? ''] ?? $shipment['company'] ?? null,
                'status' => 'shipped',
            ], static fn (mixed $v): bool => $v !== null && $v !== '');
        } elseif ($kind === 'refunded') {
            foreach ($refunds as $refund) {
                if ((string) ($refund['id'] ?? '') === (string) $payload['_refund']) {
                    $occurredAt = self::channelDate($refund['dateRefunded'] ?? $refund['dateCreated'] ?? null);
                    $body['refund_records'] = [[
                        'external_refund_id' => (string) $refund['id'],
                        'amount' => self::money($refund['total'] ?? 0),
                        'currency' => $currency,
                        'status' => 'succeeded',
                        'occurred_at' => $occurredAt?->format(DATE_ATOM),
                    ]];
                }
            }

            // Para iadesi stok hareketi DEĞİLDİR ve başlık durumunu değiştirmez.
            $body['returns_restocked_via_claims'] = true;
            unset($body['status'], $body['lines']);
        }

        return new NormalizedOrderEvent(
            type: $kind === 'refunded' ? 'returned' : $kind,
            externalOrderId: $id,
            externalRef: $message->external_event_id ?? $eventId,
            payload: $body,
            occurredAt: $occurredAt,
            placedAt: $placedAt,
        );
    }

    /**
     * Shopier satıra kimlik vermiyor; kimlik ürün + seçimler + ek
     * seçeneklerdir. Aynı satır iki kez gelirse sıra numarası eklenir.
     *
     * @param  array<string, mixed>  $order
     * @return list<array<string, mixed>>
     */
    private static function lines(array $order): array
    {
        $lines = [];
        $seen = [];

        foreach ((array) ($order['lineItems'] ?? []) as $line) {
            $productId = self::id($line['productId'] ?? null);
            $selections = self::key(array_column((array) ($line['selection'] ?? []), 'id'));
            $externalId = $productId === null ? null : $productId.($selections === '' ? '' : "-{$selections}");
            $options = self::key(array_column((array) ($line['options'] ?? []), 'id'));

            $lineId = ($externalId ?? 'urun-yok').($options === '' ? '' : "+{$options}");
            $seen[$lineId] = ($seen[$lineId] ?? 0) + 1;

            $choices = implode(' / ', array_filter(array_column((array) ($line['selection'] ?? []), 'title')));
            $title = trim((string) ($line['title'] ?? ''));

            $lines[] = array_filter([
                'external_line_id' => $seen[$lineId] === 1 ? $lineId : "{$lineId}#{$seen[$lineId]}",
                'external_variant_id' => $externalId,
                'sku' => '',
                'title' => $choices === '' ? $title : "{$title} ({$choices})",
                'quantity' => (int) ($line['quantity'] ?? 0),
                'unit_price' => self::money($line['price'] ?? 0),
                'line_total' => self::money($line['total'] ?? 0),
            ], static fn (mixed $v): bool => $v !== null);
        }

        return $lines;
    }

    /** Onay adımı yok. */
    public function acknowledgeOrder(Order $order): AdapterResult
    {
        return AdapterResult::success(['acknowledged' => true]);
    }

    private function orderKnown(string $id): bool
    {
        return $this->eventKnown("{$id}:created") || $this->ourOrder($id) !== null;
    }

    private function eventKnown(string $eventId): bool
    {
        return TenantContext::runAsSystem(fn (): bool => InboxMessage::query()
            ->where('channel_connection_id', $this->connection->id)
            ->where('external_event_id', $eventId)
            ->exists());
    }

    /** Kargoya verildiğini biz biliyorsak mal depoda değildir; stok EKLENMEZ. */
    private function shippedHere(string $id): bool
    {
        return in_array($this->ourOrder($id)?->state, [OrderState::SHIPPED->value, OrderState::DELIVERED->value], true);
    }

    private function ourOrder(string $id): ?Order
    {
        return TenantContext::runAsSystem(fn (): ?Order => Order::query()
            ->where('channel_connection_id', $this->connection->id)
            ->where('external_id', $id)
            ->first());
    }

    /** @return array<string, mixed>|null */
    private function order(string $id): ?array
    {
        try {
            $order = $this->send('GET', "orders/{$id}")->json();
        } catch (RequestException $e) {
            if ($e->response->status() === 404) {
                return null;
            }

            throw $e;
        }

        if (! is_array($order) || self::id($order['id'] ?? null) !== $id) {
            throw new RuntimeException('Shopier beklenen siparişi döndürmedi.');
        }

        return $order;
    }

    /**
     * Inbox'a yalnız gereken alanlar yazılır: ad, adres, telefon, e-posta,
     * kimlik numarası ve alıcı notu girmez. İadelerden yalnız tamamlananlar.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private static function withoutPersonalData(array $order): array
    {
        $only = static fn (mixed $rows, array $keys): array => array_values(array_map(
            static fn (array $row): array => array_intersect_key($row, array_flip($keys)),
            array_filter((array) $rows, 'is_array'),
        ));

        $lines = [];

        foreach (array_filter((array) ($order['lineItems'] ?? []), 'is_array') as $line) {
            $lines[] = [
                ...array_intersect_key($line, array_flip(['productId', 'title', 'type', 'quantity', 'price', 'total'])),
                'selection' => $only($line['selection'] ?? [], ['id', 'title']),
                'options' => $only($line['options'] ?? [], ['id', 'title']),
            ];
        }

        return [
            ...array_intersect_key($order, array_flip(['id', 'status', 'paymentStatus', 'dateCreated', 'currency'])),
            'totals' => array_intersect_key((array) ($order['totals'] ?? []), array_flip(['subtotal', 'shipping', 'discount', 'total'])),
            'lineItems' => $lines,
            'fulfillments' => $only($order['fulfillments'] ?? [], ['type', 'status', 'dateDispatched', 'company', 'code', 'trackingNumber']),
            'refunds' => array_values(array_filter(
                $only($order['refunds'] ?? [], ['id', 'type', 'status', 'dateCreated', 'dateRefunded', 'total']),
                static fn (array $refund): bool => ($refund['status'] ?? null) === 'succeeded' && self::id($refund['id'] ?? null) !== null,
            )),
        ];
    }

    /** Tam iade: tipi `full` ya da iadelerin toplamı sipariş toplamı. @param array<string, mixed> $order */
    private static function refundedInFull(array $order): bool
    {
        $refunds = (array) ($order['refunds'] ?? []);
        $total = (float) ($order['totals']['total'] ?? 0);

        return in_array('full', array_column($refunds, 'type'), true)
            || ($total > 0 && round(array_sum(array_map('floatval', array_column($refunds, 'total'))), 2) >= round($total, 2));
    }

    /** Takip numaralı son gidiş gönderisi. @param array<string, mixed> $order @return array<string, mixed>|null */
    private static function trackingRow(array $order): ?array
    {
        foreach (array_reverse((array) ($order['fulfillments'] ?? [])) as $row) {
            if (is_array($row) && ($row['type'] ?? null) !== 'returnShipment' && trim((string) ($row['trackingNumber'] ?? '')) !== '') {
                return $row;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $order */
    private static function trackingOf(array $order): ?string
    {
        $row = self::trackingRow($order);

        return $row === null ? null : trim((string) $row['trackingNumber']);
    }

    // -------------------------------------------------------------- kargo

    /**
     * `PUT /orders/{id}` siparişi KAPATIR ve alıcıya bildirim gidebilir;
     * önce okunur, kapanmış sipariş ikinci kez yazılmaz.
     */
    public function pushFulfillment(Fulfillment $fulfillment): AdapterResult
    {
        $orderId = self::id($fulfillment->order?->external_id);
        $tracking = trim((string) $fulfillment->tracking_number);

        if ($orderId === null) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Kargo bildirimi için siparişin kanal kimliği yok.');
        }

        if ($tracking === '') {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Shopier için takip numarası boş olamaz.');
        }

        $order = $this->order($orderId);

        if ($order === null) {
            return AdapterResult::failure(ErrorClass::NOT_FOUND, 'Sipariş Shopier\'de bulunamadı.');
        }

        $kept = self::withoutPersonalData($order);

        if (($order['status'] ?? null) === 'fulfilled') {
            return AdapterResult::success(['already_shipped' => true, 'external_id' => self::trackingOf($kept) ?? $tracking]);
        }

        if (self::refundedInFull($kept)) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Siparişin tamamı Shopier\'de iade edilmiş; kargo bildirilmedi.');
        }

        if (! in_array('physical', array_column($kept['lineItems'], 'type'), true)) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Siparişte kargolanacak fiziksel ürün yok; siparişi Shopier panelinden tamamla.');
        }

        try {
            $this->send('PUT', "orders/{$orderId}", ['fulfillments' => [
                'productType' => 'physical',
                'shippingCompany' => self::carrierCode((string) $fulfillment->carrier),
                'trackingNumber' => $tracking,
            ]]);
        } catch (RequestException $e) {
            if ($e->response->status() !== 403) {
                throw $e;
            }

            return AdapterResult::failure(ErrorClass::VALIDATION, 'Shopier anahtarının sipariş güncelleme izni yok. Takip numarasını Shopier panelinden gir.');
        }

        return AdapterResult::success(['external_id' => $tracking]);
    }

    /** @return array<string, string> */
    public function fetchCarriers(): array
    {
        return self::CARRIERS;
    }

    /** "Yurtiçi Kargo" → `yurtici`; listede olmayan firma `other`. */
    private static function carrierCode(string $carrier): string
    {
        $name = (string) preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($carrier)));

        foreach (array_keys(self::CARRIERS) as $code) {
            if ($name !== '' && str_starts_with($name, strtolower($code))) {
                return $code;
            }
        }

        return 'other';
    }

    // ------------------------------------------------------------------- iç

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, mixed>  $query
     */
    private function send(string $method, string $resource, ?array $body = null, array $query = []): Response
    {
        if ((string) ($this->secrets()[self::TOKEN_SECRET] ?? '') === '') {
            throw new RuntimeException('Shopier erişim anahtarı yok; bağlantıyı düzenleyip anahtarı gir.');
        }

        $response = $this->client->request($method, self::BASE_URL.$resource, body: $body, query: $query);

        $response->throw();

        // 3xx `throw()` ile yükselmez; yazma "başarılı" görünürdü.
        if (! $response->successful()) {
            throw new RequestException($response);
        }

        return $response;
    }

    /**
     * Liste sayfası. Gövde dizi değilse İSTİSNA: boş liste sanılsaydı
     * siparişler "yok" görünürdü.
     *
     * @param  array<string, mixed>  $query
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function page(string $resource, int $page, array $query): array
    {
        $response = $this->send('GET', $resource, query: ['limit' => self::PAGE_SIZE, 'page' => $page, ...$query]);
        $rows = $response->json();

        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('Shopier beklenen listeyi döndürmedi.');
        }

        $totalPages = $response->header('Shopier-Pagination-Total-Pages');

        return [
            array_values(array_filter($rows, 'is_array')),
            ctype_digit($totalPages) ? $page < (int) $totalPages : count($rows) >= self::PAGE_SIZE,
        ];
    }

    /** Kimlik istek ADRESİNE girer; yalnız harf, rakam ve alt çizgi. */
    private static function id(mixed $value): ?string
    {
        $value = is_string($value) || is_int($value) ? trim((string) $value) : '';

        return preg_match('/^\w{1,64}$/', $value) === 1 ? $value : null;
    }

    /** @return array{0: string, 1: string|null}|null [ürün, seçim anahtarı] */
    private static function identity(string $externalId): ?array
    {
        [$product, $key] = [...explode('-', $externalId, 2), null];

        return self::id($product) === null || $key === '' ? null : [$product, $key];
    }

    /** Kimlikleri sıralı birleştirir; kanalın sırası değişince kimlik değişmez. @param array<int, mixed> $ids */
    private static function key(array $ids): string
    {
        $ids = array_filter(array_map(self::id(...), $ids), static fn (?string $id): bool => $id !== null);
        sort($ids, SORT_STRING);

        return implode('-', $ids);
    }

    /** Değer dizi de tek dize de gelebilir (belgenin iki örneği farklı). @return list<string> */
    private static function strings(mixed $value): array
    {
        return array_values(array_map(
            static fn (mixed $v): string => trim((string) $v),
            array_filter(is_array($value) ? $value : [$value], static fn (mixed $v): bool => is_scalar($v) && trim((string) $v) !== ''),
        ));
    }

    /** @param array<string, mixed> $product @return array<string, array<string, mixed>> */
    private static function variants(array $product): array
    {
        $variants = [];

        foreach ((array) ($product['variants'] ?? []) as $variant) {
            $key = is_array($variant) ? self::key(self::strings($variant['selectionId'] ?? null)) : '';

            if ($key !== '') {
                $variants[$key] = $variant;
            }
        }

        return $variants;
    }

    /** ["Beden" => "M", "Renk" => "Kırmızı"]. @param array<string, mixed> $variant @return array<string, string> */
    private static function optionsOf(array $variant): array
    {
        $names = self::strings($variant['variationTitle'] ?? null);
        $options = [];

        foreach (self::strings($variant['selectionTitle'] ?? null) as $i => $value) {
            $options[$names[$i] ?? 'Seçenek '.($i + 1)] = $value;
        }

        // Sıra varyanttan varyanta değişebilir.
        ksort($options);

        return $options;
    }

    /** @return list<string> */
    private static function mediaUrls(mixed $media): array
    {
        $media = array_filter((array) $media, static fn (mixed $m): bool => is_array($m) && str_starts_with((string) ($m['url'] ?? ''), 'https://'));
        usort($media, static fn (array $a, array $b): int => (int) ($a['placement'] ?? 0) <=> (int) ($b['placement'] ?? 0));

        return array_values(array_unique(array_column($media, 'url')));
    }

    /** Varyantın kendi fiyatı yoksa ürünün fiyatı. @param array<string, mixed> $product @param array<string, mixed>|null $variant */
    private static function listPrice(array $product, ?array $variant): ?string
    {
        foreach ([$variant, $product] as $row) {
            if (is_numeric($row['priceData']['price'] ?? null) && (float) $row['priceData']['price'] > 0) {
                return self::money($row['priceData']['price']);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $product @param array<string, mixed>|null $variant */
    private static function currencyOf(array $product, ?array $variant): ?string
    {
        foreach ([$variant, $product] as $row) {
            $currency = strtoupper(trim((string) ($row['priceData']['currency'] ?? '')));

            if ($currency !== '') {
                return $currency;
            }
        }

        return null;
    }

    /** Açık kampanyanın fiyatı. @param array<string, mixed> $product */
    private static function campaignPrice(array $product): ?string
    {
        $data = (array) ($product['priceData'] ?? []);

        return ($data['discount'] ?? false) === true && is_numeric($data['discountedPrice'] ?? null)
            ? self::money($data['discountedPrice'])
            : null;
    }

    private static function money(mixed $value): string
    {
        return number_format(round((float) $value, 2), 2, '.', '');
    }

    private static function date(DateTimeInterface $at): string
    {
        return DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone(self::CHANNEL_TIMEZONE))->format(self::DATE_FORMAT);
    }

    /** Ofsetsiz tarih Türkiye saati sayılır. */
    private static function channelDate(mixed $raw): ?DateTimeImmutable
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable(trim($raw), new DateTimeZone(self::CHANNEL_TIMEZONE));
        } catch (Throwable) {
            return null;
        }
    }

    private function setting(string $key): ?string
    {
        $value = $this->connection->settings[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** @return array<string, mixed> */
    private function secrets(): array
    {
        try {
            return TenantContext::runAsSystem(fn (): array => app(CredentialVault::class)->read($this->connection));
        } catch (Throwable) {
            return [];
        }
    }
}
