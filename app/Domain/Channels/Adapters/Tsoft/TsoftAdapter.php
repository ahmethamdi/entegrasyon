<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Tsoft;

use App\Domain\Catalog\Models\Variant;
use App\Domain\Catalog\Support\ChannelImages;
use App\Domain\Channels\Contracts\AdapterResult;
use App\Domain\Channels\Contracts\ChannelAdapter;
use App\Domain\Channels\Contracts\DeclaresChannelCurrency;
use App\Domain\Channels\Contracts\DeclaresConnectionSettings;
use App\Domain\Channels\Contracts\DeclaresRequestQuota;
use App\Domain\Channels\Contracts\HealthResult;
use App\Domain\Channels\Contracts\MapsOrderState;
use App\Domain\Channels\Contracts\RateLimitProfile;
use App\Domain\Channels\Contracts\RefreshedCredentials;
use App\Domain\Channels\Contracts\SupportsCatalog;
use App\Domain\Channels\Contracts\SupportsCatalogImport;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Contracts\SupportsInventory;
use App\Domain\Channels\Contracts\SupportsOrders;
use App\Domain\Channels\Contracts\SupportsPricing;
use App\Domain\Channels\Contracts\SupportsTokenRefresh;
use App\Domain\Channels\Exceptions\ListingNotPublishable;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\ConnectionSettingField;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Channels\Support\MapsOrderStateFromTable;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Enums\PublishReason;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Models\SyncOperation;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\ListingPayload;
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
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * T-Soft kanal adapter'ı — Admin API `2026-01` (JSON:API).
 *
 * Belge ve kaynak adresleri: `docs/TSOFT-API-NOTLARI.md`. Gerçek mağazayla
 * HENÜZ SINANMADI → kanal `is_active = false`.
 *
 * ─────────────────────────────────────────────────────────────────────
 * KİMLİK — MAĞAZAYA ÖZEL ANAHTAR
 * ─────────────────────────────────────────────────────────────────────
 * Satıcı T-Soft panelinde Client ID / Client Secret üretir; 24 saatlik
 * erişim anahtarı bu çiftle alınır, yenileme anahtarı YOKTUR. Anahtara
 * sunucumuzun IP adresi eklenmemişse her istek 403 alır.
 *
 * ─────────────────────────────────────────────────────────────────────
 * ÜRÜN KİMLİĞİ: `{ürün}` ya da `{ürün}-{varyant}`
 * ─────────────────────────────────────────────────────────────────────
 * Ürün ve varyant kimlikleri AYRI sayaçlardan gelir ve çakışabilir; yalnız
 * varyant kimliği saklansaydı 45789 numaralı ürünle 45789 numaralı varyant
 * aynı kayıt sanılırdı. Stok yazımı da iki kimliği birlikte ister.
 *
 * ─────────────────────────────────────────────────────────────────────
 * FİYAT HEP KDV HARİÇTİR
 * ─────────────────────────────────────────────────────────────────────
 * `isTaxIncluded` yalnız vitrin görünümüdür. 34Pazar fiyatı KDV dahildir;
 * çevrim ürünün kendi `taxRate`'iyle yapılır.
 *
 * ─────────────────────────────────────────────────────────────────────
 * SİPARİŞ DURUMLARI MAĞAZAYA ÖZELDİR
 * ─────────────────────────────────────────────────────────────────────
 * Belge durum kimliklerini sabit yazmayı yasaklar. "İptal" ve "kargoya
 * verildi" karşılığını satıcı bağlantı ayarlarında seçer.
 */
final class TsoftAdapter implements ChannelAdapter, DeclaresChannelCurrency, DeclaresConnectionSettings, MapsOrderState, SupportsCatalog, SupportsCatalogImport, SupportsFulfillment, SupportsInventory, SupportsOrders, SupportsPricing, SupportsTokenRefresh
{
    use DeclaresRequestQuota;
    use MapsOrderStateFromTable;

    /**
     * Kanonik durum (ADR-001). Sol taraf T-Soft'un değil BİZİM sözcüğümüz:
     * mağazanın durum numarası `state()` içinde ayarla çözülür.
     *
     * @var array<string, string>
     */
    private const ORDER_STATE_MAP = [
        'open' => 'awaiting_shipment',
        'shipped' => 'shipped',
        'delivered' => 'delivered',
        'cancelled' => 'cancelled',
    ];

    /** Mağaza alan adı — hesap kimliği. SIR DEĞİL. */
    public const DOMAIN_KEY = 'tsoft_domain';

    /** Mağaza para birimi (`settings`). Yoksa TRY. */
    public const CURRENCY_KEY = 'tsoft_currency';

    public const DEFAULT_CURRENCY = 'TRY';

    public const CLIENT_ID_SECRET = 'client_id';

    public const CLIENT_SECRET_SECRET = 'client_secret';

    public const SETTING_CANCELLED_STATUS = 'tsoft_cancelled_status_id';

    public const SETTING_SHIPPED_STATUS = 'tsoft_shipped_status_id';

    public const SETTING_CATEGORY = 'tsoft_category_id';

    public const SETTING_VAT_RATE = 'tsoft_vat_rate';

    public const VAT_RATES = [0, 1, 10, 20];

    private const API_ROOT = '/api/v3/admin/2026-01';

    private const TOKEN_PATH = '/auth/client-tokens';

    private const JSON_API = 'application/vnd.api+json';

    /** Toplu uçların ve listelerin üst sınırı. */
    private const PAGE_SIZE = 100;

    /** `include=variants` ile sayfa en çok 25 (fazlası 400). */
    private const IMPORT_PAGE_SIZE = 25;

    /** Ödemesi bitmemiş sipariş; numarası belgede SABİT. */
    private const STATUS_INCOMPLETE = 1;

    private const MAX_PRODUCT_CODE = 55;

    private const MAX_IMAGES = 20;

    private const CHANNEL_TIMEZONE = 'Europe/Istanbul';

    private const PRODUCT_FIELDS = 'name,productCode,barcode,brand,price,discountPrice,taxRate,currencyId,stock,visibility,shortDescription,detail,variants,images,currency';

    /** @var array<string, mixed>|null */
    private ?array $mainWarehouse = null;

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
     * Mağaza, ürün, sipariş ve depo okuması birlikte denenir.
     *
     * Kapsamlar anahtarda tek tek seçilir. Yalnız mağaza bilgisi denenseydi
     * (kapsam istemez) sipariş kapsamı unutulmuş bağlantı "sağlıklı"
     * görünür, siparişler hiç gelmez ve kimse fark etmezdi.
     */
    public function healthCheck(): HealthResult
    {
        $startedAt = hrtime(true);

        $checks = [
            'config/shop' => [null, []],
            'catalog/products' => ['ürün okuma (read_products)', ['page[size]' => 1]],
            'order/orders' => ['sipariş okuma (read_orders)', ['page[size]' => 1]],
            'catalog/warehouses' => ['stok okuma (read_inventory)', ['page[size]' => 1]],
        ];

        foreach ($checks as $resource => [$scope, $query]) {
            try {
                $this->get($resource, $query);
            } catch (RequestException $e) {
                return HealthResult::unhealthy(match (true) {
                    $e->response->status() === 403 && $scope === null => 'T-Soft isteği reddetti. T-Soft panelinde anahtarın "Ağ kısıtı" kartına 34Pazar sunucusunun IP adresini ekle ve en az bir kapsam ver.',
                    $e->response->status() === 403 => "T-Soft anahtarında {$scope} kapsamı yok. T-Soft panelinde Ayarlar → Kullanıcılar ve İzinler → API Erişimi sayfasından ekle.",
                    default => $e->getMessage(),
                });
            } catch (Throwable $e) {
                return HealthResult::unhealthy($e->getMessage());
            }
        }

        return HealthResult::healthy((int) round((hrtime(true) - $startedAt) / 1_000_000));
    }

    /** Belge: mağaza başına dakikada 120 istek; toplu uçlar dakikada 20. */
    public function rateLimitProfile(): RateLimitProfile
    {
        $profile = $this->connection->channelType?->rate_limit_profile;

        return is_array($profile) && $profile !== []
            ? RateLimitProfile::fromArray($profile)
            : new RateLimitProfile(requestsPerSecond: 2, burstCapacity: 4);
    }

    /**
     * ⚠️ 403 KİMLİK HATASI SAYILMAZ: tek eksik kapsam ya da ağ kısıtı
     * demektir. Kimlik hatası sayılsaydı devre kesici SÜRESİZ açılır ve
     * örneğin fiyat kapsamı eksik diye stok akışı da dururdu.
     */
    public function classifyError(Throwable $e): ErrorClass
    {
        if ($e instanceof ListingNotPublishable) {
            return ErrorClass::VALIDATION;
        }

        if ($e instanceof ConnectionException || ! $e instanceof RequestException) {
            return ErrorClass::NETWORK;
        }

        $status = $e->response->status();

        return match (true) {
            $status === 401 => ErrorClass::AUTHENTICATION,
            $status === 404 => ErrorClass::NOT_FOUND,
            $status === 409 => ErrorClass::CONFLICT,
            $status === 429 => ErrorClass::RATE_LIMITED,
            $status >= 500 => ErrorClass::SERVER_ERROR,
            $status >= 400 => ErrorClass::VALIDATION,
            default => ErrorClass::SERVER_ERROR,
        };
    }

    /** Webhook yalnız T-Soft 360 uygulamalarına açık; mağazaya özel anahtarda yok. */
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

    // ------------------------------------------------------------ token

    /** `POST /auth/client-tokens` — çift korunur, yalnız `access_token` değişir. */
    public function refreshCredentials(): RefreshedCredentials
    {
        $secrets = $this->secrets();
        $clientId = (string) ($secrets[self::CLIENT_ID_SECRET] ?? '');
        $clientSecret = (string) ($secrets[self::CLIENT_SECRET_SECRET] ?? '');

        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException('T-Soft anahtar bilgileri (client_id / client_secret) kasada yok.');
        }

        $response = $this->client->request(
            'POST',
            $this->baseUrl().self::TOKEN_PATH,
            // Ölü erişim anahtarı bu isteğe EKLENMEZ.
            headers: ['Accept' => self::JSON_API, 'Authorization' => ''],
            raw: [json_encode(['data' => [
                'type' => 'client-tokens',
                'attributes' => ['clientId' => $clientId, 'clientSecret' => $clientSecret],
            ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), self::JSON_API],
        );

        self::ensureSuccessful($response);

        $access = $response->json('data.attributes.accessToken');

        if (! is_string($access) || $access === '') {
            throw new RuntimeException('T-Soft anahtar yanıtı erişim anahtarı taşımıyor.');
        }

        $seconds = $response->json('data.attributes.expiresIn');

        return new RefreshedCredentials(
            secrets: [...$secrets, 'access_token' => $access],
            // Süre yoksa UYDURULMAZ.
            expiresAt: is_numeric($seconds) ? new DateTimeImmutable('@'.(time() + (int) $seconds)) : null,
        );
    }

    /** 24 saatlik anahtar; 3 saatlik pay taramaya (15 dk) on iki deneme verir. */
    public function refreshLeadSeconds(): int
    {
        return 10800;
    }

    public function tokenEndpointFragment(): ?string
    {
        return self::TOKEN_PATH;
    }

    // ------------------------------------------------------------- ayarlar

    /**
     * İki sipariş durumu ZORUNLU: iptal durumu bilinmezse iptal edilen
     * siparişin stoğu geri eklenmez, kargo durumu bilinmezse takip numarası
     * bildirilemez. Kategori ve KDV yalnız yeni ürün açarken gerekir.
     */
    public function missingConnectionSettings(): array
    {
        return array_values(array_filter(
            [self::SETTING_CANCELLED_STATUS, self::SETTING_SHIPPED_STATUS],
            fn (string $key): bool => $this->setting($key) === null,
        ));
    }

    public function connectionSettingFields(): array
    {
        $unreadable = __('T-Soft\'tan okunamadı. Bağlantının sağlıklı olduğundan emin ol ve sayfayı yenile.');

        [$statuses, $statusError] = $this->options('order/order-statuses', fn (): array => array_map(
            static fn (array $row): array => [
                'value' => $row['id'],
                'label' => (string) ($row['name'] ?? $row['id']),
                'usable' => (int) ($row['isActive'] ?? 1) === 1,
            ],
            $this->records($this->get('order/order-statuses', ['page[size]' => self::PAGE_SIZE])),
        ), $unreadable);

        [$categories, $categoryError] = $this->options('catalog/category-trees', fn (): array => self::leafCategories(
            $this->records($this->get('catalog/category-trees')),
        ), $unreadable);

        return [
            new ConnectionSettingField(
                key: self::SETTING_CANCELLED_STATUS,
                label: __('İptal durumu'),
                options: $statuses,
                value: $this->setting(self::SETTING_CANCELLED_STATUS),
                hint: __('T-Soft\'ta iptal edilen siparişin geçtiği durum. Sipariş bu duruma geçince stok geri eklenir.'),
                optionsError: $statusError,
            ),
            new ConnectionSettingField(
                key: self::SETTING_SHIPPED_STATUS,
                label: __('Kargoya verildi durumu'),
                options: $statuses,
                value: $this->setting(self::SETTING_SHIPPED_STATUS),
                hint: __('Takip numarası gönderilirken sipariş bu duruma alınır.'),
                optionsError: $statusError,
            ),
            new ConnectionSettingField(
                key: self::SETTING_CATEGORY,
                label: __('Yeni ürünlerin kategorisi'),
                options: $categories,
                value: $this->setting(self::SETTING_CATEGORY),
                required: false,
                hint: __('34Pazar\'dan T-Soft\'a açılan ürünler bu kategoriye girer; sonra T-Soft panelinde taşıyabilirsin. Ürün açmayacaksan boş bırak.'),
                optionsError: $categoryError,
            ),
            new ConnectionSettingField(
                key: self::SETTING_VAT_RATE,
                label: __('KDV oranı'),
                options: array_map(static fn (int $rate): array => ['value' => (string) $rate, 'label' => '%'.$rate, 'usable' => true], self::VAT_RATES),
                value: $this->setting(self::SETTING_VAT_RATE),
                required: false,
                hint: __('T-Soft\'a açılan yeni ürünler bu KDV oranıyla gönderilir. Var olan ürünlerin oranı değişmez.'),
            ),
        ];
    }

    /**
     * @param  callable(): list<array{value: string, label: string, usable: bool}>  $load
     * @return array{0: list<array{value: string, label: string, usable: bool}>, 1: string|null}
     */
    private function options(string $resource, callable $load, string $unreadable): array
    {
        try {
            return [$load(), null];
        } catch (Throwable $e) {
            Log::warning('tsoft.settings_options_unavailable', [
                'connection' => $this->connection->id,
                'resource' => $resource,
                'status' => $e instanceof RequestException ? $e->response->status() : null,
            ]);

            return [[], $unreadable];
        }
    }

    /**
     * Yalnız YAPRAK kategoriler, yoluyla birlikte ("Aksesuar › Cüzdanlar").
     * Ara kategoriye ürün açmak 422 alır.
     *
     * @param  array<int, mixed>  $nodes
     * @return list<array{value: string, label: string, usable: bool}>
     */
    private static function leafCategories(array $nodes, string $path = ''): array
    {
        $leaves = [];

        foreach ($nodes as $node) {
            if (! is_array($node) || ! isset($node['id'])) {
                continue;
            }

            $label = ($path === '' ? '' : $path.' › ').($node['name'] ?? $node['id']);
            $children = (array) ($node['children'] ?? []);

            if ($children !== []) {
                array_push($leaves, ...self::leafCategories($children, $label));
            } elseif ((int) ($node['hasChild'] ?? 0) !== 1) {
                $leaves[] = ['value' => (string) $node['id'], 'label' => $label, 'usable' => true];
            }
        }

        return $leaves;
    }

    // ------------------------------------------------------------ içe aktarma

    /**
     * Ürünler varyantlarıyla. İmleç son ürün kimliğidir (`idGreaterThan`):
     * sayfa numarası olsaydı tur sürerken silinen ürün bir sonrakini atlatırdı.
     *
     * Varyantlı üründe HER VARYANT ayrı kayıt olur; ana ürün alınmaz, yoksa
     * aynı mal iki kez sayılırdı.
     */
    public function fetchProductPage(?string $cursor = null): RemoteProductPage
    {
        $response = $this->get('catalog/products', array_filter([
            'filter[idGreaterThan]' => $cursor !== null && ctype_digit($cursor) ? $cursor : null,
            'sort' => 'id',
            'include' => 'variants,images,currency',
            'fields[products]' => self::PRODUCT_FIELDS,
            'page[size]' => self::IMPORT_PAGE_SIZE,
        ], static fn (mixed $v): bool => $v !== null));

        $rows = $this->records($response);
        $variants = $this->included($response, 'variants');
        $images = $this->included($response, 'images');
        $currencies = $this->currencies($response);

        $products = [];
        $lastId = 0;

        foreach ($rows as $row) {
            $lastId = max($lastId, (int) $row['id']);
            $own = array_values(array_filter($variants, static fn (array $v): bool => (string) ($v['productId'] ?? '') === $row['id']));
            $gallery = array_values(array_filter($images, static fn (array $i): bool => (string) ($i['productId'] ?? '') === $row['id']));

            foreach ($own === [] ? [null] : $own as $variant) {
                $products[] = $this->toRemoteProduct($row, $variant, $gallery, $currencies);
            }
        }

        $hasMore = self::hasNextPage($response) && $lastId > (int) $cursor;

        return new RemoteProductPage(
            products: $products,
            nextCursor: $hasMore ? (string) $lastId : null,
            hasMore: $hasMore,
        );
    }

    public function maxImportPages(): int
    {
        return 1000;
    }

    /**
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>|null  $variant
     * @param  list<array<string, mixed>>  $gallery
     * @param  array<string, string>  $currencies
     */
    private function toRemoteProduct(array $product, ?array $variant, array $gallery, array $currencies): RemoteProduct
    {
        $variantId = $variant === null ? 0 : (int) $variant['id'];
        $text = static fn (mixed $value): ?string => is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;

        $options = array_values(array_filter([$text($variant['typeName1'] ?? null), $text($variant['typeName2'] ?? null)]));

        usort($gallery, static fn (array $a, array $b): int => (int) ($a['listNo'] ?? 0) <=> (int) ($b['listNo'] ?? 0));

        $urls = [];

        foreach ($gallery as $image) {
            $url = (string) ($image['largeUrl'] ?? '');
            $owner = (int) ($image['variantId'] ?? 0);

            if (str_starts_with($url, 'https://') && ($owner === 0 || $owner === $variantId)) {
                $urls[] = $url;
            }
        }

        $currency = $this->currencyOf($product, $currencies);
        $gross = self::grossOf($product, $variant);

        return new RemoteProduct(
            externalId: self::externalId((int) $product['id'], $variantId),
            // Varyantta ürün koduna DÜŞÜLMEZ: bütün varyantlar aynı SKU'yu alırdı.
            sku: $variant === null ? $text($product['productCode'] ?? null) : $text($variant['sku'] ?? null),
            title: trim((string) ($product['name'] ?? '')).($options === [] ? '' : ' - '.implode(' / ', $options)),
            // Para birimi çözülemeyen ürünün fiyatı YAZILMAZ: dövizli fiyat
            // lira sanılırdı.
            price: $currency === null || $gross === null ? null : self::money($gross),
            quantity: self::stockOf($variant ?? $product),
            description: $text($product['detail'] ?? null) ?? $text($product['shortDescription'] ?? null),
            brand: $text($product['brand'] ?? null),
            barcode: $text($variant === null ? ($product['barcode'] ?? null) : ($variant['productBarcode'] ?? null)),
            status: (int) ($product['visibility'] ?? 0) === 1 && ($variant['isActive'] ?? true) ? 'active' : 'inactive',
            images: $urls,
            raw: [
                ...array_intersect_key($product, array_flip(['id', 'productCode', 'price', 'discountPrice', 'taxRate', 'currencyId', 'visibility'])),
                'variant' => $variant === null ? null : array_intersect_key($variant, array_flip(['id', 'sku', 'salePrice', 'salePriceDiscount', 'isActive'])),
            ],
            listingIdentity: [
                'external_id' => self::externalId((int) $product['id'], $variantId),
                'external_parent_id' => (string) $product['id'],
            ],
            currency: $currency ?? $this->channelCurrency(),
        );
    }

    // ---------------------------------------------------------------- stok

    /**
     * MUTLAK stok — `warehouse-stocks/-actions/batch-set`, ANA DEPO.
     *
     * Ürünün `stock` alanı ana deponun miktarıdır (`stockField` = 1);
     * başka depoya yazılsaydı okuduğumuz ve yazdığımız stok farklı olurdu.
     * Sonuç satır sırasıyla eşlenir; geçmeyen kalem senkron sayılmaz.
     */
    public function pushInventory(InventoryPushBatch $batch): AdapterResult
    {
        $items = $batch->toArray();

        if ($items === []) {
            return AdapterResult::success(['pushed' => 0]);
        }

        $warehouse = $this->mainWarehouse();

        if ($warehouse === null || ($warehouse['isActive'] ?? true) == false || ($warehouse['tracksLocations'] ?? false) == true) {
            return AdapterResult::failure(ErrorClass::VALIDATION, match (true) {
                $warehouse === null => 'T-Soft\'ta ana depo bulunamadı; stok yazılmadı.',
                ($warehouse['isActive'] ?? true) == false => 'T-Soft\'taki ana depo pasif; stok yazılmadı.',
                default => 'T-Soft\'taki ana depo stoğu raf bazında tutuyor; API bu depoya stok yazamaz.',
            });
        }

        $rows = [];
        $failed = [];

        foreach ($items as $index => $item) {
            $identity = self::identity((string) $item['external_id']);

            if ($identity === null) {
                $failed[$index] = 'T-Soft ürün kimliği geçersiz; ürünü kanaldan yeniden içe aktar.';

                continue;
            }

            $rows[$index] = array_filter([
                'productId' => $identity[0],
                'variantId' => $identity[1] > 0 ? $identity[1] : null,
                'warehouseId' => (int) $warehouse['id'],
                // Negatif olamaz; `InventoryPushItem` kurulurken reddeder.
                'quantity' => (int) $item['quantity'],
            ], static fn (mixed $v): bool => $v !== null);
        }

        $failed += $this->batch('catalog/warehouse-stocks/-actions/batch-set', 'stocks', $rows);

        return $this->outcome($failed, $batch->operations(), count($items));
    }

    public function maxInventoryBatchSize(): int
    {
        return self::PAGE_SIZE;
    }

    /** @param list<Listing> $listings */
    public function fetchInventory(array $listings): RemoteInventorySnapshot
    {
        $quantities = [];

        foreach ($this->remoteItems($listings) as $externalId => [$product, $variant]) {
            $quantities[$externalId] = self::stockOf($variant ?? $product);
        }

        return new RemoteInventorySnapshot($quantities, new DateTimeImmutable);
    }

    /** @return array<string, mixed>|null */
    private function mainWarehouse(): ?array
    {
        if ($this->mainWarehouse !== null) {
            return $this->mainWarehouse;
        }

        foreach ($this->records($this->get('catalog/warehouses', ['filter[stockField]' => 1])) as $row) {
            // Süzgeç yok sayılırsa başka depoya yazılmasın.
            if ((int) ($row['stockField'] ?? 0) === 1) {
                return $this->mainWarehouse = $row;
            }
        }

        return null;
    }

    // --------------------------------------------------------------- fiyat

    /**
     * MUTLAK fiyat — KDV hariç, ürünün kendi oranıyla.
     *
     * Ürün ÖNCE OKUNUR: oran ve para birimi üründedir ve T-Soft panelinden
     * değişebilir. Para birimi farklıysa kalem reddedilir; 100 liralık fiyat
     * dolar ürüne 100 dolar yazılırdı.
     *
     * Üstü çizili fiyat varsa `price` liste, `discountPrice` satış fiyatıdır.
     * Yoksa `discountPrice` 0 gönderilir; eski indirim kalsaydı müşteri eski
     * fiyatı görürdü (0'ın "indirim yok" demek olduğu DOĞRULANMADI).
     */
    public function pushPrices(PricePushBatch $batch): AdapterResult
    {
        if ($batch->isEmpty()) {
            return AdapterResult::success(['pushed' => 0]);
        }

        $remote = $this->remoteItemsById(array_map(static fn (array $item): string => (string) $item['external_id'], $batch->items));

        $products = [];
        $variants = [];
        $failed = [];

        foreach ($batch->items as $index => $item) {
            [$product, $variant] = $remote[(string) $item['external_id']] ?? [null, null];

            if ($product === null) {
                $failed[$index] = 'Ürün T-Soft\'ta bulunamadı; fiyat yazılmadı.';

                continue;
            }

            $currency = $product['_currency'] ?? null;

            if ($currency !== $this->channelCurrency()) {
                $failed[$index] = $currency === null
                    ? 'T-Soft\'taki ürünün para birimi okunamadı; fiyat yazılmadı.'
                    : "T-Soft'taki ürün {$currency} fiyatlı; 34Pazar fiyatı {$this->channelCurrency()}. Kanal fiyatı gir ya da para birimini eşitle.";

                continue;
            }

            $price = (float) $item['price'];
            $compare = is_numeric($item['compare_at_price'] ?? null) ? (float) $item['compare_at_price'] : 0.0;
            $list = self::net($compare > $price ? $compare : $price, $product);
            $discount = $compare > $price ? self::net($price, $product) : 0;

            if ($variant === null) {
                $products[$index] = ['id' => (int) $product['id'], 'price' => $list, 'discountPrice' => $discount];
            } else {
                $variants[$index] = ['id' => (int) $variant['id'], 'salePrice' => $list, 'salePriceDiscount' => $discount];
            }
        }

        $failed += $this->batch('catalog/products/-actions/batch-prices', 'products', $products);
        $failed += $this->batch('catalog/variants/-actions/batch-prices', 'variants', $variants);

        return $this->outcome($failed, $batch->operations(), $batch->count());
    }

    public function maxPriceBatchSize(): int
    {
        return self::PAGE_SIZE;
    }

    /** Müşterinin gördüğü fiyat, KDV dahil. @param list<Listing> $listings */
    public function fetchPrices(array $listings): RemotePriceSnapshot
    {
        $prices = [];

        foreach ($this->remoteItems($listings) as $externalId => [$product, $variant]) {
            $gross = self::grossOf($product, $variant);

            if ($gross !== null) {
                $prices[$externalId] = self::money($gross);
            }
        }

        return new RemotePriceSnapshot($prices, new DateTimeImmutable);
    }

    /**
     * Toplu uç → geçmeyen satırlar (parti sırası → neden).
     *
     * Satır hatası 5xx ise BÜTÜN parti geçici hata sayılır: değerler mutlak
     * olduğu için yeniden göndermek güvenlidir, kalıcı damgalamak değildir.
     *
     * @param  array<int, array<string, mixed>>  $rows  parti sırası → satır
     * @return array<int, string>
     */
    private function batch(string $resource, string $key, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $response = $this->send('POST', $resource, body: [$key => array_values($rows)]);
        $positions = array_keys($rows);
        $failed = array_fill_keys($positions, 'T-Soft bu satırın sonucunu bildirmedi.');

        foreach ((array) $response->json('meta.results') as $result) {
            $position = is_array($result) && is_numeric($result['index'] ?? null) ? ($positions[(int) $result['index']] ?? null) : null;

            if ($position === null) {
                continue;
            }

            if (($result['status'] ?? null) === 'updated') {
                unset($failed[$position]);

                continue;
            }

            $error = (array) ($result['errors'][0] ?? []);

            if ((int) ($error['status'] ?? 0) >= 500) {
                // `classifyError` bunu GEÇİCİ sayar.
                throw new RuntimeException('T-Soft satırı geçici bir hatayla yazamadı; yeniden denenecek.');
            }

            $failed[$position] = mb_substr('T-Soft reddetti: '.trim((string) ($error['detail'] ?? 'neden bildirilmedi')), 0, 500);
        }

        return $failed;
    }

    /**
     * @param  array<int, string>  $failed  parti sırası → neden
     * @param  list<SyncOperation>  $operations
     */
    private function outcome(array $failed, array $operations, int $count): AdapterResult
    {
        if ($failed === []) {
            return AdapterResult::success(['pushed' => $count]);
        }

        $byOperation = [];

        foreach ($failed as $index => $message) {
            $operation = $operations[$index] ?? null;

            if ($operation === null) {
                return AdapterResult::failure(ErrorClass::VALIDATION, $message);
            }

            $byOperation[$operation->id] = $message;
        }

        return AdapterResult::partial(
            failedOperations: $byOperation,
            data: ['pushed' => $count - count($byOperation)],
            errorClass: ErrorClass::VALIDATION,
        );
    }

    /**
     * @param  list<Listing>  $listings
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>|null}>
     */
    private function remoteItems(array $listings): array
    {
        return $this->remoteItemsById(array_map(static fn (Listing $l): string => (string) $l->external_id, $listings));
    }

    /**
     * Uzak ürün + varyant, bizim kimliğimizle. Geçerli kimlik yoksa çağrı
     * yok (süzgeçsiz sorgu bütün kataloğu getirirdi).
     *
     * @param  list<string>  $externalIds
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>|null}>
     */
    private function remoteItemsById(array $externalIds): array
    {
        $wanted = [];

        foreach ($externalIds as $externalId) {
            $identity = self::identity($externalId);

            if ($identity !== null) {
                $wanted[$externalId] = $identity;
            }
        }

        $products = $this->byId('catalog/products', array_column($wanted, 0), ['include' => 'currency']);
        $variants = $this->byId('catalog/variants', array_filter(array_column($wanted, 1)));

        $items = [];

        foreach ($wanted as $externalId => [$productId, $variantId]) {
            $product = $products[$productId] ?? null;
            $variant = $variantId > 0 ? ($variants[$variantId] ?? null) : null;

            // Başka ürüne taşınmış ya da silinmiş varyant "yok" sayılır.
            if ($product === null || ($variantId > 0 && (int) ($variant['productId'] ?? 0) !== $productId)) {
                continue;
            }

            $items[(string) $externalId] = [$product, $variant];
        }

        return $items;
    }

    /**
     * @param  array<int, int>  $ids
     * @param  array<string, mixed>  $query
     * @return array<int, array<string, mixed>>
     */
    private function byId(string $resource, array $ids, array $query = []): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($ids)), self::PAGE_SIZE) as $chunk) {
            $response = $this->get($resource, ['filter[id]' => implode(',', $chunk), 'page[size]' => self::PAGE_SIZE, ...$query]);
            $currencies = $this->currencies($response);

            foreach ($this->records($response) as $row) {
                $found[(int) $row['id']] = [...$row, '_currency' => $this->currencyOf($row, $currencies)];
            }
        }

        return $found;
    }

    // --------------------------------------------------------------- katalog

    /**
     * `POST /catalog/products` — yalnız TEK VARYANTLI ürün.
     *
     * Varyantlı ürün açmak mağazanın seçenek değerlerinin kimliğini ister;
     * 34Pazar bunları eşleştirmiyor. Her varyantı ayrı ürün açmak vitrini
     * aynı adlı kopyalarla doldururdu.
     *
     * `X-Idempotency-Key`: kopan istek tekrarlanınca ikinci ürün açılmaz.
     * Anahtara gövde özeti girer, çünkü aynı anahtar farklı gövdeyle 422 alır.
     */
    public function createListing(ListingPayload $payload): AdapterResult
    {
        $variant = $this->variantOf($payload);
        $category = $this->setting(self::SETTING_CATEGORY);
        $vat = $this->setting(self::SETTING_VAT_RATE);
        $sku = trim((string) $variant->sku);
        $price = (float) ListingProjection::salePrice($payload->listing);

        if ($this->hasSiblings($variant)) {
            throw ListingNotPublishable::because(PublishReason::INVALID_VARIANT, $sku);
        }

        if ($category === null || ! ctype_digit($category)) {
            throw ListingNotPublishable::because(PublishReason::CHANNEL_SETTING_REQUIRED, __('Yeni ürünlerin kategorisi'));
        }

        if ($vat === null || ! in_array((int) $vat, self::VAT_RATES, true)) {
            throw ListingNotPublishable::because(PublishReason::CHANNEL_SETTING_REQUIRED, __('KDV oranı'));
        }

        if ($sku === '' || mb_strlen($sku) > self::MAX_PRODUCT_CODE) {
            throw ListingNotPublishable::because(PublishReason::SKU_INVALID, $sku);
        }

        if (trim($payload->title) === '') {
            throw ListingNotPublishable::because(PublishReason::TITLE_INVALID, $sku);
        }

        if ($price <= 0) {
            throw ListingNotPublishable::because(PublishReason::PRICE_INVALID, $sku);
        }

        // `currencyId` gönderilmez (kimlikleri okumak ayrı kapsam ister);
        // ürün mağazanın varsayılan para birimiyle açılır, o yüzden eşit olmalı.
        if (strtoupper((string) $this->get('config/shop')->json('data.attributes.defaultCurrency')) !== $this->channelCurrency()) {
            throw ListingNotPublishable::because(PublishReason::CURRENCY_UNSUPPORTED, $this->channelCurrency());
        }

        $rate = ['taxRate' => (int) $vat];
        $compare = (float) ListingProjection::listPrice($payload->listing);
        $brand = trim((string) $variant->product?->brand);
        $barcode = trim((string) $variant->barcode);

        $attributes = array_filter([
            'name' => trim($payload->title),
            'productCode' => $sku,
            'categoryId' => (int) $category,
            'barcode' => $barcode !== '' ? $barcode : null,
            'brandName' => $brand !== '' ? mb_substr($brand, 0, 250) : null,
            'detail' => $payload->description,
            'price' => self::net(max($compare, $price), $rate),
            'discountPrice' => $compare > $price ? self::net($price, $rate) : null,
            'taxRate' => (int) $vat,
            'isTaxIncluded' => true,
            // Yalnız AÇILIŞTA; sonrası stok akışının işi.
            'stock' => ListingProjection::quantity($payload->listing),
            'visibility' => 1,
        ], static fn (mixed $v): bool => $v !== null && $v !== '');

        $response = $this->send(
            'POST',
            'catalog/products',
            body: ['data' => ['type' => 'products', 'attributes' => $attributes]],
            headers: ['X-Idempotency-Key' => '34pazar-'.$payload->listing->id.'-'.substr(hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR)), 0, 32)],
            jsonApi: true,
        );

        $id = (string) $response->json('data.id');

        if (! ctype_digit($id)) {
            throw new RuntimeException('T-Soft ürün kimliği döndürmedi.');
        }

        return AdapterResult::success([
            'external_id' => $id,
            'external_parent_id' => $id,
            'channel_metadata' => $this->sendImages((int) $id, $variant),
        ]);
    }

    /**
     * Yalnız ad ve açıklama (`PATCH`, gönderilmeyen alan değişmez). Stok ve
     * fiyat kendi akışlarından gider.
     *
     * Varyantta yazılmaz: ad ana ürünündür, "Gömlek - Kırmızı" yazılsaydı
     * bütün varyantların adı değişirdi.
     */
    public function updateListing(ListingPayload $payload): AdapterResult
    {
        $identity = self::identity((string) $payload->listing->external_id);

        if ($identity === null) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'T-Soft ürün kimliği geçersiz; ürünü kanaldan yeniden içe aktar.');
        }

        if ($identity[1] > 0) {
            throw ListingNotPublishable::because(PublishReason::LISTING_UPDATE_UNSUPPORTED, (string) $payload->listing->external_id);
        }

        $attributes = array_filter([
            'name' => trim($payload->title),
            'detail' => $payload->description,
        ], static fn (?string $v): bool => $v !== null && $v !== '');

        $this->patchProduct($identity[0], $attributes);

        return AdapterResult::success([
            'external_id' => (string) $identity[0],
            'external_parent_id' => (string) $identity[0],
        ]);
    }

    /** Ürün SİLİNMEZ, vitrinden kalkar (`visibility: 0`) — belgenin önerdiği yol. */
    public function delist(Listing $listing): AdapterResult
    {
        $identity = self::identity((string) $listing->external_id);

        if ($identity === null || $identity[1] > 0) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'T-Soft\'ta tek varyant vitrinden kaldırılamaz; ürünü T-Soft panelinden düzenle.');
        }

        $this->patchProduct($identity[0], ['visibility' => 0]);

        return AdapterResult::success(['delisted' => true]);
    }

    /** SKU ile önce varyantta, sonra ürün kodunda TAM eşleşme. */
    public function findExistingListing(Variant $variant): ?RemoteListing
    {
        $sku = trim((string) $variant->sku);

        // Virgül süzgeçte ayraçtır; virgüllü SKU iki ayrı koda bölünürdü.
        if ($sku === '' || str_contains($sku, ',')) {
            return null;
        }

        foreach ($this->records($this->get('catalog/variants', ['filter[exact.sku]' => $sku])) as $row) {
            if (trim((string) ($row['sku'] ?? '')) === $sku && (int) ($row['productId'] ?? 0) > 0) {
                return new RemoteListing(
                    externalId: self::externalId((int) $row['productId'], (int) $row['id']),
                    parentExternalId: (string) (int) $row['productId'],
                );
            }
        }

        $response = $this->get('catalog/products', ['filter[exact.productCode]' => $sku, 'include' => 'variants', 'page[size]' => self::IMPORT_PAGE_SIZE]);

        foreach ($this->records($response) as $row) {
            if (trim((string) ($row['productCode'] ?? '')) !== $sku) {
                continue;
            }

            foreach ($this->included($response, 'variants') as $child) {
                // Kod varyantlı bir ana ürünün: stok varyantsız yazılamaz.
                if ((string) ($child['productId'] ?? '') === $row['id']) {
                    throw ListingNotPublishable::because(PublishReason::INVALID_VARIANT, $sku);
                }
            }

            return $this->toRemoteListing($row, null);
        }

        return null;
    }

    public function fetchListing(Listing $listing): ?RemoteListing
    {
        [$product, $variant] = $this->remoteItems([$listing])[(string) $listing->external_id] ?? [null, null];

        return $product === null ? null : $this->toRemoteListing($product, $variant);
    }

    /**
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>|null  $variant
     */
    private function toRemoteListing(array $product, ?array $variant): RemoteListing
    {
        $gross = self::grossOf($product, $variant);

        return new RemoteListing(
            externalId: self::externalId((int) $product['id'], (int) ($variant['id'] ?? 0)),
            title: trim((string) ($product['name'] ?? '')) ?: null,
            quantity: self::stockOf($variant ?? $product),
            price: $gross === null ? null : self::money($gross),
            status: (int) ($product['visibility'] ?? 0) === 1 ? 'active' : 'inactive',
            observedAt: new DateTimeImmutable,
            parentExternalId: (string) $product['id'],
        );
    }

    /** @param array<string, mixed> $attributes */
    private function patchProduct(int $id, array $attributes): void
    {
        $this->send('PATCH', "catalog/products/{$id}", body: ['data' => ['type' => 'products', 'id' => (string) $id, 'attributes' => $attributes]], jsonApi: true);
    }

    /**
     * Görseller adresten alınır, iş T-Soft'ta arka planda sürer.
     *
     * Hata YUTULUR ve listing'e yazılır: ürün açılmıştır; istisna fırlatılsaydı
     * kimliği kaydedilmez ve sonraki tur onu yeniden açmaya çalışırdı.
     *
     * @return array<string, mixed>
     */
    private function sendImages(int $productId, Variant $variant): array
    {
        $urls = array_slice(ChannelImages::urlsFor($variant, 'tsoft', $this->connection->id), 0, self::MAX_IMAGES);

        if ($urls === []) {
            return [];
        }

        try {
            $response = $this->send('POST', 'catalog/product-images/-actions/batch-from-url', body: ['images' => array_map(
                static fn (string $url, int $i): array => ['productId' => $productId, 'imageUrl' => $url, 'listNo' => $i + 1],
                $urls,
                array_keys($urls),
            )]);

            return ['tsoft_image_batch_id' => (string) $response->json('data.id')];
        } catch (Throwable $e) {
            Log::warning('tsoft.images_not_sent', [
                'connection' => $this->connection->id,
                'product' => $productId,
                'status' => $e instanceof RequestException ? $e->response->status() : null,
            ]);

            return ['tsoft_images_failed' => true];
        }
    }

    private function variantOf(ListingPayload $payload): Variant
    {
        $variant = TenantContext::runAsSystem(fn (): ?Variant => $payload->listing->loadMissing('variant.product')->variant);

        return $variant ?? throw ListingNotPublishable::because(PublishReason::INVALID_VARIANT, (string) $payload->listing->id);
    }

    private function hasSiblings(Variant $variant): bool
    {
        return TenantContext::runAsSystem(fn (): bool => Variant::query()
            ->where('product_id', $variant->product_id)
            ->whereKeyNot($variant->id)
            ->exists());
    }

    // ------------------------------------------------------------- siparişler

    /**
     * İKİ GEÇİŞ: önce verilen (`placedBetween`), sonra değişen siparişler
     * (`rangeBetween.updatedAt`).
     *
     * Tek geçiş yetmez: hiç değişmemiş siparişin `updatedAt`'i BOŞTUR ve
     * ikinci süzgece takılmaz; iptal edilen eski sipariş de birinciye.
     *
     * Sıralama `id`'dir: `updatedAt`'e göre sıralansaydı tur sürerken
     * değişen sipariş sona kayar ve sayfa sınırındaki sipariş atlanırdı.
     * Süzgeçler Türkiye saatiyle yorumlanır, yanıtlar UTC'dir.
     */
    public function fetchOrders(CarbonInterface $since, ?string $cursor = null): OrderPage
    {
        [$pass, $page] = [...explode(':', $cursor ?? 'p:1', 2), '1'];
        $page = max(1, (int) $page);
        $from = $since->copy()->setTimezone(self::CHANNEL_TIMEZONE);

        $response = $this->get('order/orders', [
            ...$pass === 'u'
                ? ['filter[rangeBetween.updatedAt]' => $from->format('Y-m-d H:i:s').',']
                // Yalnız gün alır; bir saatlik pay gece yarısı sınırı için.
                : ['filter[placedBetween]' => $from->subHour()->format('Y-m-d').','],
            'include' => 'items',
            'sort' => 'id',
            'page[number]' => $page,
            'page[size]' => self::PAGE_SIZE,
        ]);

        $items = [];

        foreach ($this->included($response, 'order-products') as $item) {
            $items[(string) $item['id']] = $item;
        }

        $records = [];

        foreach ($this->records($response) as $order) {
            $record = $this->recordFor($order, $items);

            if ($record !== null) {
                $records[] = $record;
            }
        }

        $next = match (true) {
            self::hasNextPage($response) => "{$pass}:".($page + 1),
            $pass === 'u' => null,
            default => 'u:1',
        };

        return new OrderPage(orders: $records, nextCursor: $next, hasMore: $next !== null);
    }

    /**
     * Siparişin o anki hâli → en fazla bir kayıt.
     *
     * - Tamamlanmamış sipariş (durum 1, ödemesi bitmedi) ALINMAZ.
     * - T-Soft'un pazaryerinden çektiği sipariş (`isMarketplace`) ALINMAZ:
     *   aynı sipariş 34Pazar'a pazaryeri bağlantısından gelir ve stok iki
     *   kez düşerdi.
     * - Bağlantıdan ÖNCE verilmiş ve bizde olmayan sipariş ALINMAZ: satışı
     *   içe aktarılan açılış stoğuna zaten yansımıştır.
     * - İptal yalnız daha önce aldığımız siparişte işlenir.
     * - Kalem iadesi (`quantityRefund`) stok EKLEMEZ: malın depoya döndüğünü
     *   söylemez.
     *
     * @param  array<string, mixed>  $order
     * @param  array<string, array<string, mixed>>  $items
     * @return array<string, mixed>|null
     */
    private function recordFor(array $order, array $items): ?array
    {
        $id = (int) $order['id'];

        if ($id <= 0 || (int) ($order['orderStatus'] ?? 0) === self::STATUS_INCOMPLETE || ($order['isMarketplace'] ?? false) === true) {
            return null;
        }

        $known = $this->alreadyIngested("{$id}:created");

        if ($this->state($order) === 'cancelled') {
            return $known ? ['_kind' => 'cancelled', ...self::withoutPersonalData($order, $items)] : null;
        }

        if ($known) {
            return ['_kind' => 'updated', ...self::withoutPersonalData($order, $items)];
        }

        $placedAt = self::utcDate($order['createdAt'] ?? null);
        $connectedAt = $this->connection->connected_at;

        if ($placedAt !== null && $connectedAt !== null && $placedAt < $connectedAt->toDateTimeImmutable()) {
            return null;
        }

        $record = ['_kind' => 'created', ...self::withoutPersonalData($order, $items)];

        if ($record['items'] === []) {
            // Kalemsiz alınsaydı stok hiç düşmez ve sipariş bir daha okunmazdı.
            $rows = $this->records($this->get("order/orders/{$id}/items"));
            $order['_items'] = array_column($rows, 'id');
            $record = ['_kind' => 'created', ...self::withoutPersonalData($order, array_column($rows, null, 'id'))];
        }

        return $record;
    }

    /**
     * Mağazanın durum numarası → bizim sözcüğümüz (sınıf notu).
     *
     * @param  array<string, mixed>  $order
     */
    private function state(array $order): string
    {
        $status = (string) (int) ($order['orderStatus'] ?? 0);

        return match (true) {
            $status === $this->setting(self::SETTING_CANCELLED_STATUS) => 'cancelled',
            ($order['deliveredAt'] ?? null) !== null => 'delivered',
            $status === $this->setting(self::SETTING_SHIPPED_STATUS) => 'shipped',
            default => 'open',
        };
    }

    /**
     * `{id}:created` · `{id}:cancelled` · `{id}:updated:{durum}`.
     *
     * @param  array<string, mixed>  $order
     */
    public function pollingEventIdFor(array $order): ?string
    {
        $id = (int) ($order['id'] ?? 0);

        if ($id <= 0) {
            return null;
        }

        return match ($order['_kind'] ?? null) {
            'created' => "{$id}:created",
            'cancelled' => "{$id}:cancelled",
            'updated' => "{$id}:updated:".(int) ($order['orderStatus'] ?? 0),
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

        $id = (string) (int) $payload['id'];
        $kind = (string) $payload['_kind'];
        $ref = $message->external_event_id ?? $eventId;
        $updatedAt = self::utcDate($payload['updatedAt'] ?? null);

        if ($kind === 'updated') {
            return new NormalizedOrderEvent(
                type: 'updated',
                externalOrderId: $id,
                externalRef: $ref,
                payload: ['status' => $this->state($payload)],
                occurredAt: $updatedAt,
            );
        }

        $lines = [];

        foreach ((array) ($payload['items'] ?? []) as $line) {
            if (! is_array($line)) {
                continue;
            }

            $variantId = (int) ($line['variantId'] ?? 0);
            $quantity = (int) round((float) ($line['quantity'] ?? 0));
            // KDV dahil BİRİM fiyat; adı "total" ama satır toplamı değil.
            $unit = (float) ($line['totalSalePrice'] ?? 0);

            $lines[] = array_filter([
                'external_line_id' => (string) $line['id'],
                // Varyantta ürün koduna düşülmez (`toRemoteProduct` ile aynı).
                'sku' => trim((string) ($variantId > 0 ? ($line['sku'] ?? '') : ($line['productCode'] ?? ''))),
                'external_variant_id' => (int) ($line['productId'] ?? 0) > 0
                    ? self::externalId((int) $line['productId'], $variantId)
                    : null,
                'title' => trim(($line['productName'] ?? '').' '.($line['variantName'] ?? '')),
                'quantity' => $quantity,
                'unit_price' => self::money($unit),
                'line_total' => self::money($unit * $quantity),
                'amounts_include_vat' => true,
                'vat_rate' => is_numeric($line['taxRate'] ?? null) ? (float) $line['taxRate'] : null,
            ], static fn (mixed $v): bool => $v !== null);
        }

        if ($kind === 'cancelled') {
            return new NormalizedOrderEvent(
                type: 'cancelled',
                externalOrderId: $id,
                externalRef: $ref,
                payload: ['status' => 'cancelled', 'lines' => $lines],
                occurredAt: $updatedAt,
            );
        }

        $placedAt = self::utcDate($payload['createdAt'] ?? null);

        return new NormalizedOrderEvent(
            type: 'created',
            externalOrderId: $id,
            externalRef: $ref,
            payload: [
                'type' => 'created',
                'external_number' => (string) ($payload['orderNumber'] ?? '') ?: $id,
                'status' => $this->state($payload),
                'currency' => self::currencyCode($payload['currency'] ?? null) ?? $this->channelCurrency(),
                'subtotal' => self::money($payload['productsTotal'] ?? 0),
                'shipping_total' => self::money($payload['cargoTotal'] ?? 0),
                'grand_total' => self::money($payload['orderTotal'] ?? 0),
                'lines' => $lines,
                'customer_ref' => [],
            ],
            occurredAt: $placedAt,
            placedAt: $placedAt,
        );
    }

    /** Onay adımı yok; siparişin T-Soft'taki durumuna dokunulmaz. */
    public function acknowledgeOrder(Order $order): AdapterResult
    {
        return AdapterResult::success(['acknowledged' => true]);
    }

    // -------------------------------------------------------------- kargo

    /**
     * Takip numarası + durum tek istekte (`/-actions/status`).
     *
     * ÖNCE OKUNUR: numara yazılıysa istek atılmaz (müşteriye ikinci bildirim
     * gitmesin), iptal edilmiş sipariş yeniden açılmaz, teslim edilmiş
     * siparişin durumu geri çekilmez. `currentStatusId` araya giren panel
     * değişikliğinin ezilmesini önler (409 → yeniden okunur).
     *
     * `/order/shipments` KULLANILMAZ: kargo entegrasyonu açık mağazada
     * gönderi kargo firmasına yeniden iletilebilirdi.
     */
    public function pushFulfillment(Fulfillment $fulfillment): AdapterResult
    {
        $orderId = (string) $fulfillment->order?->external_id;
        $tracking = trim((string) $fulfillment->tracking_number);
        $shippedStatus = $this->setting(self::SETTING_SHIPPED_STATUS);

        if (! ctype_digit($orderId)) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Kargo bildirimi için siparişin kanal kimliği yok.');
        }

        if ($tracking === '') {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'T-Soft için takip numarası boş olamaz.');
        }

        if ($shippedStatus === null || ! ctype_digit($shippedStatus)) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'T-Soft bağlantı ayarlarında "Kargoya verildi durumu" seçilmemiş.');
        }

        try {
            $order = (array) $this->get("order/orders/{$orderId}")->json('data.attributes');
            $state = $this->state($order);

            if ($state === 'cancelled' || (int) ($order['orderStatus'] ?? 0) === self::STATUS_INCOMPLETE) {
                return AdapterResult::failure(ErrorClass::VALIDATION, 'Sipariş T-Soft\'ta iptal edilmiş ya da tamamlanmamış durumda; kargo bildirilmedi.');
            }

            $current = (int) ($order['orderStatus'] ?? 0);
            $shipped = in_array($state, ['shipped', 'delivered'], true);

            if ($shipped && self::key((string) ($order['cargoNumber'] ?? '')) === self::key($tracking)) {
                return AdapterResult::success(['already_shipped' => true]);
            }

            $this->send('POST', "order/orders/{$orderId}/-actions/status", body: array_filter([
                'orderStatusId' => $shipped ? $current : (int) $shippedStatus,
                'currentStatusId' => $current,
                'cargoNumber' => $tracking,
                'cargoCompanyId' => $this->carrierIdFor(trim((string) $fulfillment->carrier)),
            ], static fn (mixed $v): bool => $v !== null));
        } catch (RequestException $e) {
            return match ($e->response->status()) {
                404 => AdapterResult::failure(ErrorClass::NOT_FOUND, 'Sipariş T-Soft\'ta bulunamadı.'),
                403 => AdapterResult::failure(ErrorClass::VALIDATION, 'T-Soft anahtarında sipariş durumu yazma (write_order_status) kapsamı yok. Kapsamı ekle ya da takip numarasını T-Soft panelinden gir.'),
                default => throw $e,
            };
        }

        return AdapterResult::success(['tracking_written' => true]);
    }

    /** @return array<string, string> */
    public function fetchCarriers(): array
    {
        $carriers = [];

        foreach ($this->records($this->get('order/cargo-companies', ['page[size]' => 500])) as $company) {
            if (isset($company['name'])) {
                $carriers[$company['id']] = (string) $company['name'];
            }
        }

        return $carriers;
    }

    /**
     * Firma isteğe bağlıdır: okunamaması (kapsam yok) takip numarasını
     * durdurmaz. Yalnız TEK firma eşleşirse gönderilir; tahmin edilen firma
     * müşteriye yanlış takip adresi verirdi.
     */
    private function carrierIdFor(string $carrier): ?int
    {
        if ($carrier === '') {
            return null;
        }

        try {
            $matches = array_keys(array_filter(
                $this->fetchCarriers(),
                static fn (string $name): bool => self::carrierKey($name) === self::carrierKey($carrier),
            ));
        } catch (Throwable) {
            return null;
        }

        return count($matches) === 1 ? (int) $matches[0] : null;
    }

    // ------------------------------------------------------------------- iç

    private function baseUrl(): string
    {
        $domain = $this->connection->external_account_id ?: $this->setting(self::DOMAIN_KEY);

        // Değer istek ADRESİNE girer: yalnız alan adı.
        if (! is_string($domain) || preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $domain) !== 1) {
            throw new RuntimeException('T-Soft mağaza alan adı tanımsız ya da geçersiz.');
        }

        return 'https://'.strtolower($domain).self::API_ROOT;
    }

    /** @param array<string, mixed> $query */
    private function get(string $resource, array $query = []): Response
    {
        return $this->send('GET', $resource, query: $query);
    }

    /**
     * `Accept` JSON:API olmazsa 406, kaynak yazımında `Content-Type` JSON:API
     * olmazsa 415 döner; `-actions` uçları düz JSON ister.
     *
     * Anahtar yoksa istek ATILMAZ: kimliksiz istek 401 alır ve satıcı
     * "anahtarın yanlış" görürdü.
     *
     * @param  array<string, mixed>|null  $body
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     */
    private function send(string $method, string $resource, ?array $body = null, array $query = [], array $headers = [], bool $jsonApi = false): Response
    {
        if ((string) ($this->secrets()['access_token'] ?? '') === '') {
            throw new RuntimeException('T-Soft erişim anahtarı yok; bağlantıyı yenile.');
        }

        $response = $this->client->request(
            $method,
            $this->baseUrl().'/'.$resource,
            body: $jsonApi ? null : $body,
            query: $query,
            headers: ['Accept' => self::JSON_API, ...$headers],
            raw: $jsonApi ? [json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), self::JSON_API] : null,
        );

        self::ensureSuccessful($response);

        return $response;
    }

    /** 3xx `throw()` ile yükselmez: alan adı değişmiş mağazada yazma "başarılı" görünürdü. */
    private static function ensureSuccessful(Response $response): void
    {
        $response->throw();

        if (! $response->successful()) {
            throw new RequestException($response);
        }
    }

    /**
     * `data` kayıtları düz dizi olarak (`id` + öznitelikler). `data` liste
     * değilse İSTİSNA: boş liste sanılsaydı ürünler "kanalda yok" görünürdü.
     *
     * @return list<array<string, mixed>>
     */
    private function records(Response $response): array
    {
        $data = $response->json('data');

        if (! is_array($data) || ! array_is_list($data)) {
            throw new RuntimeException('T-Soft beklenen listeyi döndürmedi.');
        }

        return self::flatten($data);
    }

    /** @return list<array<string, mixed>> */
    private function included(Response $response, string $type): array
    {
        $included = array_filter(
            (array) $response->json('included'),
            static fn (mixed $row): bool => is_array($row) && self::isType((string) ($row['type'] ?? ''), $type),
        );

        return self::flatten($included);
    }

    /** Görselin `included` tipi belgede yazılı değil (`images` / `product-images`). */
    private static function isType(string $actual, string $wanted): bool
    {
        return $actual === $wanted || ($wanted === 'images' && $actual === 'product-images');
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<array<string, mixed>>
     */
    private static function flatten(array $rows): array
    {
        $out = [];

        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id'])) {
                $out[] = [...(array) ($row['attributes'] ?? []), 'id' => (string) $row['id'], '_items' => array_map(
                    static fn (mixed $ref): string => is_array($ref) ? (string) ($ref['id'] ?? '') : '',
                    array_values((array) ($row['relationships']['items']['data'] ?? [])),
                )];
            }
        }

        return $out;
    }

    /** @return array<string, string> para birimi kimliği → ISO kodu */
    private function currencies(Response $response): array
    {
        $codes = [];

        foreach ($this->included($response, 'currencies') as $row) {
            $code = self::currencyCode($row['code'] ?? null);

            if ($code !== null) {
                $codes[$row['id']] = $code;
            }
        }

        return $codes;
    }

    /**
     * Ürünün para birimi. Kimlik yoksa mağaza varsayılanı; kimlik VAR ama
     * çözülemiyorsa `null` — tahmin edilmez.
     *
     * @param  array<string, mixed>  $product
     * @param  array<string, string>  $currencies
     */
    private function currencyOf(array $product, array $currencies): ?string
    {
        $id = (int) ($product['currencyId'] ?? 0);

        return $id === 0 ? $this->channelCurrency() : ($currencies[(string) $id] ?? null);
    }

    private static function hasNextPage(Response $response): bool
    {
        $next = $response->json('links.next');

        return is_array($next) ? ($next['href'] ?? '') !== '' : is_string($next) && $next !== '';
    }

    private function alreadyIngested(string $eventId): bool
    {
        return TenantContext::runAsSystem(fn (): bool => InboxMessage::query()
            ->where('channel_connection_id', $this->connection->id)
            ->where('external_event_id', $eventId)
            ->exists());
    }

    /**
     * Inbox'a yalnız gereken alanlar yazılır. Kişisel veri kapsamı hiç
     * istenmiyor; anahtara yine de verilmişse ad ve telefon girmesin.
     *
     * @param  array<string, mixed>  $order
     * @param  array<string, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private static function withoutPersonalData(array $order, array $items): array
    {
        $kept = array_intersect_key($order, array_flip([
            'id', 'orderNumber', 'orderStatus', 'currency', 'orderTotal', 'productsTotal', 'cargoTotal',
            'cargoNumber', 'createdAt', 'updatedAt', 'deliveredAt', 'platform',
        ]));

        $kept['items'] = [];

        foreach ($order['_items'] as $itemId) {
            if (isset($items[$itemId])) {
                $kept['items'][] = array_intersect_key($items[$itemId], array_flip([
                    'id', 'productId', 'variantId', 'productName', 'variantName', 'productCode', 'sku',
                    'quantity', 'quantityRefund', 'totalSalePrice', 'taxRate',
                ]));
            }
        }

        return $kept;
    }

    private static function externalId(int $productId, int $variantId): string
    {
        return $variantId > 0 ? "{$productId}-{$variantId}" : (string) $productId;
    }

    /** @return array{0: int, 1: int}|null ürün, varyant (yoksa 0) */
    private static function identity(string $externalId): ?array
    {
        return preg_match('/^([1-9]\d*)(?:-([1-9]\d*))?$/', $externalId, $m) === 1
            ? [(int) $m[1], (int) ($m[2] ?? 0)]
            : null;
    }

    /** Kesirli stok AŞAĞI yuvarlanır: 2,5 metre 3 adet satılamaz. @param array<string, mixed> $row */
    private static function stockOf(array $row): int
    {
        return (int) floor((float) ($row['stock'] ?? 0));
    }

    /**
     * Müşterinin ödediği fiyat, KDV dahil. Sıfır fiyat "yok" sayılır:
     * varyant fiyatı girilmemiş olabilir, 0 TL satılmaz.
     *
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>|null  $variant
     */
    private static function grossOf(array $product, ?array $variant): ?float
    {
        $list = (float) ($variant === null ? ($product['price'] ?? 0) : ($variant['salePrice'] ?? 0));
        $discount = (float) ($variant === null ? ($product['discountPrice'] ?? 0) : ($variant['salePriceDiscount'] ?? 0));
        $net = $discount > 0 && $discount < $list ? $discount : $list;

        return $net > 0 ? $net * self::taxFactor($product) : null;
    }

    /** KDV dahil fiyat → net, dört hane (iki hane kuruş kaydırırdı). @param array<string, mixed> $product */
    private static function net(float $gross, array $product): float
    {
        return round($gross / self::taxFactor($product), 4);
    }

    /** @param array<string, mixed> $product */
    private static function taxFactor(array $product): float
    {
        return 1 + (float) ($product['taxRate'] ?? 0) / 100;
    }

    private static function money(mixed $value): string
    {
        return number_format(round((float) $value, 2), 2, '.', '');
    }

    /** `TL` yazan mağaza da olabilir; ISO karşılığı `TRY`. */
    private static function currencyCode(mixed $raw): ?string
    {
        $code = is_string($raw) ? strtoupper(trim($raw)) : '';

        return match ($code) {
            '' => null,
            'TL' => 'TRY',
            default => $code,
        };
    }

    private static function key(string $value): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', $value));
    }

    /** "Yurtiçi Kargo" ile "YURTICI" aynı firmadır. */
    private static function carrierKey(string $carrier): string
    {
        $ascii = strtr(mb_strtolower(str_replace(['İ', 'I'], 'i', $carrier)), ['ı' => 'i', 'ç' => 'c', 'ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o']);

        return (string) preg_replace('/kargo|[^a-z0-9]/', '', $ascii);
    }

    private static function utcDate(mixed $raw): ?DateTimeImmutable
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable(trim($raw), new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    private function setting(string $key): ?string
    {
        $value = $this->connection->settings[$key] ?? null;

        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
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
