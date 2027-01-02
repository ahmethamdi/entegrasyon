<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Temu;

use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Contracts\AdapterResult;
use App\Domain\Channels\Contracts\ChannelAdapter;
use App\Domain\Channels\Contracts\DeclaresChannelCurrency;
use App\Domain\Channels\Contracts\DeclaresRequestQuota;
use App\Domain\Channels\Contracts\GuardsAmbiguousCreate;
use App\Domain\Channels\Contracts\HealthResult;
use App\Domain\Channels\Contracts\MapsOrderState;
use App\Domain\Channels\Contracts\RateLimitProfile;
use App\Domain\Channels\Contracts\SupportsApprovalWorkflow;
use App\Domain\Channels\Contracts\SupportsCatalog;
use App\Domain\Channels\Contracts\SupportsCatalogImport;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Contracts\SupportsInventory;
use App\Domain\Channels\Contracts\SupportsOrders;
use App\Domain\Channels\Contracts\SupportsPricing;
use App\Domain\Channels\Exceptions\ListingNotPublishable;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Channels\Support\MapsOrderStateFromTable;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Enums\PublishReason;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Support\ApprovalStatusBatch;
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
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Temu adaptörü — yerel satıcı (Local) mağazaları, AB uç noktası.
 *
 * Belge ve kaynaklar: `docs/TEMU-API-NOTLARI.md`. Gerçek hesapla denenmedi;
 * kanal seeder'da KAPALI doğar.
 *
 * TEK UÇ NOKTA: her istek `/openapi/router`'a POST edilir, işlem `type`
 * alanındadır. Hata da HTTP 200 ile gelir; `success` okunmadan hiçbir yanıt
 * başarı sayılmaz.
 *
 * İKİ SEVİYELİ KİMLİK: `external_id` = skuId, `external_parent_id` = goodsId.
 * Stok ve fiyat yazmak ikisini birden ister.
 *
 * YAZILMAYANLAR:
 *  - Taksonomi: V3 ürün açma kategori adını alıp eşleştirmeyi kendisi yapar.
 *  - Webhook: uygulama ve satıcı aboneliği ayrıca onay ister; sipariş
 *    yoklamayla gelir.
 *  - Var olan Temu ürününe yeni varyant ekleme.
 */
final class TemuAdapter implements ChannelAdapter, DeclaresChannelCurrency, GuardsAmbiguousCreate, MapsOrderState, SupportsApprovalWorkflow, SupportsCatalog, SupportsCatalogImport, SupportsFulfillment, SupportsInventory, SupportsOrders, SupportsPricing
{
    use DeclaresRequestQuota;
    use MapsOrderStateFromTable;

    public const APP_KEY_SECRET = 'temu_app_key';

    public const APP_SECRET_SECRET = 'temu_app_secret';

    /** `access_token` adı KULLANILMAZ: istemci onu Bearer başlığı yapardı. */
    public const TOKEN_SECRET = 'temu_access_token';

    public const COUNTRY_KEY = 'temu_country';

    public const MALL_ID_KEY = 'temu_mall_id';

    /** `bg.open.accesstoken.info.get` · mallType. */
    private const LOCAL_MALL = 100;

    /** Bunlardan biri yetkisizse ürünün temel işi çalışmaz. */
    private const REQUIRED_SCOPES = [
        'bg.local.goods.sku.list.query',
        'bg.local.goods.stock.edit',
        'bg.order.list.v2.get',
        'bg.order.amount.query',
        'bg.aftersales.parentaftersales.list.get',
        'temu.aftersales.parentaftersales.detail.get',
    ];

    private const PAGE_SIZE = 100;

    private const RETURN_PAGE_SIZE = 200;

    private const MAX_STOCK = 1_000_000;

    /**
     * Sipariş penceresi her turda en az bu kadar geriye bakar: tutarı hazır
     * olmadığı için ertelenen sipariş sonraki turda yeniden görülsün.
     */
    private const ORDER_LOOKBACK_SECONDS = 7200;

    /** Tutar bu süreden sonra hâlâ yoksa sipariş tutarsız alınır; stok bekletilmez. */
    private const AMOUNT_GRACE_SECONDS = 1800;

    /** Ürün açma isteği bu süre boyunca aynı ürün için yinelenmez. */
    private const CREATE_LOCK_SECONDS = 600;

    /** Bu süreden uzun taslakta kalan ürün kendiliğinden ilerlemiyor demektir. */
    private const DRAFT_GRACE_SECONDS = 1800;

    private const STATUS_WORDS = [
        1 => 'Pending',
        2 => 'Unshipped',
        3 => 'Canceled',
        4 => 'Shipped',
        41 => 'PartiallyShipped',
        5 => 'Delivered',
        51 => 'PartiallyDelivered',
    ];

    private const ORDER_STATE_MAP = [
        'unshipped' => 'awaiting_shipment',
        // Kalan kalemler hâlâ kargo bekler.
        'partiallyshipped' => 'awaiting_shipment',
        'shipped' => 'shipped',
        'partiallydelivered' => 'shipped',
        'delivered' => 'delivered',
        'canceled' => 'cancelled',
    ];

    /** Temu ürünü satıcıdan bir şey bekliyor ya da reddetti. */
    private const REJECTED_REASONS = [
        'BLOCK' => 'Temu ürünü engelledi. Sebebi Temu Seller Center\'da ürün ayrıntısında yazar.',
        'PRICING_FAILURE' => 'Temu fiyatı kabul etmedi. Fiyatı düşürüp yeniden gönder ya da Seller Center\'dan itiraz et.',
        'PRICING_REQUIRED' => 'Temu bu ürün için fiyat girmeni bekliyor.',
        'PRODUCT_TO_BE_COMPLETE' => 'Temu ek ürün bilgisi istiyor. Eksik alanları Seller Center\'da tamamla; onaylanınca durum burada kendiliğinden güncellenir.',
        'PRODUCT_TO_BE_COMPLETED' => 'Temu ek ürün bilgisi istiyor. Eksik alanları Seller Center\'da tamamla; onaylanınca durum burada kendiliğinden güncellenir.',
        'DELETED_BY_MERCHANT' => 'Ürün Temu Seller Center\'da silinmiş.',
        'DELETE_PRICE_TERMINATION' => 'Temu fiyat anlaşması sona erdiği için ürünü sildi.',
    ];

    /** @var array<string, true> */
    private array $createdThisRun = [];

    /** @var array<string, int> */
    private array $cancelledThisRun = [];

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
        return TemuCountry::currency($this->country());
    }

    public function healthCheck(): HealthResult
    {
        if ($this->channelCurrency() === null) {
            return HealthResult::unhealthy('Mağaza ülkesi eksik ya da desteklenmiyor. Ülke kodunu gir (örneğin TR).');
        }

        $startedAt = hrtime(true);

        try {
            $token = $this->call('bg.open.accesstoken.info.get');
        } catch (Throwable $e) {
            return HealthResult::unhealthy($e->getMessage());
        }

        $mallId = trim((string) ($token['mallId'] ?? ''));
        $expected = trim((string) ($this->setting(self::MALL_ID_KEY) ?? ''));

        if ((int) ($token['mallType'] ?? 0) !== self::LOCAL_MALL) {
            return HealthResult::unhealthy('Bu token yerel satıcı (Local) mağazasına ait değil. 34Pazar yalnız yerel satıcı mağazalarını destekler.');
        }

        if ($mallId === '' || $mallId !== $expected) {
            return HealthResult::unhealthy("Girdiğin mağaza numarası ({$expected}) token'ın mağazasıyla uyuşmuyor. Token {$mallId} numaralı mağazaya ait.");
        }

        if ((int) ($token['regionId'] ?? 0) !== TemuCountry::regionId($this->country())) {
            return HealthResult::unhealthy('Seçtiğin ülke bu mağazanın ülkesiyle aynı değil. Yanlış ülke fiyatları yanlış para biriminde gönderir.');
        }

        if ((int) ($token['expiredTime'] ?? 0) <= now()->getTimestamp()) {
            return HealthResult::unhealthy('Temu erişim token\'ının süresi dolmuş. Seller Center\'da uygulamayı yeniden yetkilendirip yeni token\'ı gir.');
        }

        $missing = array_diff(self::REQUIRED_SCOPES, array_map('strval', (array) ($token['apiScopeList'] ?? [])));

        if ($missing !== []) {
            return HealthResult::unhealthy('Token\'da şu API izinleri eksik: '.implode(', ', $missing).'. Temu uygulamana bu izinleri ekletip yeniden yetkilendir.');
        }

        return HealthResult::healthy((int) round((hrtime(true) - $startedAt) / 1_000_000));
    }

    public function rateLimitProfile(): RateLimitProfile
    {
        $profile = $this->connection->channelType?->rate_limit_profile;

        return is_array($profile) && $profile !== []
            ? RateLimitProfile::fromArray($profile)
            : new RateLimitProfile(requestsPerSecond: 5, burstCapacity: 10, maxConcurrent: 2);
    }

    public function classifyError(Throwable $e): ErrorClass
    {
        if ($e instanceof TemuApiError) {
            return $e->errorClass();
        }

        if ($e instanceof ListingNotPublishable) {
            return ErrorClass::VALIDATION;
        }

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

    /** Webhook bu sürümde alınmaz; `true` imzasız sipariş enjeksiyonuna kapı açardı. */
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
        return 'unknown';
    }

    // ─── Ürün içe aktarma ────────────────────────────────────────────────

    public function fetchProductPage(?string $cursor = null): RemoteProductPage
    {
        $page = max(1, (int) $cursor);

        $result = $this->call('bg.local.goods.sku.list.query', [
            'pageNo' => $page,
            'pageSize' => self::PAGE_SIZE,
            // Aktif + pasif. Taslak, eksik ve silinmiş ürünün stoğu yönetilemez.
            'skuSearchType' => 1,
        ]);

        $rows = self::rows($result['skuList'] ?? null);
        $hasMore = $rows !== [] && $page * self::PAGE_SIZE < (int) ($result['total'] ?? 0);

        return new RemoteProductPage(
            products: array_map(fn (array $row): RemoteProduct => $this->toRemoteProduct($row), $rows),
            nextCursor: $hasMore ? (string) ($page + 1) : null,
            hasMore: $hasMore,
        );
    }

    public function maxImportPages(): int
    {
        return 500;
    }

    /** @param array<string, mixed> $row */
    private function toRemoteProduct(array $row): RemoteProduct
    {
        $skuId = (string) ($row['skuId'] ?? '');
        $goodsId = (string) ($row['goodsId'] ?? '');
        $options = [];

        foreach (self::rows($row['specList'] ?? null) as $spec) {
            $name = trim((string) ($spec['parentSpecName'] ?? ''));
            $value = trim((string) ($spec['specName'] ?? ''));

            if ($name !== '' && $value !== '') {
                $options[$name] = $value;
            }
        }

        $image = trim((string) ($row['thumbUrl'] ?? ''));

        return new RemoteProduct(
            externalId: $skuId,
            // Boş SKU uydurulmaz; çekirdek satırı adıyla atlar ve raporlar.
            sku: trim((string) ($row['skuSn'] ?? '')),
            title: trim((string) ($row['goodsName'] ?? '')) ?: $skuId,
            price: $this->remotePrice($row),
            quantity: is_numeric($row['stock'] ?? null) ? (int) $row['stock'] : null,
            status: (int) ($row['status4VO'] ?? 0) === 2 ? 'active' : 'inactive',
            images: str_starts_with($image, 'https://') ? [$image] : [],
            raw: $row,
            listingIdentity: ['external_id' => $skuId, 'external_parent_id' => $goodsId],
            currency: $this->channelCurrency(),
            options: $options,
        );
    }

    /**
     * Başka para birimindeki fiyat YOK sayılır: kanonik fiyata yazılsaydı
     * yanlış birimde bütün kanallara yayılırdı.
     *
     * @param  array<string, mixed>  $row
     */
    private function remotePrice(array $row): ?string
    {
        $price = $row['price'] ?? null;
        $currency = strtoupper(trim((string) ($row['currency'] ?? '')));

        return is_numeric($price) && (float) $price > 0 && $currency === $this->channelCurrency()
            ? number_format((float) $price, 2, '.', '')
            : null;
    }

    // ─── Stok ve fiyat ───────────────────────────────────────────────────

    /** Ürün (goodsId) başına bir istek; hedef MUTLAK miktardır. */
    public function pushInventory(InventoryPushBatch $batch): AdapterResult
    {
        $operations = $batch->operations();
        $groups = [];
        $failed = [];

        foreach ($batch->items as $index => $item) {
            $operationId = $operations[$index]->id;

            if (! self::isId($item->externalId) || ! self::isId($item->externalParentId)) {
                $failed[$operationId] = 'Temu ürün numarası eksik. Ürünleri Temu\'dan yeniden içe aktar.';

                continue;
            }

            $groups[$item->externalParentId][$item->externalId] = [$operationId, min(self::MAX_STOCK, max(0, $item->quantity))];
        }

        foreach ($groups as $goodsId => $items) {
            try {
                $result = $this->call('bg.local.goods.stock.edit', [
                    'goodsId' => (int) $goodsId,
                    'stockType' => 0,
                    'skuStockTargetList' => array_map(
                        static fn (int|string $skuId): array => ['skuId' => (int) $skuId, 'stockTarget' => $items[$skuId][1]],
                        array_keys($items),
                    ),
                ]);
            } catch (TemuApiError $e) {
                $this->failGroupOrRethrow($e, $items, $failed);

                continue;
            }

            $confirmed = [];
            $reasons = [];

            foreach (self::rows($result['skuStockEditStatusInfoList'] ?? null) as $row) {
                $confirmed[(string) ($row['skuId'] ?? '')] = ($row['stockEditStatus'] ?? null) === true;
                $reasons[(string) ($row['skuId'] ?? '')] = trim((string) ($row['errorMsg'] ?? ''));
            }

            foreach ($items as $skuId => [$operationId]) {
                // Onaylanmayan kalem başarı sayılmaz: stok kanalda eski kalırdı.
                if (($confirmed[(string) $skuId] ?? false) !== true) {
                    $failed[$operationId] = 'Temu stoğu güncellemedi'.(($reasons[(string) $skuId] ?? '') !== '' ? ': '.$reasons[(string) $skuId] : '.');
                }
            }
        }

        return $failed === []
            ? AdapterResult::success(['goods' => count($groups)])
            : AdapterResult::partial($failed, ['goods' => count($groups)], ErrorClass::VALIDATION);
    }

    public function maxInventoryBatchSize(): int
    {
        return 50;
    }

    /** @param list<Listing> $listings */
    public function fetchInventory(array $listings): RemoteInventorySnapshot
    {
        $quantities = [];

        foreach ($this->remoteSkus($listings) as $skuId => $row) {
            if (is_numeric($row['stock'] ?? null)) {
                $quantities[$skuId] = (int) $row['stock'];
            }
        }

        return new RemoteInventorySnapshot($quantities, new DateTimeImmutable);
    }

    /**
     * Gönderilen fiyat satıcının TABAN fiyatıdır (Temu'nun satıcıya ödediği);
     * vitrindeki fiyatı Temu belirler.
     */
    public function pushPrices(PricePushBatch $batch): AdapterResult
    {
        $operations = $batch->operations();
        $parents = TenantContext::runAsSystem(fn (): array => Listing::query()
            ->where('channel_connection_id', $this->connection->id)
            ->whereIn('id', array_column($batch->items, 'listing_id'))
            ->pluck('external_parent_id', 'id')
            ->all());

        $groups = [];
        $failed = [];

        foreach ($batch->items as $index => $item) {
            $operationId = $operations[$index]->id;
            $skuId = (string) $item['external_id'];
            $goodsId = (string) ($parents[$item['listing_id']] ?? '');

            if (! self::isId($skuId) || ! self::isId($goodsId)) {
                $failed[$operationId] = 'Temu ürün numarası eksik. Ürünleri Temu\'dan yeniden içe aktar.';

                continue;
            }

            $groups[$goodsId][$skuId] = [$operationId, number_format((float) $item['price'], 2, '.', '')];
        }

        foreach ($groups as $goodsId => $items) {
            try {
                $result = $this->call('bg.local.goods.priceorder.change.sku.price', [
                    'goodsId' => (int) $goodsId,
                    'changeSkuPriceDTOList' => [[
                        'skuChangePriceBaseDTOList' => array_map(
                            fn (int|string $skuId): array => [
                                'skuId' => (int) $skuId,
                                'newSupplierPrice' => ['amount' => $items[$skuId][1], 'currency' => $this->channelCurrency()],
                            ],
                            array_keys($items),
                        ),
                    ]],
                ]);
            } catch (TemuApiError $e) {
                $this->failGroupOrRethrow($e, $items, $failed);

                continue;
            }

            $accepted = array_map('strval', (array) ($result['successSkuList'] ?? []));
            $reasons = (array) ($result['failedSkuReasonMap'] ?? []);

            foreach ($items as $skuId => [$operationId]) {
                if (! in_array((string) $skuId, $accepted, true)) {
                    $failed[$operationId] = 'Temu fiyatı kabul etmedi'.(isset($reasons[$skuId]) ? ': '.$reasons[$skuId] : '.');
                }
            }
        }

        return $failed === []
            ? AdapterResult::success(['goods' => count($groups)])
            : AdapterResult::partial($failed, ['goods' => count($groups)], ErrorClass::VALIDATION);
    }

    public function maxPriceBatchSize(): int
    {
        return 50;
    }

    /** @param list<Listing> $listings */
    public function fetchPrices(array $listings): RemotePriceSnapshot
    {
        $prices = [];

        foreach ($this->remoteSkus($listings) as $skuId => $row) {
            $price = $this->remotePrice($row);

            if ($price !== null) {
                $prices[$skuId] = $price;
            }
        }

        return new RemotePriceSnapshot($prices, new DateTimeImmutable);
    }

    /**
     * Kesin ret yalnız o ürünün kalemlerini düşürür; geçici ve kimlik
     * hatası bütün partiye aittir ve yükseltilir (hedef mutlak olduğundan
     * yeniden gönderim zararsızdır).
     *
     * @param  array<int|string, array{0: string, 1: mixed}>  $items
     * @param  array<string, string>  $failed
     */
    private function failGroupOrRethrow(TemuApiError $e, array $items, array &$failed): void
    {
        if ($e->errorClass() !== ErrorClass::VALIDATION) {
            throw $e;
        }

        foreach ($items as [$operationId]) {
            $failed[$operationId] = $e->getMessage();
        }
    }

    /**
     * @param  list<Listing>  $listings
     * @return array<string, array<string, mixed>> skuId → satır
     */
    private function remoteSkus(array $listings): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (Listing $listing): string => (string) $listing->external_id, $listings),
            self::isId(...),
        )));
        $out = [];

        foreach (array_chunk($ids, self::PAGE_SIZE) as $chunk) {
            $result = $this->call('bg.local.goods.sku.list.query', [
                'pageNo' => 1,
                'pageSize' => self::PAGE_SIZE,
                'skuIdList' => array_map('intval', $chunk),
            ]);

            foreach (self::rows($result['skuList'] ?? null) as $row) {
                $skuId = (string) ($row['skuId'] ?? '');

                if (in_array($skuId, $chunk, true)) {
                    $out[$skuId] = $row;
                }
            }
        }

        return $out;
    }

    // ─── Katalog ve onay ─────────────────────────────────────────────────

    /**
     * Ürünü BÜTÜN varyantlarıyla tek istekte açar (`temu.local.goods.v3.add`).
     *
     * Çekirdek varyant başına çağırır ama Temu'da bir ürünün varyantları tek
     * `externalGoodsId` altındadır ve o numara mağazada tekildir: ikinci
     * varyantın isteği reddedilirdi. İlk çağrı kardeşleri de gönderir ve
     * gönderdiği SKU'ları listing'e yazar; kardeşler o kaydı okuyup istek
     * atmadan aynı goodsId'yi alır.
     *
     * Yanıt yalnız goodsId taşır. `external_id` geçici olarak SKU'dur;
     * gerçek skuId'yi onay taraması yazar.
     */
    public function createListing(ListingPayload $payload): AdapterResult
    {
        $variant = $payload->listing->loadMissing('variant.product')->variant;
        $product = $variant?->product;

        if ($variant === null || $product === null) {
            throw new ListingNotPublishable('Ürün ya da varyant bulunamadı.', PublishReason::INVALID_VARIANT);
        }

        $sku = trim((string) $variant->sku);
        $siblings = $this->siblings($variant);
        $submitted = self::submittedWith($siblings, $sku);

        if ($submitted !== null) {
            return self::created($sku, $submitted, self::submittedSkus($submitted));
        }

        if (array_filter($siblings, static fn (Listing $l): bool => $l->external_parent_id !== null) !== []) {
            throw new ListingNotPublishable(
                "Bu ürün Temu'da zaten var; \"{$sku}\" varyantı sonradan eklenemiyor. Varyantı Temu Seller Center'da aynı ürüne ekle, sonra ürünleri içe aktar.",
                PublishReason::INVALID_VARIANT,
            );
        }

        $body = TemuProductBuilder::build($payload, $product, $siblings, (string) $this->channelCurrency());

        $lock = "temu:create:{$this->connection->id}:{$product->id}";

        if (! Cache::add($lock, true, self::CREATE_LOCK_SECONDS)) {
            return AdapterResult::failure(ErrorClass::RATE_LIMITED, 'Ürünün diğer varyantı Temu\'ya gönderiliyor; sonucu beklenecek.', 60);
        }

        try {
            $result = $this->call('temu.local.goods.v3.add', $body);
        } catch (TemuApiError $e) {
            // Temu cevap verdi ve ürünü açmadı. Zaman aşımında ve geçici
            // hatada kilit KALIR: istek işlenmiş olabilir.
            if ($e->errorClass() !== ErrorClass::SERVER_ERROR) {
                Cache::forget($lock);
            }

            throw $e;
        }

        $goodsId = (string) ($result['goodsId'] ?? '');

        if (! self::isId($goodsId)) {
            throw new RuntimeException('Temu ürün açma yanıtında ürün numarası yok.');
        }

        return AdapterResult::success([
            'external_id' => $sku,
            'external_parent_id' => $goodsId,
            'channel_metadata' => ['temu_submitted_skus' => array_column($body['skuList'], 'externalSkuId')],
        ]);
    }

    /** Yalnız ad, açıklama ve görseller; gönderilmeyen alanlar korunur. */
    public function updateListing(ListingPayload $payload): AdapterResult
    {
        $listing = $payload->listing->loadMissing('variant.product');
        $goodsId = (string) $listing->external_parent_id;

        if (! self::isId($goodsId)) {
            throw new ListingNotPublishable('Temu ürün numarası eksik. Ürünleri Temu\'dan yeniden içe aktar.', PublishReason::LISTING_SYNC_FAILED);
        }

        $basic = ['goodsName' => TemuProductBuilder::title($payload)];
        $images = TemuProductBuilder::images($listing);

        if ($images !== []) {
            $basic['goodsGallery'] = ['goodsCarouselImage' => $images];
        }

        $description = trim((string) $payload->description);

        $this->call('bg.local.goods.partial.update', [
            'goodsId' => (int) $goodsId,
            'goodsBasic' => $basic,
            ...($description === '' ? [] : ['goodsDesc' => mb_substr($description, 0, TemuProductBuilder::MAX_DESCRIPTION)]),
        ]);

        return AdapterResult::success(['external_id' => (string) $listing->external_id, 'external_parent_id' => $goodsId]);
    }

    /** Yalnız bu varyantı satıştan kaldırır; ürün silinmez. */
    public function delist(Listing $listing): AdapterResult
    {
        if (! self::isId((string) $listing->external_id) || ! self::isId((string) $listing->external_parent_id)) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Temu ürün numarası eksik; ürün satıştan kaldırılamadı.');
        }

        $result = $this->call('bg.local.goods.sale.status.set', [
            'goodsId' => (int) $listing->external_parent_id,
            'skuIdList' => [(int) $listing->external_id],
            'onsale' => 0,
            'operationType' => 2,
        ]);

        return ($result['success'] ?? true) === false
            ? AdapterResult::failure(ErrorClass::VALIDATION, 'Temu ürünü satıştan kaldırmadı.')
            : AdapterResult::success(['delisted' => true]);
    }

    public function findExistingListing(Variant $variant): ?RemoteListing
    {
        $sku = trim((string) $variant->sku);

        if ($sku === '') {
            return null;
        }

        // Az önce kardeşiyle birlikte kendimizin açtığı varyant "zaten var"
        // sayılmaz: inceleme sürerken güncelleme isteği reddedilirdi.
        if (self::submittedWith($this->siblings($variant), $sku) !== null) {
            return null;
        }

        foreach ($this->statusRows(['outSkuSnList' => [$sku]]) as $row) {
            if (trim((string) ($row['outSkuSn'] ?? '')) === $sku && ! str_starts_with(self::subStatus($row), 'DELETE')) {
                return self::toRemoteListing($row);
            }
        }

        return null;
    }

    public function fetchListing(Listing $listing): ?RemoteListing
    {
        if (! self::isId((string) $listing->external_parent_id)) {
            return null;
        }

        $row = self::rowFor($listing, $this->statusRows(['goodsIdList' => [(string) $listing->external_parent_id]]));

        return $row === null ? null : self::toRemoteListing($row);
    }

    /** @param list<Listing> $listings */
    public function fetchApprovalStatus(array $listings): ApprovalStatusBatch
    {
        $goodsIds = array_values(array_unique(array_filter(
            array_map(static fn (Listing $l): string => (string) $l->external_parent_id, $listings),
            self::isId(...),
        )));
        $rows = [];

        foreach (array_chunk($goodsIds, self::PAGE_SIZE) as $chunk) {
            array_push($rows, ...$this->statusRows(['goodsIdList' => $chunk]));
        }

        $out = [];

        foreach ($listings as $listing) {
            $row = self::rowFor($listing, $rows);
            $status = $row === null ? null : self::approvalOf($row, $listing);

            if ($row !== null && $status !== null) {
                $out[(string) $listing->external_id] = [...$status, 'external_id' => (string) $row['skuId']];
            }
        }

        return new ApprovalStatusBatch($out, new DateTimeImmutable);
    }

    /**
     * Tanınmayan ve süren durumlar null döner: karar uydurulmaz, satır bekler.
     *
     * @param  array<string, mixed>  $row
     * @return array{status: string, reason?: string}|null
     */
    private static function approvalOf(array $row, Listing $listing): ?array
    {
        $status = self::subStatus($row);

        return match (true) {
            // Stoğu biten ürün onaylıdır; reddedilmiş sayılsaydı stok hiç gönderilmezdi.
            str_starts_with($status, 'ACTIVE'), $status === 'OUT_OF_STOCK' => ['status' => 'approved'],
            $status === 'CLOSE' => ['status' => 'inactive'],
            isset(self::REJECTED_REASONS[$status]) => ['status' => 'rejected', 'reason' => self::REJECTED_REASONS[$status]],
            $status === 'DRAFT' && $listing->create_requested_at !== null
                && $listing->create_requested_at->getTimestamp() < now()->getTimestamp() - self::DRAFT_GRACE_SECONDS => ['status' => 'rejected', 'reason' => 'Temu ürünü taslakta bıraktı. Seller Center\'da eksik alanları tamamlayıp yayına al.'],
            default => null,
        };
    }

    /**
     * Aynı ürünün bu bağlantıdaki bütün listing'leri (kendisi dahil).
     *
     * @return list<Listing>
     */
    private function siblings(Variant $variant): array
    {
        return TenantContext::runAsSystem(fn (): array => Listing::query()
            ->where('tenant_id', $variant->tenant_id)
            ->where('channel_connection_id', $this->connection->id)
            ->whereHas('variant', fn ($q) => $q->where('product_id', $variant->product_id))
            ->with(['variant.product', 'variant.options.definition', 'variant.options.value'])
            ->orderBy('id')
            ->get()
            ->all());
    }

    /** @param list<Listing> $siblings */
    private static function submittedWith(array $siblings, string $sku): ?Listing
    {
        foreach ($siblings as $sibling) {
            if ($sibling->external_parent_id !== null && in_array($sku, self::submittedSkus($sibling), true)) {
                return $sibling;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function submittedSkus(Listing $listing): array
    {
        return array_values(array_map('strval', (array) ($listing->channel_metadata['temu_submitted_skus'] ?? [])));
    }

    /** @param list<string> $skus */
    private static function created(string $sku, Listing $sibling, array $skus): AdapterResult
    {
        return AdapterResult::success([
            'external_id' => $sku,
            'external_parent_id' => (string) $sibling->external_parent_id,
            'channel_metadata' => ['temu_submitted_skus' => $skus],
        ]);
    }

    /**
     * `temu.local.sku.list.retrieve` — bütün sayfalar.
     *
     * @param  array<string, mixed>  $filter
     * @return list<array<string, mixed>>
     */
    private function statusRows(array $filter): array
    {
        $rows = [];
        $token = null;

        do {
            $result = $this->call('temu.local.sku.list.retrieve', [
                ...$filter,
                'pageSize' => self::PAGE_SIZE,
                ...($token === null ? [] : ['pageToken' => $token]),
            ]);
            array_push($rows, ...self::rows($result['skuList'] ?? null));
            $next = $result['pagination']['nextToken'] ?? null;
            $next = is_string($next) && $next !== '' && $next !== $token ? $next : null;
            $token = $next;
        } while ($token !== null && count($rows) < 50 * self::PAGE_SIZE);

        return $rows;
    }

    /**
     * Ürün açılınca yalnız SKU bilinir, sonra skuId: ikisiyle de aranır ama
     * yalnız listing'in kendi goodsId'si içinde.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private static function rowFor(Listing $listing, array $rows): ?array
    {
        foreach ($rows as $row) {
            if ((string) ($row['goodsId'] ?? '') === (string) $listing->external_parent_id
                && self::isId((string) ($row['skuId'] ?? ''))
                && in_array((string) $listing->external_id, [(string) $row['skuId'], trim((string) ($row['outSkuSn'] ?? ''))], true)) {
                return $row;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $row */
    private static function toRemoteListing(array $row): RemoteListing
    {
        return new RemoteListing(
            externalId: (string) ($row['skuId'] ?? ''),
            title: isset($row['goodsName']) ? (string) $row['goodsName'] : null,
            quantity: is_numeric($row['stock'] ?? null) ? (int) $row['stock'] : null,
            status: self::subStatus($row) ?: null,
            raw: $row,
            observedAt: new DateTimeImmutable,
            parentExternalId: (string) ($row['goodsId'] ?? '') ?: null,
        );
    }

    /** @param array<string, mixed> $row */
    private static function subStatus(array $row): string
    {
        return strtoupper(trim((string) ($row['skuSubStatus'] ?? '')));
    }

    // ─── Siparişler ──────────────────────────────────────────────────────

    /**
     * Önce siparişler, sonra iadeler. İmleç `{o|r}:{başlangıç}:{bitiş}:{sayfa}`.
     *
     * SAYFALAR SONDAN BAŞA OKUNUR (1, N, N-1, …, 2, 1): tur sürerken
     * güncellenen sipariş pencereden çıkar ve arkasındakiler bir sıra öne
     * kayar. Baştan sona okunsaydı sayfa sınırındaki sipariş HİÇ görülmezdi;
     * bu sırada en fazla iki kez görülür ve tekilleştirme onu eler.
     */
    public function fetchOrders(CarbonInterface $since, ?string $cursor = null): OrderPage
    {
        if ($cursor !== null && preg_match('/^([or]):(\d+):(\d+):(\d+)$/', $cursor, $m) === 1) {
            [$kind, $from, $to, $page] = [$m[1], (int) $m[2], (int) $m[3], (int) $m[4]];
            $first = false;
        } else {
            $to = now()->getTimestamp();
            [$kind, $from, $page, $first] = ['o', min($since->getTimestamp(), $to - self::ORDER_LOOKBACK_SECONDS), 1, true];
        }

        // `:0` ilk sayfayı "yeni başlıyor" diye işaretler (iade turunun girişi).
        if ($page === 0) {
            [$page, $first] = [1, true];
        }

        [$records, $pages] = $kind === 'o'
            ? $this->orderPage($from, $to, $page)
            : $this->returnPage($from, $to, $page);

        $next = match (true) {
            $first && $pages > 1 => "{$kind}:{$from}:{$to}:{$pages}",
            ! $first && $page > 1 => "{$kind}:{$from}:{$to}:".($page - 1),
            $kind === 'o' => "r:{$from}:{$to}:0",
            default => null,
        };

        return new OrderPage(orders: $records, nextCursor: $next, hasMore: $next !== null);
    }

    /** @return array{0: list<array<string, mixed>>, 1: int} */
    private function orderPage(int $from, int $to, int $page): array
    {
        $result = $this->call('bg.order.list.v2.get', [
            'pageNumber' => $page,
            'pageSize' => self::PAGE_SIZE,
            'updateAtStart' => $from,
            'updateAtEnd' => $to,
            'sortby' => 'updateTime',
        ]);

        $records = [];

        foreach (self::rows($result['pageItems'] ?? null) as $item) {
            array_push($records, ...$this->orderRecords($item));
        }

        return [$records, (int) ceil((int) ($result['totalItemNum'] ?? 0) / self::PAGE_SIZE)];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<array<string, mixed>>
     */
    private function orderRecords(array $item): array
    {
        $parent = is_array($item['parentOrderMap'] ?? null) ? $item['parentOrderMap'] : [];
        $orderSn = trim((string) ($parent['parentOrderSn'] ?? ''));
        $status = (int) ($parent['parentOrderStatus'] ?? 0);
        $lines = self::sellerLines($item);

        // Bekleyen (1) sipariş kesinleşmemiştir: adet ve iptal değişebilir.
        // Kesinleşince güncellenme anı da değişir ve yeniden görülür.
        if ($orderSn === '' || $status === 1 || $lines === []) {
            return [];
        }

        $cancelled = [];

        foreach ($lines as $line) {
            $quantity = $status === 3 || $line['status'] === 3 ? $line['quantity'] : min($line['quantity'], $line['cancelled']);

            if ($quantity > 0) {
                $cancelled[$line['order_sn']] = $quantity;
            }
        }

        $allCancelled = array_sum($cancelled) >= array_sum(array_column($lines, 'quantity'));
        $isNew = ! $this->eventKnown("{$orderSn}:created") && ! isset($this->createdThisRun[$orderSn]);
        $updatedAt = (int) ($parent['updateTime'] ?? 0);
        $records = [];

        if ($isNew) {
            if ($allCancelled) {
                return [];
            }

            $amounts = $this->amounts($orderSn, $updatedAt);

            if ($amounts === null) {
                return [];
            }

            $this->createdThisRun[$orderSn] = true;
            $records[] = [
                '_kind' => 'created',
                'order_sn' => $orderSn,
                'status' => $status,
                'placed_at' => (int) ($parent['parentOrderTime'] ?? 0),
                'updated_at' => $updatedAt,
                // Tam adetle açılır; iptaller ayrı kayıtla düşülür ki sonraki
                // kısmi iptalin artışı doğru hesaplansın.
                'lines' => $lines,
                'amounts' => $amounts,
            ];
        }

        foreach ($cancelled as $lineSn => $total) {
            $new = $total - $this->knownCancelled($orderSn, (string) $lineSn);

            if ($new <= 0) {
                continue;
            }

            $this->cancelledThisRun["{$orderSn}:{$lineSn}"] = $total;
            $records[] = [
                '_kind' => 'cancelled',
                'order_sn' => $orderSn,
                'line_sn' => (string) $lineSn,
                'total' => $total,
                'quantity' => $new,
                'order_cancelled' => $allCancelled,
                'updated_at' => $updatedAt,
            ];
        }

        if (! $isNew) {
            $records[] = ['_kind' => 'updated', 'order_sn' => $orderSn, 'status' => $status, 'updated_at' => $updatedAt];
        }

        return $records;
    }

    /**
     * Satıcının kendi deposundan çıkacak kalemler. İş birliği deposundaki
     * (`fulfillByCooperativeWarehouse`) mal Temu'nun anlaşmalı deposundadır;
     * satıcının stoğundan düşülmez.
     *
     * @param  array<string, mixed>  $item
     * @return list<array{order_sn: string, goods_id: string, sku_id: string, sku: string, title: string, quantity: int, cancelled: int, status: int}>
     */
    private static function sellerLines(array $item): array
    {
        $lines = [];

        foreach (self::rows($item['orderList'] ?? null) as $row) {
            $lineSn = trim((string) ($row['orderSn'] ?? ''));
            $cancelled = max(0, (int) ($row['canceledQuantityBeforeShipment'] ?? 0));
            $quantity = (int) ($row['originalOrderQuantity'] ?? ((int) ($row['quantity'] ?? 0) + $cancelled));

            if ($lineSn === '' || $quantity <= 0 || ($row['fulfillmentType'] ?? null) === 'fulfillByCooperativeWarehouse') {
                continue;
            }

            $products = self::rows($row['productList'] ?? null);
            $spec = trim((string) ($row['spec'] ?? ''));
            $name = trim((string) ($row['originalGoodsName'] ?? '')) ?: trim((string) ($row['goodsName'] ?? ''));

            $lines[] = [
                'order_sn' => $lineSn,
                'goods_id' => (string) ($row['goodsId'] ?? ''),
                'sku_id' => (string) ($row['skuId'] ?? ''),
                // Birden çok ürün kodu taşıyan satır tek SKU'ya indirgenmez.
                'sku' => count($products) === 1 ? trim((string) ($products[0]['extCode'] ?? '')) : '',
                'title' => trim($name.($spec !== '' ? ' — '.$spec : '')) ?: $lineSn,
                'quantity' => $quantity,
                'cancelled' => $cancelled,
                'status' => (int) ($row['orderStatus'] ?? 0),
            ];
        }

        return $lines;
    }

    /**
     * Sipariş tutarları. Temu henüz hesaplamadıysa kısa süre beklenir (null:
     * sipariş bu turda alınmaz, sonraki tur yeniden görür); süre geçince
     * sipariş tutarsız alınır. Stok tutarın hazır olmasını sonsuza kadar
     * beklememeli ve tek sipariş bütün turu düşürmemeli.
     *
     * @return array<string, mixed>|null
     */
    private function amounts(string $orderSn, int $updatedAt): ?array
    {
        try {
            $result = $this->call('bg.order.amount.query', ['parentOrderSn' => $orderSn]);
        } catch (TemuApiError $e) {
            if ($e->errorCode !== TemuApiError::AMOUNT_NOT_READY) {
                throw $e;
            }

            if ($updatedAt > now()->getTimestamp() - self::AMOUNT_GRACE_SECONDS) {
                return null;
            }

            Log::warning('temu.order_amount_missing', ['connection' => $this->connection->id, 'order' => $orderSn]);

            return [];
        }

        $parent = is_array($result['parentOrderMap'] ?? null) ? $result['parentOrderMap'] : [];
        $lines = [];

        foreach (self::rows($result['orderList'] ?? null) as $row) {
            $lines[(string) ($row['orderSn'] ?? '')] = array_filter([
                'unit' => self::minor($row['unitRetailPriceVatIncl'] ?? null),
                'total' => self::minor($row['retailPriceTotalTaxIncl'] ?? null),
            ], static fn (?int $v): bool => $v !== null);
        }

        return array_filter([
            'currency' => strtoupper(trim((string) ($parent['retailPriceTotalTaxIncl']['currency'] ?? ''))) ?: null,
            'subtotal' => self::minor($parent['retailPriceTotalTaxIncl'] ?? null),
            'shipping' => self::minor($parent['shipAmountTotalTaxIncl'] ?? null),
            'total' => self::minor($parent['customerPaid'] ?? null),
            'lines' => $lines,
        ], static fn (mixed $v): bool => $v !== null);
    }

    /**
     * Yalnız FİZİKSEL iade: "iade + para" (2) ve paket satıcıya ulaşmış (3).
     * Para iadesinde mal müşteride kalır; stoğa eklenseydi olmayan ürün
     * satışa çıkardı.
     *
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function returnPage(int $from, int $to, int $page): array
    {
        $result = $this->call('bg.aftersales.parentaftersales.list.get', [
            'pageNo' => $page,
            'pageSize' => self::RETURN_PAGE_SIZE,
            'updateAtStart' => $from,
            'updateAtEnd' => $to,
        ]);

        $records = [];

        foreach (self::rows($result['data'] ?? null) as $row) {
            $orderSn = trim((string) ($row['parentOrderSn'] ?? ''));
            $returnSn = trim((string) ($row['parentAfterSalesSn'] ?? ''));

            if ($orderSn === '' || $returnSn === ''
                || (int) ($row['afterSalesType'] ?? 0) !== 2
                || (int) ($row['parentAfterSalesStatus'] ?? 0) !== 3
                || ! (isset($this->createdThisRun[$orderSn]) || $this->eventKnown("{$orderSn}:created"))
                || $this->eventKnown("{$orderSn}:return:{$returnSn}")) {
                continue;
            }

            $detail = $this->call('temu.aftersales.parentaftersales.detail.get', [
                'parentOrderSn' => $orderSn,
                'parentAfterSalesSn' => $returnSn,
            ]);

            $lines = [];

            foreach (self::rows($detail['afterSalesList'] ?? null) as $line) {
                $quantity = (int) ($line['applyAfterSalesGoodsNumber'] ?? 0);

                if ($quantity > 0 && trim((string) ($line['orderSn'] ?? '')) !== '') {
                    $lines[] = ['order_sn' => trim((string) $line['orderSn']), 'quantity' => $quantity];
                }
            }

            if ($lines !== []) {
                $records[] = [
                    '_kind' => 'returned',
                    'order_sn' => $orderSn,
                    'return_sn' => $returnSn,
                    'lines' => $lines,
                    'updated_at' => (int) ($row['updateAt'] ?? 0),
                ];
            }
        }

        return [$records, (int) ceil((int) ($result['total'] ?? 0) / self::RETURN_PAGE_SIZE)];
    }

    /**
     * Kısmi iptalin kimliği KÜMÜLATİF adedi taşır: aynı satırın ikinci kısmi
     * iptali yalnız satıra bağlı kimlikle yutulurdu.
     *
     * @param  array<string, mixed>  $order
     */
    public function pollingEventIdFor(array $order): ?string
    {
        $orderSn = trim((string) ($order['order_sn'] ?? ''));

        if ($orderSn === '') {
            return null;
        }

        return match ($order['_kind'] ?? null) {
            'created' => "{$orderSn}:created",
            'cancelled' => "{$orderSn}:cancel:{$order['line_sn']}:{$order['total']}",
            'returned' => "{$orderSn}:return:{$order['return_sn']}",
            'updated' => "{$orderSn}:status:{$order['status']}",
            default => null,
        };
    }

    public function parseOrderEvent(InboxMessage $message): ?NormalizedOrderEvent
    {
        /** @var array<string, mixed> $record */
        $record = is_array($message->payload) ? $message->payload : [];
        $orderSn = trim((string) ($record['order_sn'] ?? ''));
        $kind = $record['_kind'] ?? null;

        if ($orderSn === '' || ! in_array($kind, ['created', 'cancelled', 'returned', 'updated'], true)) {
            return null;
        }

        $payload = match ($kind) {
            'created' => $this->createdPayload($orderSn, $record),
            'cancelled' => array_filter([
                'status' => ($record['order_cancelled'] ?? false) === true ? self::STATUS_WORDS[3] : null,
                'lines' => [['external_line_id' => (string) $record['line_sn'], 'quantity' => (int) $record['quantity']]],
            ]),
            'returned' => ['lines' => array_map(
                static fn (array $line): array => ['external_line_id' => (string) $line['order_sn'], 'quantity' => (int) $line['quantity']],
                self::rows($record['lines'] ?? null),
            )],
            'updated' => ['status' => self::statusWord($record['status'] ?? null)],
        };

        return new NormalizedOrderEvent(
            type: $kind,
            externalOrderId: $orderSn,
            externalRef: $message->external_event_id ?? $this->pollingEventIdFor($record),
            payload: $payload,
            occurredAt: self::epoch($record['updated_at'] ?? null),
            placedAt: $kind === 'created' ? self::epoch($record['placed_at'] ?? null) : null,
        );
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function createdPayload(string $orderSn, array $record): array
    {
        $amounts = is_array($record['amounts'] ?? null) ? $record['amounts'] : [];
        $lines = [];

        foreach (self::rows($record['lines'] ?? null) as $line) {
            $quantity = (int) $line['quantity'];
            $money = (array) ($amounts['lines'][$line['order_sn']] ?? []);
            $unit = $money['unit'] ?? null;
            $total = $money['total'] ?? null;

            $lines[] = [
                'external_line_id' => (string) $line['order_sn'],
                'sku' => (string) $line['sku'],
                'external_variant_id' => (string) $line['sku_id'] !== '' ? (string) $line['sku_id'] : null,
                'title' => (string) $line['title'],
                'quantity' => $quantity,
                'unit_price' => self::money($unit ?? intdiv((int) ($total ?? 0), $quantity)),
                'line_total' => self::money($total ?? (int) ($unit ?? 0) * $quantity),
            ];
        }

        $subtotal = (int) ($amounts['subtotal'] ?? 0);
        $shipping = (int) ($amounts['shipping'] ?? 0);

        return [
            'type' => 'created',
            'external_number' => $orderSn,
            'status' => self::statusWord($record['status'] ?? null),
            'currency' => (string) ($amounts['currency'] ?? $this->channelCurrency()),
            'subtotal' => self::money($subtotal),
            'shipping_total' => self::money($shipping),
            'grand_total' => self::money((int) ($amounts['total'] ?? $subtotal + $shipping)),
            'lines' => $lines,
            // Alıcı ve adres istenmez (ayrı API), taşınmaz.
            'customer_ref' => [],
        ];
    }

    /** Temu'da siparişi "üstlenme" adımı yoktur. */
    public function acknowledgeOrder(Order $order): AdapterResult
    {
        return AdapterResult::success(['acknowledged' => true]);
    }

    private function eventKnown(string $eventId): bool
    {
        return TenantContext::runAsSystem(fn (): bool => InboxMessage::query()
            ->where('channel_connection_id', $this->connection->id)
            ->where('external_event_id', $eventId)
            ->exists());
    }

    /** Bu satır için şimdiye kadar kaydedilen en yüksek kümülatif iptal. */
    private function knownCancelled(string $orderSn, string $lineSn): int
    {
        $prefix = "{$orderSn}:cancel:{$lineSn}:";

        $ids = TenantContext::runAsSystem(fn (): array => InboxMessage::query()
            ->where('channel_connection_id', $this->connection->id)
            ->where('external_event_id', 'like', addcslashes($prefix, '%_\\').'%')
            ->pluck('external_event_id')
            ->all());

        return max(
            $this->cancelledThisRun["{$orderSn}:{$lineSn}"] ?? 0,
            ...array_map(static fn (string $id): int => (int) substr($id, strlen($prefix)), $ids),
            ...[0],
        );
    }

    // ─── Kargo ───────────────────────────────────────────────────────────

    /**
     * Siparişin bütün kalemlerini tek paket olarak bildirir (`sendType` 0).
     * Kalemler ve adetler kanaldan okunur: bu arada iptal edilen kalem
     * pakete yazılsaydı Temu bildirimin tamamını reddederdi.
     */
    public function pushFulfillment(Fulfillment $fulfillment): AdapterResult
    {
        $orderSn = trim((string) ($fulfillment->order?->external_id ?? ''));
        $tracking = trim((string) $fulfillment->tracking_number);

        if ($orderSn === '' || $tracking === '') {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Temu kargo bildirimi için sipariş numarası ve takip numarası gerekir.');
        }

        $detail = $this->call('bg.order.detail.v2.get', ['parentOrderSn' => $orderSn]);
        $status = (int) ($detail['parentOrderMap']['parentOrderStatus'] ?? 0);

        if (in_array($status, [4, 5, 51], true)) {
            return AdapterResult::success(['already_fulfilled' => true]);
        }

        if ($status !== 2) {
            return AdapterResult::failure(ErrorClass::VALIDATION, $status === 41
                ? 'Siparişin bir kısmı Temu\'da kargolanmış. Kalan paketi Temu Seller Center\'dan bildir.'
                : 'Sipariş Temu\'da kargoya hazır değil (durum: '.self::statusWord($status).').');
        }

        $lines = [];

        foreach (self::sellerLines($detail) as $line) {
            $open = $line['status'] === 3 ? 0 : $line['quantity'] - $line['cancelled'];

            if ($open > 0) {
                $lines[] = array_filter([
                    'parentOrderSn' => $orderSn,
                    'orderSn' => $line['order_sn'],
                    'goodsId' => self::isId($line['goods_id']) ? (int) $line['goods_id'] : null,
                    'skuId' => self::isId($line['sku_id']) ? (int) $line['sku_id'] : null,
                    'quantity' => $open,
                ], static fn (mixed $v): bool => $v !== null);
            }
        }

        if ($lines === []) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Siparişte senin deponun göndereceği açık kalem yok.');
        }

        $carrierId = $this->carrierId((string) $fulfillment->carrier);

        if ($carrierId === null) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Kargo firması "'.trim((string) $fulfillment->carrier).'" Temu\'nun listesinde yok. Firma adını Temu\'daki gibi yaz.');
        }

        $warehouseId = $this->warehouseId();

        if ($warehouseId === null) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Temu\'da çıkış deposu tanımlı değil. Seller Center\'da bir depo ekleyip varsayılan yap.');
        }

        try {
            $this->call('bg.logistics.shipment.v2.confirm', [
                'sendType' => 0,
                'sendRequestList' => [[
                    'carrierId' => $carrierId,
                    'trackingNumber' => $tracking,
                    'selfShippingWarehouseId' => $warehouseId,
                    'orderSendInfoList' => $lines,
                ]],
            ]);
        } catch (TemuApiError $e) {
            if ($e->errorCode === TemuApiError::ALREADY_SHIPPED) {
                return AdapterResult::success(['already_fulfilled' => true]);
            }

            throw $e;
        }

        return AdapterResult::success(['external_id' => $tracking]);
    }

    /** @return array<string, string> */
    public function fetchCarriers(): array
    {
        $carriers = [];

        foreach ($this->carrierRows() as $row) {
            $carriers[(string) $row['logisticsServiceProviderId']] = trim((string) ($row['logisticsServiceProviderName'] ?? $row['logisticsBrandName'] ?? ''));
        }

        return $carriers;
    }

    /** Ad birebir (harf duyarsız) ya da numara eşleşir; benzer ad SEÇİLMEZ. */
    private function carrierId(string $carrier): ?int
    {
        $wanted = mb_strtolower(trim($carrier));

        if ($wanted === '') {
            return null;
        }

        foreach ($this->carrierRows() as $row) {
            $names = array_map(
                static fn (mixed $v): string => mb_strtolower(trim((string) $v)),
                [$row['logisticsServiceProviderId'], $row['logisticsServiceProviderName'] ?? '', $row['logisticsBrandName'] ?? ''],
            );

            if (in_array($wanted, $names, true)) {
                return (int) $row['logisticsServiceProviderId'];
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function carrierRows(): array
    {
        $result = $this->call('bg.logistics.companies.get', ['regionId' => TemuCountry::regionId($this->country())]);

        return array_values(array_filter(
            self::rows($result),
            static fn (array $row): bool => self::isId((string) ($row['logisticsServiceProviderId'] ?? '')),
        ));
    }

    /** Varsayılan depo; tek depo varsa o. Birden çok depodan biri TAHMİN edilmez. */
    private function warehouseId(): ?string
    {
        $own = array_values(array_filter(
            self::rows($this->call('bg.logistics.warehouse.list.get')['warehouseList'] ?? null),
            static fn (array $row): bool => (int) ($row['warehouseManagementType'] ?? 1) !== 0 && trim((string) ($row['warehouseId'] ?? '')) !== '',
        ));

        foreach ($own as $row) {
            if (($row['defaultWarehouse'] ?? false) === true) {
                return (string) $row['warehouseId'];
            }
        }

        return count($own) === 1 ? (string) $own[0]['warehouseId'] : null;
    }

    // ─── İç ──────────────────────────────────────────────────────────────

    /**
     * İmzalı istek. Gövde imzadaki metinle aynı kaçışla yazılır.
     *
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed> `result`
     */
    private function call(string $type, array $params = []): array
    {
        $secrets = $this->readSecrets();
        $appKey = trim((string) ($secrets[self::APP_KEY_SECRET] ?? ''));
        $appSecret = trim((string) ($secrets[self::APP_SECRET_SECRET] ?? ''));
        $token = trim((string) ($secrets[self::TOKEN_SECRET] ?? ''));

        if ($appKey === '' || $appSecret === '' || $token === '') {
            throw new RuntimeException('Temu App Key, App Secret ya da erişim token\'ı eksik. Bağlantıyı yeniden kur.');
        }

        $params += [
            'type' => $type,
            'app_key' => $appKey,
            'access_token' => $token,
            'timestamp' => now()->getTimestamp(),
            'data_type' => 'JSON',
        ];
        $params['sign'] = TemuSignature::sign($params, $appSecret);

        $response = $this->client->postRaw(TemuCountry::ENDPOINT, TemuSignature::json($params), 'application/json');
        $response->throw();

        $body = json_decode($response->body(), true);

        if (! is_array($body) || ! array_key_exists('success', $body)) {
            throw new RuntimeException('Temu beklenmeyen bir yanıt döndürdü.');
        }

        if ($body['success'] !== true) {
            throw new TemuApiError(
                'Temu: '.(trim((string) ($body['errorMsg'] ?? '')) ?: 'hata').' ('.(int) ($body['errorCode'] ?? 0).')',
                (int) ($body['errorCode'] ?? 0),
                $type,
            );
        }

        return is_array($body['result'] ?? null) ? $body['result'] : [];
    }

    /** @return array<string, mixed> */
    private function readSecrets(): array
    {
        return TenantContext::runAsSystem(fn (): array => app(CredentialVault::class)->read($this->connection) ?? []);
    }

    private function country(): string
    {
        return strtoupper(trim((string) ($this->setting(self::COUNTRY_KEY) ?? '')));
    }

    private function setting(string $key): ?string
    {
        $value = $this->connection->settings[$key] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    private static function isId(?string $value): bool
    {
        return $value !== null && preg_match('/^[1-9]\d{0,18}$/', $value) === 1;
    }

    private static function statusWord(mixed $status): string
    {
        return self::STATUS_WORDS[(int) $status] ?? 'Status'.(int) $status;
    }

    /** `{currency, amount}` nesnesinden en küçük birimdeki tam sayı. */
    private static function minor(mixed $money): ?int
    {
        return is_array($money) && is_numeric($money['amount'] ?? null) ? (int) $money['amount'] : null;
    }

    private static function money(int $minor): string
    {
        return ($minor < 0 ? '-' : '').intdiv(abs($minor), 100).'.'.str_pad((string) (abs($minor) % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function epoch(mixed $seconds): ?DateTimeImmutable
    {
        return is_numeric($seconds) && (int) $seconds > 0 ? new DateTimeImmutable('@'.(int) $seconds) : null;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
