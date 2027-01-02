<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Wix;

use App\Domain\Channels\Contracts\AdapterResult;
use App\Domain\Channels\Contracts\ChannelAdapter;
use App\Domain\Channels\Contracts\DeclaresChannelCurrency;
use App\Domain\Channels\Contracts\DeclaresRequestQuota;
use App\Domain\Channels\Contracts\HealthResult;
use App\Domain\Channels\Contracts\MapsOrderState;
use App\Domain\Channels\Contracts\RateLimitProfile;
use App\Domain\Channels\Contracts\SupportsCatalogImport;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Contracts\SupportsInventory;
use App\Domain\Channels\Contracts\SupportsOrders;
use App\Domain\Channels\Contracts\SupportsPricing;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Channels\Support\MapsOrderStateFromTable;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\NormalizedOrderEvent;
use App\Domain\Sync\Support\OrderPage;
use App\Domain\Sync\Support\PricePushBatch;
use App\Domain\Sync\Support\RemoteInventorySnapshot;
use App\Domain\Sync\Support\RemotePriceSnapshot;
use App\Domain\Sync\Support\RemoteProduct;
use App\Domain\Sync\Support\RemoteProductPage;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

/**
 * Wix Stores adapter'ı — YALNIZ Catalog V3.
 *
 * Kaynak: resmî belge `dev.wix.com/docs/api-reference` (2 Oca 2027). Notlar ve
 * doğrulanamayanlar: `docs/WIX-API-NOTLARI.md`. Gerçek mağazayla SINANMADI.
 *
 * KİMLİK: satıcının kendi API anahtarı + site kimliği. Ortak başvurusu ve OAuth
 * yok; anahtar `Authorization` başlığına OLDUĞU GİBİ (Bearer'sız) yazılır.
 *
 * MODEL: varyant kimliği Wix'te ürünler arasında tekil değildir, bu yüzden
 * listing kimliği `{productId}:{variantId}`, üst kimlik `productId`'dir.
 *
 * REVISION: stok kalemi ve ürün güncel `revision` ile yazılır; arada mağaza
 * değiştirdiyse Wix reddeder. Her yazmadan hemen önce okunur.
 *
 * YOK: ürün açma, webhook (API anahtarıyla kurulumu belgeli değil), Catalog V1.
 */
final class WixAdapter implements ChannelAdapter, DeclaresChannelCurrency, MapsOrderState, SupportsCatalogImport, SupportsFulfillment, SupportsInventory, SupportsOrders, SupportsPricing
{
    use DeclaresRequestQuota;
    use MapsOrderStateFromTable;

    public const BASE_URL = 'https://www.wixapis.com';

    /**
     * Kasadaki ad. `api_key` DEĞİL: o ad istemcide Basic auth çiftinin parçasıdır.
     */
    public const API_KEY_SECRET = 'wix_api_key';

    public const SITE_ID_KEY = 'wix_site_id';

    public const CURRENCY_KEY = 'wix_currency';

    private const ORDER_STATE_MAP = [
        'approved' => 'awaiting_shipment',
        'partially_fulfilled' => 'awaiting_shipment',
        'fulfilled' => 'shipped',
        'canceled' => 'cancelled',
    ];

    private const IMPORT_PAGE_SIZE = 100;

    private const ORDER_PAGE_SIZE = 100;

    private const INVENTORY_PAGE_SIZE = 1000;

    private const MAX_INVENTORY_BATCH = 100;

    /** Fiyat ürün başına iki istektir (oku + yaz); parti küçük tutulur. */
    private const MAX_PRICE_BATCH = 20;

    /** Wix `quantity` üst sınırı. */
    private const MAX_QUANTITY = 99999;

    /** Takip bağlantısını Wix'in kendisinin ürettiği firmalar. */
    private const CARRIERS = [
        'fedex' => 'FedEx',
        'ups' => 'UPS',
        'usps' => 'USPS',
        'dhl' => 'DHL',
        'canadaPost' => 'Canada Post',
        'hermes' => 'Hermes',
    ];

    private const PRODUCT_FIELDS = [
        'CURRENCY',
        // Maliyet geri yazılmazsa silinir; izin yoksa Wix 403 döner.
        'MERCHANT_DATA',
        'VARIANT_OPTION_CHOICE_NAMES',
        'PRODUCT_CHOICES_MEDIA_REFERENCES',
        'PRODUCT_CHOICES_DISPLAY_IMAGE',
    ];

    private ?string $defaultLocation = null;

    public function __construct(
        private readonly ChannelConnection $connection,
        private readonly ChannelHttpClient $client,
    ) {}

    public function connection(): ChannelConnection
    {
        return $this->connection;
    }

    /** Satıcının bildirdiği para birimi; sağlık kontrolü mağazanınkiyle karşılaştırır. */
    public function channelCurrency(): ?string
    {
        $currency = strtoupper(trim((string) ($this->connection->settings[self::CURRENCY_KEY] ?? '')));

        return $currency !== '' ? $currency : null;
    }

    // ---------------------------------------------------------------- sağlık

    /**
     * Katalog sürümü, para birimi, stok konumu ve sipariş izni birlikte sınanır:
     * eksik izin burada görünmezse ilk gönderimde kalıcı hata olarak çıkardı.
     */
    public function healthCheck(): HealthResult
    {
        $startedAt = hrtime(true);

        try {
            $version = (string) ($this->get('/stores/v3/provision/version')['catalogVersion'] ?? '');

            if ($version !== 'V3_CATALOG') {
                return HealthResult::unhealthy(match ($version) {
                    'V1_CATALOG' => 'Bu mağaza Wix\'in eski kataloğunu (Catalog V1) kullanıyor. 34Pazar yalnız Catalog V3 mağazalarını destekler.',
                    'STORES_NOT_INSTALLED' => 'Bu sitede Wix Stores kurulu değil. Site kimliğini kontrol et ya da siteye mağaza ekle.',
                    default => 'Wix katalog sürümü okunamadı: '.($version !== '' ? $version : 'boş yanıt'),
                });
            }

            $product = $this->queryVariants(['cursorPaging' => ['limit' => 1]])['variants'][0]['productData'] ?? [];
            $currency = strtoupper((string) ($product['currency'] ?? ''));

            if ($currency !== '' && $currency !== $this->channelCurrency()) {
                return HealthResult::unhealthy("Wix mağazasının para birimi {$currency}, bağlantıda ".($this->channelCurrency() ?? 'boş').' yazıyor. Bağlantıyı doğru para birimiyle yeniden kur.');
            }

            if ($this->defaultLocation() === null) {
                return HealthResult::unhealthy('Wix mağazasında varsayılan stok konumu bulunamadı; stok yazılamaz.');
            }

            $this->searchOrders(['cursorPaging' => ['limit' => 1]]);
        } catch (RequestException $e) {
            return HealthResult::unhealthy(match ($e->response->status()) {
                401 => 'Wix API anahtarını kabul etmedi. Anahtarı eksiksiz kopyaladığından ve iptal etmediğinden emin ol.',
                403 => 'Wix bu siteye erişim vermedi. Anahtarın bu site için açıldığını, Wix Stores ve sipariş izinlerinin seçili olduğunu ve site kimliğini kontrol et.',
                default => $e->getMessage(),
            });
        } catch (Throwable $e) {
            return HealthResult::unhealthy($e->getMessage());
        }

        return HealthResult::healthy((int) round((hrtime(true) - $startedAt) / 1_000_000));
    }

    public function rateLimitProfile(): RateLimitProfile
    {
        $profile = $this->connection->channelType?->rate_limit_profile;

        return is_array($profile) && $profile !== []
            ? RateLimitProfile::fromArray($profile)
            : RateLimitProfile::conservative();
    }

    public function classifyError(Throwable $e): ErrorClass
    {
        if ($e instanceof ConnectionException || ! $e instanceof RequestException) {
            return ErrorClass::NETWORK;
        }

        $status = $e->response->status();

        return match (true) {
            $status === 429 => ErrorClass::RATE_LIMITED,
            $status === 401, $status === 403 => ErrorClass::AUTHENTICATION,
            $status === 404 => ErrorClass::NOT_FOUND,
            $status === 408 => ErrorClass::TIMEOUT,
            $status === 409 => ErrorClass::CONFLICT,
            $status >= 500 => ErrorClass::SERVER_ERROR,
            $status >= 400 => ErrorClass::VALIDATION,
            default => ErrorClass::SERVER_ERROR,
        };
    }

    /** Webhook kullanılmıyor; imzasız gövde ASLA kabul edilmez. */
    public function verifyWebhookSignature(string $raw, array $headers): bool
    {
        return false;
    }

    public function extractEventId(array $headers): ?string
    {
        return null;
    }

    public function extractEventType(array $headers): string
    {
        return 'order.polled';
    }

    // ------------------------------------------------------------ içe aktarma

    public function fetchProductPage(?string $cursor = null): RemoteProductPage
    {
        $body = $this->queryVariants(['cursorPaging' => array_filter([
            'limit' => self::IMPORT_PAGE_SIZE,
            'cursor' => $cursor,
        ])]);

        $variants = array_values(array_filter(
            self::rows($body['variants'] ?? null),
            static fn (array $variant): bool => ($variant['variantId'] ?? '') !== '' && ($variant['productData']['productId'] ?? '') !== '',
        ));

        $stock = $this->inventoryItems(array_map(static fn (array $v): string => (string) $v['productData']['productId'], $variants));
        $skuCounts = array_count_values(array_map(static fn (array $v): string => trim((string) ($v['sku'] ?? '')), $variants));

        $products = array_map(
            fn (array $variant): RemoteProduct => $this->toRemoteProduct($variant, $stock, $skuCounts),
            $variants,
        );

        $next = self::nextCursor($body['pagingMetadata'] ?? null);

        return new RemoteProductPage(products: $products, nextCursor: $next, hasMore: $next !== null);
    }

    public function maxImportPages(): int
    {
        return 500;
    }

    /**
     * @param  array<string, mixed>  $variant
     * @param  array<string, array<string, mixed>>  $stock
     * @param  array<string, int>  $skuCounts
     */
    private function toRemoteProduct(array $variant, array $stock, array $skuCounts): RemoteProduct
    {
        $product = $variant['productData'];
        $productId = (string) $product['productId'];
        $externalId = $productId.':'.$variant['variantId'];
        $sku = trim((string) ($variant['sku'] ?? ''));

        // SKU yoksa ya da iki varyantta aynıysa üretilir: aynı SKU'yla iki
        // varyant tek ürüne yazılır ve biri ötekinin fiyatını ezerdi.
        if ($sku === '' || ($skuCounts[$sku] ?? 0) > 1) {
            $sku = 'WIX-'.strtoupper(substr(sha1($externalId), 0, 16));
        }

        $options = [];

        foreach (self::rows($variant['optionChoices'] ?? null) as $choice) {
            $name = trim((string) ($choice['optionChoiceNames']['optionName'] ?? ''));
            $value = trim((string) ($choice['optionChoiceNames']['choiceName'] ?? ''));

            if ($name !== '' && $value !== '') {
                $options[$name] = $value;
            }
        }

        $image = (string) ($variant['media']['image']['url'] ?? '');
        $price = WixPriceMerger::amount($variant, 'actualPrice');
        $currency = strtoupper((string) ($product['currency'] ?? ''));
        $item = $stock[$externalId] ?? null;

        return new RemoteProduct(
            externalId: $externalId,
            sku: $sku,
            title: trim((string) ($product['name'] ?? '')) ?: $sku,
            price: $price === null ? null : self::money($price),
            // Stok takibi kapalıysa adet BİLİNMİYOR; 0 yazılmaz.
            quantity: self::trackedQuantity($item),
            barcode: trim((string) ($variant['barcode'] ?? '')) ?: null,
            status: ($variant['visible'] ?? true) !== false && ($product['visible'] ?? true) !== false ? 'active' : 'inactive',
            images: str_starts_with($image, 'https://') ? [$image] : [],
            raw: $variant,
            listingIdentity: ['external_id' => $externalId, 'external_parent_id' => $productId],
            currency: $currency !== '' ? $currency : $this->channelCurrency(),
            options: $options,
        );
    }

    // ------------------------------------------------------------------ stok

    /**
     * MUTLAK stok, yalnız VARSAYILAN konuma — Wix satışı da oradan düşer.
     *
     * Stok takibi kapalı kaleme yazılmaz: adet göndermek takibi açar ve
     * "sınırsız" satılan ürünü sessizce sınırlardı.
     */
    public function pushInventory(InventoryPushBatch $batch): AdapterResult
    {
        if ($batch->isEmpty()) {
            return AdapterResult::success(['pushed' => 0]);
        }

        if ($this->defaultLocation() === null) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Wix mağazasında varsayılan stok konumu bulunamadı.');
        }

        $pending = [];
        $rejected = [];

        foreach ($batch->items as $index => $item) {
            if (self::split($item->externalId) === null) {
                $rejected[$index] = 'Wix ürün kimliği geçersiz; ürünü kanaldan yeniden içe aktar.';
            } elseif ($item->quantity > self::MAX_QUANTITY) {
                $rejected[$index] = 'Wix en çok '.self::MAX_QUANTITY.' adet stok kabul eder.';
            } else {
                $pending[$index] = ['external_id' => $item->externalId, 'quantity' => max(0, $item->quantity)];
            }
        }

        $conflicts = $this->writeInventory($pending, $rejected);

        // Okuma ile yazma arasında mağaza stoğu değiştirdiyse güncel
        // `revision` ile BİR KEZ daha denenir.
        if ($conflicts !== []) {
            $conflicts = $this->writeInventory(array_intersect_key($pending, $conflicts), $rejected);
        }

        return $this->batchResult(
            $batch->count(),
            $rejected + $conflicts,
            $batch->operations(),
            // Çakışma geçicidir: mutabakat satırı yeniden aday seçebilmeli.
            $conflicts === [] ? ErrorClass::VALIDATION : ErrorClass::CONFLICT,
        );
    }

    /**
     * @param  array<int, array{external_id: string, quantity: int}>  $pending
     * @param  array<int, string>  $rejected  kalıcı reddedilen kalemler (eklenir)
     * @return array<int, string> yeniden denenebilecek kalemler
     */
    private function writeInventory(array $pending, array &$rejected): array
    {
        if ($pending === []) {
            return [];
        }

        $items = $this->inventoryItems(array_map(
            static fn (array $entry): string => (string) self::split($entry['external_id'])[0],
            $pending,
        ));

        $sent = [];
        $body = [];

        foreach ($pending as $index => $entry) {
            $item = $items[$entry['external_id']] ?? null;

            if ($item === null || ! isset($item['id'], $item['revision'])) {
                $rejected[$index] = 'Bu varyantın Wix\'te varsayılan konumda stok kaydı yok.';
            } elseif (self::trackedQuantity($item) === null) {
                $rejected[$index] = 'Bu üründe Wix stok takibi kapalı. Wix\'te "Track inventory" seçeneğini aç, sonra yeniden dene.';
            } elseif (self::trackedQuantity($item) !== $entry['quantity']) {
                $sent[] = $index;
                $body[] = ['inventoryItem' => [
                    'id' => (string) $item['id'],
                    'revision' => (string) $item['revision'],
                    'quantity' => $entry['quantity'],
                ]];
            }
        }

        if ($body === []) {
            return [];
        }

        $response = $this->post('/stores/v3/bulk/inventory-items/update', [
            'inventoryItems' => $body,
            'reason' => 'MANUAL',
            'returnEntity' => false,
        ]);

        // Sonuç KİMLİKLE eşlenir; yanıtta bulunmayan kalem başarılı SAYILMAZ.
        $results = [];

        foreach (self::rows($response['results'] ?? null) as $result) {
            $results[(string) ($result['itemMetadata']['id'] ?? '')] = $result['itemMetadata'];
        }

        $retry = [];

        foreach ($sent as $position => $index) {
            $meta = $results[$body[$position]['inventoryItem']['id']] ?? null;

            if (($meta['success'] ?? null) === true) {
                continue;
            }

            $code = (string) ($meta['error']['code'] ?? '');
            $reason = 'Wix stoğu kabul etmedi: '.(trim($code.' '.($meta['error']['description'] ?? '')) ?: 'sonuç dönmedi');

            if (in_array($code, ['REQUESTED_QUANTITY_MUST_BE_NON_NEGATIVE_DECREASING', 'PRE_ORDER_VALIDATION'], true)) {
                $rejected[$index] = $reason;
            } else {
                $retry[$index] = $reason;
            }
        }

        return $retry;
    }

    public function maxInventoryBatchSize(): int
    {
        return self::MAX_INVENTORY_BATCH;
    }

    /** @param list<Listing> $listings */
    public function fetchInventory(array $listings): RemoteInventorySnapshot
    {
        $wanted = self::listingIds($listings);
        $items = $this->inventoryItems(array_map(static fn (string $id): string => (string) self::split($id)[0], $wanted));
        $quantities = [];

        foreach ($wanted as $id) {
            $quantity = self::trackedQuantity($items[$id] ?? null);

            // Takipsiz ürün 0 OKUNMAZ.
            if ($quantity !== null) {
                $quantities[$id] = $quantity;
            }
        }

        return new RemoteInventorySnapshot($quantities, new DateTimeImmutable);
    }

    /**
     * Ürünlerin VARSAYILAN konumdaki stok kalemleri.
     *
     * @param  array<array-key, string>  $productIds
     * @return array<string, array<string, mixed>> `{productId}:{variantId}` → stok kalemi
     */
    private function inventoryItems(array $productIds): array
    {
        $productIds = array_values(array_unique($productIds));
        $location = $productIds === [] ? null : $this->defaultLocation();

        if ($location === null) {
            return [];
        }

        $items = [];
        $cursor = null;

        do {
            // İmleçli istekte süzgeç gönderilmez; imleç onu taşır.
            $body = $this->post('/stores/v3/inventory-items/query', ['query' => $cursor !== null
                ? ['cursorPaging' => ['limit' => self::INVENTORY_PAGE_SIZE, 'cursor' => $cursor]]
                : [
                    'filter' => ['productId' => ['$in' => $productIds], 'locationId' => ['$eq' => $location]],
                    'cursorPaging' => ['limit' => self::INVENTORY_PAGE_SIZE],
                ],
            ]);

            foreach (self::rows($body['inventoryItems'] ?? null) as $item) {
                if (($item['locationId'] ?? null) === $location) {
                    $items[($item['productId'] ?? '').':'.($item['variantId'] ?? '')] = $item;
                }
            }

            $cursor = self::nextCursor($body['pagingMetadata'] ?? null);
        } while ($cursor !== null);

        return $items;
    }

    private function defaultLocation(): ?string
    {
        if ($this->defaultLocation !== null) {
            return $this->defaultLocation;
        }

        $body = $this->post('/stores/v3/locations/query', ['query' => [
            'filter' => ['defaultLocation' => ['$eq' => true]],
            'cursorPaging' => ['limit' => 100],
        ]]);

        foreach (self::rows($body['storesLocations'] ?? null) as $location) {
            if (($location['defaultLocation'] ?? false) === true && ($location['id'] ?? '') !== '') {
                return $this->defaultLocation = (string) $location['id'];
            }
        }

        return null;
    }

    /** @param array<string, mixed>|null $item */
    private static function trackedQuantity(?array $item): ?int
    {
        return ($item['trackQuantity'] ?? null) === true && is_numeric($item['quantity'] ?? null)
            ? (int) $item['quantity']
            : null;
    }

    // ----------------------------------------------------------------- fiyat

    /**
     * MUTLAK fiyat — ürün başına oku, fiyatı işle, TAMAMINI geri yaz
     * (gerekçe `WixPriceMerger`).
     */
    public function pushPrices(PricePushBatch $batch): AdapterResult
    {
        $rejected = [];
        $groups = [];

        foreach ($batch->items as $index => $item) {
            $ids = self::split((string) $item['external_id']);

            if ($ids === null) {
                $rejected[$index] = 'Wix ürün kimliği geçersiz; ürünü kanaldan yeniden içe aktar.';

                continue;
            }

            $compareAt = $item['compare_at_price'] ?? null;
            $groups[$ids[0]][$index] = [
                'variant' => $ids[1],
                'price' => self::money($item['price']),
                'compare_at' => is_numeric($compareAt) ? self::money($compareAt) : null,
            ];
        }

        foreach ($groups as $productId => $entries) {
            $rejected += $this->writePrices((string) $productId, $entries);
        }

        return $this->batchResult(count($batch->items), $rejected, $batch->operations(), ErrorClass::VALIDATION);
    }

    /**
     * @param  array<int, array{variant: string, price: string, compare_at: ?string}>  $entries
     * @return array<int, string> reddedilen kalemler
     */
    private function writePrices(string $productId, array $entries): array
    {
        $rejected = [];

        try {
            $product = $this->product($productId);
            $currency = strtoupper((string) ($product['currency'] ?? ''));

            if ($currency === '' || $currency !== $this->channelCurrency()) {
                return array_fill_keys(array_keys($entries), 'Wix ürününün para birimi ('.($currency ?: 'bilinmiyor').') bağlantıdakiyle aynı değil; fiyat yazılmadı.');
            }

            $variants = array_column(WixPriceMerger::variants($product), null, 'id');
            $prices = [];

            foreach ($entries as $index => $entry) {
                $variant = $variants[$entry['variant']] ?? null;
                $price = ['price' => $entry['price'], 'compare_at' => $entry['compare_at']];
                $violation = $variant === null
                    ? 'Varyant Wix\'te bulunamadı; ürünü kanaldan yeniden içe aktar.'
                    : WixPriceMerger::violation($variant, $price);

                if ($violation !== null) {
                    $rejected[$index] = $violation;
                } else {
                    $prices[$entry['variant']] = $price;
                }
            }

            if ($prices !== []) {
                $this->json($this->api('PATCH', '/stores/v3/products/'.$productId, [
                    'product' => WixPriceMerger::merge($product, $prices),
                ]));
            }
        } catch (RequestException $e) {
            $status = $e->response->status();
            $code = (string) ($e->response->json('details.applicationError.code') ?? '');

            // Maliyet okunamazsa geri yazılamaz ve SİLİNİRDİ; yazma durur.
            if ($code === 'NO_PERMISSION_TO_READ_MERCHANT_DATA') {
                return $rejected + array_fill_keys(array_keys($entries), 'API anahtarının maliyet okuma izni yok. Bu izin olmadan fiyat yazmak Wix\'teki maliyetleri silerdi. Anahtara Wix Stores yönetici okuma iznini ekle.');
            }

            // `revision` çakışması (409) yükselir: iş baştan okuyup yeniden dener.
            // "Zaten var" çakışması ise yeniden denemeyle düzelmez.
            $permanent = in_array($status, [400, 404, 422, 428], true) || ($status === 409 && str_contains($code, 'ALREADY_EXIST'));

            if (! $permanent) {
                throw $e;
            }

            $reason = "Wix fiyatı kabul etmedi ({$status}): ".($code !== '' ? $code : mb_substr($e->response->body(), 0, 200));

            return $rejected + array_fill_keys(array_keys($entries), $reason);
        }

        return $rejected;
    }

    public function maxPriceBatchSize(): int
    {
        return self::MAX_PRICE_BATCH;
    }

    /** @param list<Listing> $listings */
    public function fetchPrices(array $listings): RemotePriceSnapshot
    {
        $wanted = array_flip(self::listingIds($listings));
        $products = array_values(array_unique(array_map(
            static fn (string $id): string => (string) self::split($id)[0],
            array_keys($wanted),
        )));

        $prices = [];
        $cursor = null;

        if ($products === []) {
            return new RemotePriceSnapshot([], new DateTimeImmutable);
        }

        do {
            $body = $this->queryVariants($cursor !== null
                ? ['cursorPaging' => ['limit' => 1000, 'cursor' => $cursor]]
                : ['filter' => ['productData.productId' => ['$in' => $products]], 'cursorPaging' => ['limit' => 1000]]);

            foreach (self::rows($body['variants'] ?? null) as $variant) {
                $id = ($variant['productData']['productId'] ?? '').':'.($variant['variantId'] ?? '');
                $price = WixPriceMerger::amount($variant, 'actualPrice');

                if (isset($wanted[$id]) && $price !== null) {
                    $prices[$id] = self::money($price);
                }
            }

            $cursor = self::nextCursor($body['pagingMetadata'] ?? null);
        } while ($cursor !== null);

        return new RemotePriceSnapshot($prices, new DateTimeImmutable);
    }

    // --------------------------------------------------------------- sipariş

    /**
     * `updatedDate` penceresi — iptal, ödeme ve iade sonradan gelir.
     *
     * BAĞLANTIDAN ÖNCE VERİLMİŞ sipariş atlanır: o satış içe aktarılan açılış
     * stoğundadır. Eski sipariş kargolanınca bu pencereye girer ve atlanmasaydı
     * aynı satış ikinci kez düşülürdü.
     */
    public function fetchOrders(CarbonInterface $since, ?string $cursor = null): OrderPage
    {
        $body = $this->searchOrders($cursor !== null
            ? ['cursorPaging' => ['limit' => self::ORDER_PAGE_SIZE, 'cursor' => $cursor]]
            : [
                'filter' => ['updatedDate' => ['$gte' => $since->copy()->utc()->format('Y-m-d\TH:i:s.v\Z')]],
                'sort' => [['fieldName' => 'updatedDate', 'order' => 'ASC']],
                'cursorPaging' => ['limit' => self::ORDER_PAGE_SIZE],
            ]);

        $connectedAt = $this->connection->connected_at?->toDateTimeImmutable();
        $records = [];

        foreach (self::rows($body['orders'] ?? null) as $order) {
            $placedAt = WixOrderNormalizer::placedAt($order);

            if ($connectedAt !== null && $placedAt !== null && $placedAt < $connectedAt) {
                continue;
            }

            array_push($records, ...WixOrderNormalizer::records($order));
        }

        $next = self::nextCursor($body['metadata'] ?? null);

        return new OrderPage(orders: $records, nextCursor: $next, hasMore: $next !== null);
    }

    /** @param array<string, mixed> $order */
    public function pollingEventIdFor(array $order): ?string
    {
        return WixOrderNormalizer::eventId($order);
    }

    public function parseOrderEvent(InboxMessage $message): ?NormalizedOrderEvent
    {
        /** @var array<string, mixed> $payload */
        $payload = is_array($message->payload) ? $message->payload : [];

        $ids = array_values(array_filter(array_map(
            WixOrderNormalizer::listingId(...),
            self::rows($payload['lineItems'] ?? null),
        )));

        return WixOrderNormalizer::normalize($payload, $message->external_event_id, $this->linkedSkus($ids));
    }

    /**
     * @param  list<string>  $externalIds
     * @return array<string, string> listing kimliği → bizdeki SKU
     */
    private function linkedSkus(array $externalIds): array
    {
        if ($externalIds === []) {
            return [];
        }

        return TenantContext::runAsSystem(fn (): array => Listing::query()
            ->where('channel_connection_id', $this->connection->id)
            ->whereIn('external_id', $externalIds)
            ->with('variant:id,sku')
            ->get()
            ->filter(static fn (Listing $listing): bool => $listing->variant !== null)
            ->mapWithKeys(static fn (Listing $listing): array => [(string) $listing->external_id => (string) $listing->variant->sku])
            ->all());
    }

    /** Wix'te siparişi üstlenme adımı yok. */
    public function acknowledgeOrder(Order $order): AdapterResult
    {
        return AdapterResult::success(['acknowledged' => true]);
    }

    // ----------------------------------------------------------------- kargo

    /** Siparişin KALAN adetlerini tek gönderi olarak bildirir. */
    public function pushFulfillment(Fulfillment $fulfillment): AdapterResult
    {
        $orderId = (string) ($fulfillment->order?->external_id ?? '');

        if ($orderId === '') {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Kargo bildirimi için siparişin Wix kimliği yok.');
        }

        $tracking = trim((string) $fulfillment->tracking_number);

        try {
            $order = $this->get('/ecom/v1/orders/'.rawurlencode($orderId))['order'] ?? [];

            if (($order['status'] ?? null) !== 'APPROVED') {
                return AdapterResult::failure(ErrorClass::VALIDATION, 'Wix yalnız onaylı siparişe kargo bilgisi kabul eder.');
            }

            // Elle "gönderildi" işaretlenen siparişin gönderi kaydı olmaz;
            // bu yüzden siparişin kendi durumu esas alınır.
            if (($order['fulfillmentStatus'] ?? null) === 'FULFILLED') {
                return AdapterResult::success(['already_fulfilled' => true]);
            }

            $existing = $this->get('/ecom/v1/fulfillments/orders/'.rawurlencode($orderId))['orderWithFulfillments']['fulfillments'] ?? [];
            $shipped = [];

            foreach (self::rows($existing) as $package) {
                if ($tracking !== '' && self::trackingKey((string) ($package['trackingInfo']['trackingNumber'] ?? '')) === self::trackingKey($tracking)) {
                    return AdapterResult::success(['external_id' => (string) ($package['id'] ?? $tracking), 'already_shipped' => true]);
                }

                foreach (self::rows($package['lineItems'] ?? null) as $line) {
                    $id = (string) ($line['id'] ?? '');
                    $shipped[$id] = ($shipped[$id] ?? 0) + (int) ($line['quantity'] ?? 0);
                }
            }

            $lines = [];

            foreach (self::rows($order['lineItems'] ?? null) as $line) {
                $id = (string) ($line['id'] ?? '');
                $remaining = (int) ($line['quantity'] ?? 0) - ($shipped[$id] ?? 0);

                if ($id !== '' && $remaining > 0) {
                    $lines[] = ['id' => $id, 'quantity' => $remaining];
                }
            }

            if ($lines === []) {
                return AdapterResult::success(['already_fulfilled' => true]);
            }

            $created = $this->post('/ecom/v1/fulfillments/orders/'.rawurlencode($orderId).'/create-fulfillment', ['fulfillment' => array_filter([
                'lineItems' => $lines,
                // Takip numarası ile firma birlikte zorunludur.
                'trackingInfo' => $tracking === '' ? null : [
                    'trackingNumber' => $tracking,
                    'shippingProvider' => self::carrierCode((string) $fulfillment->carrier),
                ],
            ])]);
        } catch (RequestException $e) {
            $code = (string) ($e->response->json('details.applicationError.code') ?? '');

            if ($e->response->status() === 409 && $code === 'TRACKING_NUMBER_ALREADY_EXISTS') {
                return AdapterResult::success(['external_id' => $tracking, 'already_shipped' => true]);
            }

            // Kargo izni eksikse bağlantının tamamı kapatılmaz.
            if ($e->response->status() === 403) {
                return AdapterResult::failure(ErrorClass::VALIDATION, 'API anahtarının sipariş yönetme izni yok; Wix kargo bilgisini kabul etmedi.');
            }

            throw $e;
        }

        return AdapterResult::success(array_filter(['external_id' => (string) ($created['fulfillmentId'] ?? '')]));
    }

    /** @return array<string, string> */
    public function fetchCarriers(): array
    {
        return self::CARRIERS;
    }

    /** Listede olmayan firma ADIYLA gider; Wix serbest ad kabul eder. */
    private static function carrierCode(string $carrier): string
    {
        $carrier = trim($carrier);

        foreach (self::CARRIERS as $code => $name) {
            if (strcasecmp($carrier, $code) === 0 || strcasecmp($carrier, $name) === 0) {
                return $code;
            }
        }

        return $carrier !== '' ? $carrier : 'Other';
    }

    private static function trackingKey(string $tracking): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', $tracking));
    }

    // ------------------------------------------------------------------- iç

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function queryVariants(array $query): array
    {
        return $this->post('/stores/v3/products/query-variants', ['fields' => ['CURRENCY'], 'query' => $query]);
    }

    /**
     * @param  array<string, mixed>  $search
     * @return array<string, mixed>
     */
    private function searchOrders(array $search): array
    {
        return $this->post('/ecom/v1/orders/search', ['search' => $search]);
    }

    /** @return array<string, mixed> */
    private function product(string $productId): array
    {
        // `fields` tekrarlı parametredir; PHP'nin `fields[0]=` biçimi tanınmaz.
        $fields = implode('&', array_map(static fn (string $field): string => 'fields='.$field, self::PRODUCT_FIELDS));
        $product = $this->get("/stores/v3/products/{$productId}?{$fields}")['product'] ?? null;

        if (! is_array($product)) {
            throw new RuntimeException('Wix ürünü beklenen biçimde döndürmedi.');
        }

        return $product;
    }

    /** @return array<string, mixed> */
    private function get(string $path): array
    {
        return $this->json($this->api('GET', $path));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function post(string $path, array $body): array
    {
        return $this->json($this->api('POST', $path, $body));
    }

    /** @param array<string, mixed>|null $body */
    private function api(string $method, string $path, ?array $body = null): Response
    {
        $key = trim((string) ($this->readSecrets()[self::API_KEY_SECRET] ?? ''));
        $site = trim((string) ($this->connection->settings[self::SITE_ID_KEY] ?? ''));

        if ($key === '' || $site === '') {
            throw new RuntimeException('Wix API anahtarı ya da site kimliği kayıtlı değil. Bağlantıyı yeniden kur.');
        }

        return $this->client->request($method, self::BASE_URL.$path, body: $body, headers: [
            'Authorization' => $key,
            'wix-site-id' => $site,
        ])->throw();
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $body = json_decode($response->body(), true);

        if (! is_array($body)) {
            throw new RuntimeException('Wix beklenmeyen yanıt döndü: '.mb_substr(trim($response->body()), 0, 120));
        }

        return $body;
    }

    /**
     * @param  array<int, string>  $rejected
     * @param  list<mixed>  $operations
     */
    private function batchResult(int $total, array $rejected, array $operations, ErrorClass $class): AdapterResult
    {
        if ($rejected === []) {
            return AdapterResult::success(['pushed' => $total]);
        }

        $failed = [];

        foreach ($rejected as $index => $reason) {
            $operation = $operations[$index] ?? null;

            // Operasyonu bilinmeyen ret sessizce başarı sayılmaz.
            if (! is_object($operation) || ! isset($operation->id)) {
                return AdapterResult::failure($class, $reason);
            }

            $failed[(string) $operation->id] = $reason;
        }

        return AdapterResult::partial($failed, ['pushed' => $total - count($failed)], $class);
    }

    /**
     * `{productId}:{variantId}` — biçim tutmuyorsa null; kimlik adrese girer.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function split(string $externalId): ?array
    {
        return preg_match('/^([0-9a-f-]{1,36}):([0-9a-f-]{36})$/i', $externalId, $match) === 1
            ? [$match[1], $match[2]]
            : null;
    }

    /**
     * @param  list<Listing>  $listings
     * @return list<string>
     */
    private static function listingIds(array $listings): array
    {
        return array_values(array_filter(
            array_map(static fn (Listing $listing): string => (string) ($listing->external_id ?? ''), $listings),
            static fn (string $id): bool => self::split($id) !== null,
        ));
    }

    private static function nextCursor(mixed $paging): ?string
    {
        $next = is_array($paging) ? ($paging['cursors']['next'] ?? null) : null;

        return is_string($next) && $next !== '' && ($paging['hasNext'] ?? false) === true ? $next : null;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private static function money(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    /** @return array<string, mixed> */
    private function readSecrets(): array
    {
        try {
            return TenantContext::runAsSystem(fn (): array => app(CredentialVault::class)->read($this->connection));
        } catch (Throwable) {
            return [];
        }
    }
}
