<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\PrestaShop;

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
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Enums\OrderState;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Support\LineFinancials;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Models\SyncOperation;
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
use DateTimeZone;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

/**
 * PrestaShop kanal adapter'ı — mağazanın kendi sunucusundaki Webservice
 * (`{mağaza}/api/`), PrestaShop 1.7 / 8 / 9.
 *
 * Araştırma: `docs/PRESTASHOP-API-NOTLARI.md` (resmî belge + yayınlanmış
 * kaynak kod). Gerçek mağazayla HENÜZ SINANMADI → kanal kapalı doğar.
 *
 * ─────────────────────────────────────────────────────────────────────
 * KİMLİK BİÇİMİ: `12` basit ürün, `12-34` kombinasyon
 * ─────────────────────────────────────────────────────────────────────
 * Ürün ve kombinasyon kimlikleri AYRI sayaçlardır: 34 hem bir ürün hem bir
 * kombinasyon olabilir. Çıplak sayı saklansaydı stok başka ürünün satırına
 * yazılır, kanal 200 döner ve senkron başarılı görünürdü.
 *
 * ─────────────────────────────────────────────────────────────────────
 * PUT TAM DEĞİŞTİRMEDİR
 * ─────────────────────────────────────────────────────────────────────
 * Gönderilmeyen alan silinir. PrestaShop 8+ `PATCH` tanır (yalnız verilen
 * alan yazılır); 1.7'de kayıt OKUNUR, tek alanı değiştirilir, tamamı geri
 * yazılır (`update()`). Okuma başarısızsa yazma yoktur.
 *
 * ─────────────────────────────────────────────────────────────────────
 * WEBHOOK YOK, SİPARİŞ YOKLAMAYLA
 * ─────────────────────────────────────────────────────────────────────
 * Çekirdek webservice olay göndermez. Kısmi iade (`order_slip`) ayrı
 * kayıttır ve siparişin durumunu değiştirmez: stoğa DÖNMEZ (eksik kalır,
 * fazla satış olmaz).
 *
 * Ürün AÇMA (`SupportsCatalog`) yazılmadı; gerekçe notta.
 */
final class PrestaShopAdapter implements ChannelAdapter, DeclaresChannelCurrency, MapsOrderState, SupportsCatalogImport, SupportsFulfillment, SupportsInventory, SupportsOrders, SupportsPricing
{
    use DeclaresRequestQuota;

    /** Webservice kökü — mağaza adresine eklenir. */
    public const API_PATH = '/api';

    /**
     * Kasadaki webservice anahtarı.
     *
     * ⚠️ `api_key` DEĞİL: o ad `ChannelHttpClient`'ın Basic auth çiftlerinde
     * geçer. Burada parola BOŞTUR ve başlığı adapter kurar.
     */
    public const KEY_SECRET = 'webservice_key';

    /** Çok mağazalı kurulumda mağaza kimliği (isteğe bağlı). SIR DEĞİL. */
    public const SHOP_ID_KEY = 'prestashop_shop_id';

    /** Satıcının eklediği iptal / iade durumlarının kimlikleri, virgülle. */
    public const CANCEL_STATES_KEY = 'prestashop_cancel_states';

    public const RETURN_STATES_KEY = 'prestashop_return_states';

    private const PAGE_SIZE = 50;

    private const ORDER_PAGE_SIZE = 50;

    /** Süzgece tek seferde giren kimlik sayısı (adres uzunluğu). */
    private const FILTER_CHUNK = 50;

    /** Kalem başına bir PUT; mağaza satıcının kendi sunucusu. */
    private const MAX_INVENTORY_BATCH = 20;

    private const MAX_PRICE_BATCH = 10;

    /** PUT'ta reddedilen ya da hesaplanan ürün alanları + dokunulmayacak ilişkiler. */
    private const PRODUCT_READ_ONLY = [
        'manufacturer_name', 'quantity', 'new', 'position_in_category', 'type',
        'id_default_image', 'id_default_combination', 'associations',
    ];

    /** Boş dizge yazılırsa 0 sayılan alanlar; gönderilmezse `null` kalır. */
    private const NULLABLE = ['low_stock_threshold'];

    /** Anahtarda açık olması gereken izinler (kaynak => yöntemler). */
    private const REQUIRED_PERMISSIONS = [
        'configurations' => ['get'],
        'currencies' => ['get'],
        'products' => ['get', 'put'],
        'combinations' => ['get', 'put'],
        'product_options' => ['get'],
        'product_option_values' => ['get'],
        'stock_availables' => ['get', 'put'],
        'orders' => ['get'],
        'order_states' => ['get'],
        'order_carriers' => ['get', 'put'],
        'order_histories' => ['post'],
        'carriers' => ['get'],
    ];

    /** @var array<string, string>|null mağaza yapılandırması (örnek ömrü) */
    private ?array $config = null;

    private ?PrestaShopOrderStates $states = null;

    /** @var array<int, string> durum kimliği => adı */
    private array $stateNames = [];

    /** @var array<int, string>|null para birimi kimliği => ISO kodu */
    private ?array $currencies = null;

    /** Yanıt başlığındaki `PSWS-Version`. */
    private ?string $version = null;

    /** Anahtarda PATCH izni yoksa PUT'a dönülür. */
    private bool $patchDenied = false;

    public function __construct(
        private readonly ChannelConnection $connection,
        private readonly ChannelHttpClient $client,
    ) {}

    public function connection(): ChannelConnection
    {
        return $this->connection;
    }

    /** Mağazanın varsayılan para birimi — fiyatlar yalnız onunla yazılır. */
    public function channelCurrency(): ?string
    {
        $id = (int) ($this->config()['PS_CURRENCY_DEFAULT'] ?? 0);

        return $this->currencyCodes()[$id] ?? null;
    }

    // ---------------------------------------------------------------- sağlık

    /**
     * Anahtarın İZİNLERİ ve mağaza ayarları okunur.
     *
     * Kimlik doğru ama izin eksikse bağlantı sağlıklı SAYILMAZ: her stok
     * gönderimi reddedilirdi. Eksik izin ADIYLA söylenir.
     */
    public function healthCheck(): HealthResult
    {
        $startedAt = hrtime(true);

        try {
            $response = $this->send('GET', '');
            $response->throw();

            $missing = self::missingPermissions(PrestaShopXml::permissions($response->body()));

            if ($missing !== []) {
                return HealthResult::unhealthy('PrestaShop webservice anahtarında eksik izin var: '.implode(', ', $missing).'.');
            }

            $this->states();
            $this->timezone();

            if ($this->channelCurrency() === null) {
                return HealthResult::unhealthy('PrestaShop mağazasının varsayılan para birimi okunamadı.');
            }
        } catch (Throwable $e) {
            return HealthResult::unhealthy($e->getMessage());
        }

        return HealthResult::healthy((int) round((hrtime(true) - $startedAt) / 1_000_000));
    }

    /**
     * @param  array<string, list<string>>  $granted
     * @return list<string>
     */
    private static function missingPermissions(array $granted): array
    {
        $missing = [];

        foreach (self::REQUIRED_PERMISSIONS as $resource => $methods) {
            $has = $granted[$resource] ?? [];
            $lacking = array_values(array_diff($methods, $has));

            if ($lacking !== []) {
                $missing[] = $resource.' ('.strtoupper(implode(', ', $lacking)).')';
            }
        }

        return $missing;
    }

    /** Belgede sınır yok; servis mağazanın kendi sunucusunda koşuyor. */
    public function rateLimitProfile(): RateLimitProfile
    {
        $profile = $this->connection->channelType?->rate_limit_profile;

        return is_array($profile) && $profile !== []
            ? RateLimitProfile::fromArray($profile)
            : new RateLimitProfile(requestsPerSecond: 2, burstCapacity: 4, maxConcurrent: 1);
    }

    public function classifyError(Throwable $e): ErrorClass
    {
        if (! $e instanceof RequestException) {
            return ErrorClass::NETWORK;
        }

        $status = $e->response->status();

        return match (true) {
            $status === 429 => ErrorClass::RATE_LIMITED,
            $status === 401, $status === 403 => ErrorClass::AUTHENTICATION,
            $status === 404 => ErrorClass::NOT_FOUND,
            // 503 = webservice kapalı ya da mağaza bakımda; ikisi de geçici.
            $status >= 500 => ErrorClass::SERVER_ERROR,
            $status >= 400 => ErrorClass::VALIDATION,
            default => ErrorClass::SERVER_ERROR,
        };
    }

    /** Webhook yok — imzasız gövde ASLA kabul edilmez. */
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

    public function tokenEndpointFragment(): ?string
    {
        return null;
    }

    // ------------------------------------------------------------ içe aktarma

    /**
     * Ürünler kimlik sırasıyla, ofset imleçle. Kombinasyonlu ürünün her
     * kombinasyonu ayrı satılabilir birimdir; ürünün kendisi satır üretmez.
     *
     * Ek bilgiler (kombinasyon, seçenek adı, stok) sayfa başına toplu
     * sorulur; ürün başına istek yok.
     */
    public function fetchProductPage(?string $cursor = null): RemoteProductPage
    {
        $offset = $cursor === null ? 0 : max(0, (int) $cursor);

        $all = $this->rows('products', [
            'display' => 'full',
            'sort' => '[id_ASC]',
            'limit' => $offset.','.self::PAGE_SIZE,
            'price' => PrestaShopPrice::query(),
        ]);

        // `state=0`: panelde açılıp hiç kaydedilmemiş taslak.
        $products = array_values(array_filter($all, static fn (array $p): bool => (string) ($p['state'] ?? '1') !== '0'));
        $ids = array_map(static fn (array $p): int => (int) $p['id'], $products);

        $combinations = [];

        foreach ($this->rowsWhere('combinations', 'id_product', $ids, ['display' => 'full', 'price' => PrestaShopPrice::query()]) as $combination) {
            $combinations[(int) $combination['id_product']][] = $combination;
        }

        $stocks = $this->stockRows($ids);
        $options = $this->optionNames($combinations);
        $ambiguous = $this->ambiguousReferences($products, $combinations);

        $units = [];

        foreach ($products as $product) {
            $productId = (int) $product['id'];

            foreach ($combinations[$productId] ?? [null] as $combination) {
                $units[] = $this->toRemoteProduct($product, $combination, $stocks, $options, $ambiguous);
            }
        }

        $hasMore = count($all) >= self::PAGE_SIZE;

        return new RemoteProductPage(
            products: $units,
            nextCursor: $hasMore ? (string) ($offset + self::PAGE_SIZE) : null,
            hasMore: $hasMore,
        );
    }

    /** 50'lik sayfayla 10.000 ürün. */
    public function maxImportPages(): int
    {
        return 200;
    }

    /**
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>|null  $combination
     * @param  list<array<string, mixed>>  $stocks
     * @param  array<int, array{0: string, 1: string}>  $options
     * @param  array<string, true>  $ambiguous
     */
    private function toRemoteProduct(array $product, ?array $combination, array $stocks, array $options, array $ambiguous): RemoteProduct
    {
        $productId = (int) $product['id'];
        $attributeId = (int) ($combination['id'] ?? 0);
        $unit = $combination ?? $product;
        $externalId = self::externalId($productId, $attributeId);

        $reference = trim((string) ($unit['reference'] ?? ''));

        // ⚠️ BOŞ YA DA TEKRAR EDEN REFERANS SKU OLAMAZ. İçe aktarma SKU'yla
        // eşler; iki ürün aynı referansı taşısa ikisi TEK varyanta bağlanır
        // ve stokları birbirini ezerdi.
        $sku = $reference === '' || isset($ambiguous[self::referenceKey($reference)])
            ? 'PRE-'.($attributeId > 0 ? 'V'.$attributeId : 'U'.$productId)
            : $reference;

        $picked = [];

        foreach ((array) ($combination['associations']['product_option_values'] ?? []) as $value) {
            [$group, $name] = $options[(int) ($value['id'] ?? 0)] ?? ['', ''];

            if ($group !== '' && $name !== '') {
                $picked[$group] = $name;
            }
        }

        $net = self::unitNet($product, $combination);
        $price = PrestaShopPrice::fromRecord($unit);
        $row = self::stockRow($stocks, $productId, $attributeId, $this->shopId());
        $barcode = trim((string) ($unit['ean13'] ?? ''));
        $brand = trim((string) ($product['manufacturer_name'] ?? ''));
        $title = $this->text($product['name'] ?? null);

        return new RemoteProduct(
            externalId: $externalId,
            sku: $sku,
            title: $title !== '' ? $title : $sku,
            // Oran bilinmiyorsa fiyat BOŞ gelir; KDV hariç tutar fiyat diye yazılmaz.
            price: $price !== null && $net !== null && $net > 0 ? $price->gross($net) : null,
            quantity: is_array($row) ? (int) $row['quantity'] : null,
            description: $this->text($product['description'] ?? null) ?: ($this->text($product['description_short'] ?? null) ?: null),
            brand: $brand !== '' && $brand !== '0' ? $brand : null,
            barcode: $barcode !== '' && $barcode !== '0' ? $barcode : null,
            status: (string) ($product['active'] ?? '0') === '1' ? 'active' : 'inactive',
            images: $this->imageUrls($product, $combination),
            raw: ['product_id' => $productId, 'combination_id' => $attributeId, 'reference' => $reference],
            listingIdentity: [
                'external_id' => $externalId,
                'external_parent_id' => (string) $productId,
            ],
            currency: $this->channelCurrency(),
            options: $picked,
        );
    }

    /**
     * Seçenek değeri kimliği => [grup adı, değer adı].
     *
     * @param  array<int, list<array<string, mixed>>>  $combinations
     * @return array<int, array{0: string, 1: string}>
     */
    private function optionNames(array $combinations): array
    {
        $valueIds = [];

        foreach ($combinations as $group) {
            foreach ($group as $combination) {
                foreach ((array) ($combination['associations']['product_option_values'] ?? []) as $value) {
                    $valueIds[(int) ($value['id'] ?? 0)] = true;
                }
            }
        }

        $values = $this->rowsWhere('product_option_values', 'id', array_keys($valueIds), ['display' => '[id,id_attribute_group,name]']);

        $groupIds = array_map(static fn (array $v): int => (int) ($v['id_attribute_group'] ?? 0), $values);
        $groups = [];

        foreach ($this->rowsWhere('product_options', 'id', $groupIds, ['display' => '[id,name,public_name]']) as $option) {
            $groups[(int) $option['id']] = $this->text($option['public_name'] ?? null) ?: $this->text($option['name'] ?? null);
        }

        $names = [];

        foreach ($values as $value) {
            $names[(int) $value['id']] = [$groups[(int) ($value['id_attribute_group'] ?? 0)] ?? '', $this->text($value['name'] ?? null)];
        }

        return $names;
    }

    /**
     * Mağazada birden çok satılabilir birimin taşıdığı referanslar.
     *
     * Kontrol SAYFAYLA sınırlı değildir: aynı referansın ikizi başka
     * sayfada olabilir. Kombinasyonlu ürünün kendi referansı sayılmaz
     * (satılabilir birim değildir; çoğu mağazada kombinasyonla aynıdır).
     *
     * @param  list<array<string, mixed>>  $products
     * @param  array<int, list<array<string, mixed>>>  $combinations
     * @return array<string, true>
     */
    private function ambiguousReferences(array $products, array $combinations): array
    {
        $owners = [];
        $references = [];

        $collect = function (array $record, string $owner) use (&$owners, &$references): void {
            $reference = trim((string) ($record['reference'] ?? ''));

            if ($reference !== '') {
                $owners[self::referenceKey($reference)][$owner] = true;
                $references[] = $reference;
            }
        };

        foreach ($products as $product) {
            $own = $combinations[(int) $product['id']] ?? [];

            if ($own === []) {
                $collect($product, 'U'.(int) $product['id']);
            }

            foreach ($own as $combination) {
                $collect($combination, 'V'.(int) $combination['id']);
            }
        }

        // Süzgeç söz dizimini bozan karakter taşıyan referans sorulamaz;
        // onlar yalnız sayfa içinde karşılaştırılır.
        $askable = array_values(array_unique(array_filter(
            $references,
            static fn (string $r): bool => preg_match('/^[\p{L}\p{N} ._\/#-]+$/u', $r) === 1,
        )));

        foreach ($this->rowsWhere('combinations', 'reference', $askable, ['display' => '[id,reference]']) as $row) {
            $collect($row, 'V'.(int) $row['id']);
        }

        foreach ($this->rowsWhere('products', 'reference', $askable, ['display' => '[id,reference,cache_default_attribute]']) as $row) {
            if ((int) ($row['cache_default_attribute'] ?? 0) === 0 && ! isset($combinations[(int) $row['id']])) {
                $collect($row, 'U'.(int) $row['id']);
            }
        }

        return array_map(static fn (): bool => true, array_filter($owners, static fn (array $o): bool => count($o) > 1));
    }

    private static function referenceKey(string $reference): string
    {
        return mb_strtolower(trim($reference));
    }

    /**
     * Görsel adresleri `img/p/{rakam/rakam/…}/{kimlik}.jpg`.
     *
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>|null  $combination
     * @return list<string>
     */
    private function imageUrls(array $product, ?array $combination): array
    {
        $ids = [
            ...array_column((array) ($combination['associations']['images'] ?? []), 'id'),
            $product['id_default_image'] ?? 0,
            ...array_column((array) ($product['associations']['images'] ?? []), 'id'),
        ];
        $root = preg_replace('#'.preg_quote(self::API_PATH, '#').'$#', '', $this->baseUrl());

        $urls = [];

        foreach ($ids as $id) {
            if ((int) $id > 0) {
                $urls[] = $root.'/img/p/'.implode('/', str_split((string) (int) $id)).'/'.(int) $id.'.jpg';
            }
        }

        return array_values(array_unique($urls));
    }

    // ---------------------------------------------------------------- stok

    /**
     * MUTLAK stok — `stock_availables` kaydının TAMAMI geri yazılır.
     *
     * Satır (ürün, kombinasyon) çiftiyle bulunur; kimliği ürün kimliği
     * DEĞİLDİR. Satır bulunamayan ya da belirsiz kalem tek başına düşer.
     */
    public function pushInventory(InventoryPushBatch $batch): AdapterResult
    {
        if ($batch->isEmpty()) {
            return AdapterResult::success(['pushed' => 0]);
        }

        $items = $batch->toArray();
        $stocks = $this->stockRows(array_map(static fn (array $i): int => self::parseId($i['external_id'])[0] ?? 0, $items));

        return $this->eachItem($items, $batch->operations(), function (array $item) use ($stocks): ?string {
            $key = self::parseId($item['external_id']);

            if ($key === null) {
                return 'PrestaShop ürün kimliği tanınmadı; ürünü kanaldan yeniden içe aktar.';
            }

            $row = self::stockRow($stocks, $key[0], $key[1], $this->shopId());

            if (is_string($row)) {
                return $row;
            }

            $fields = array_filter($row, static fn (mixed $v): bool => $v === null || is_scalar($v));

            return $this->itemError($this->send(
                'PUT',
                'stock_availables/'.(int) $row['id'],
                xml: PrestaShopXml::build('stock_available', [...$fields, 'quantity' => (int) $item['quantity']]),
            ));
        });
    }

    public function maxInventoryBatchSize(): int
    {
        return self::MAX_INVENTORY_BATCH;
    }

    /** @param list<Listing> $listings */
    public function fetchInventory(array $listings): RemoteInventorySnapshot
    {
        $keys = self::listingKeys($listings);
        $stocks = $this->stockRows(array_column($keys, 0));
        $quantities = [];

        foreach ($keys as $externalId => [$productId, $attributeId]) {
            $row = self::stockRow($stocks, $productId, $attributeId, $this->shopId());

            if (is_array($row)) {
                $quantities[$externalId] = (int) $row['quantity'];
            }
        }

        return new RemoteInventorySnapshot($quantities, new DateTimeImmutable);
    }

    /**
     * @param  list<int>  $productIds
     * @return list<array<string, mixed>>
     */
    private function stockRows(array $productIds): array
    {
        return $this->rowsWhere('stock_availables', 'id_product', $productIds, ['display' => 'full']);
    }

    /**
     * (ürün, kombinasyon) çiftinin stok satırı ya da bulunamama sebebi.
     *
     * ⚠️ İLK SATIRA DÜŞÜLMEZ. Basit sanılan ürünün kombinasyon satırı varsa
     * 0 numaralı satır ürün TOPLAMIDIR; ona yazmak kombinasyon stoklarını
     * toplamla çelişir bırakırdı.
     *
     * @param  list<array<string, mixed>>  $stocks
     * @return array<string, mixed>|string
     */
    private static function stockRow(array $stocks, int $productId, int $attributeId, ?int $shopId): array|string
    {
        $own = array_values(array_filter($stocks, static fn (array $r): bool => (int) ($r['id_product'] ?? 0) === $productId));

        if ($attributeId === 0 && array_filter($own, static fn (array $r): bool => (int) ($r['id_product_attribute'] ?? 0) > 0) !== []) {
            return 'Ürün PrestaShop\'ta artık kombinasyonlu; kanaldan yeniden içe aktar.';
        }

        $rows = array_values(array_filter($own, static fn (array $r): bool => (int) ($r['id_product_attribute'] ?? 0) === $attributeId));

        if (count($rows) > 1 && $shopId !== null) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => (int) ($r['id_shop'] ?? 0) === $shopId));
        }

        return match (count($rows)) {
            1 => is_numeric($rows[0]['quantity'] ?? null) && (int) ($rows[0]['id'] ?? 0) > 0
                ? $rows[0]
                : 'PrestaShop stok kaydı okunamadı.',
            0 => 'Ürünün PrestaShop\'ta stok kaydı yok; ürün silinmiş olabilir.',
            default => 'Ürünün birden çok mağazada stok kaydı var; bağlantı ayarına mağaza kimliğini yaz.',
        };
    }

    // --------------------------------------------------------------- fiyat

    /**
     * MUTLAK fiyat, KDV hariç.
     *
     * - Basit ürün: `products.price`.
     * - Kombinasyon: yalnız `combinations.price` (ürün fiyatına EKLENEN
     *   fark). Ürünün taban fiyatına dokunulmaz; dokunulsaydı kardeş
     *   kombinasyonların hepsinin fiyatı kayardı.
     *
     * Kampanya (`specific_prices`) ne okunur ne yazılır.
     */
    public function pushPrices(PricePushBatch $batch): AdapterResult
    {
        if ($batch->isEmpty()) {
            return AdapterResult::success(['pushed' => 0]);
        }

        [$products, $combinations, $combined] = $this->priceRecords(array_column($batch->items, 'external_id'));

        return $this->eachItem($batch->items, $batch->operations(), function (array $item) use ($products, $combinations, $combined): ?string {
            [$productId, $attributeId] = self::parseId($item['external_id']) ?? [0, 0];
            $product = $products[$productId] ?? null;
            $combination = $attributeId > 0 ? ($combinations[$attributeId] ?? null) : null;

            if ($product === null || ($attributeId > 0 && (int) ($combination['id_product'] ?? 0) !== $productId)) {
                return 'Ürün PrestaShop\'ta bulunamadı.';
            }

            if ($attributeId === 0 && isset($combined[$productId])) {
                return 'Ürün PrestaShop\'ta artık kombinasyonlu; kanaldan yeniden içe aktar.';
            }

            $net = PrestaShopPrice::fromRecord($combination ?? $product)?->net((string) $item['price']);

            if ($net === null || ! is_numeric($product['price'] ?? null)) {
                return 'PrestaShop ürünün KDV oranını vermedi; yanlış fiyat yazmamak için gönderilmedi. Ürünün vergi kuralını ve fiyatını PrestaShop\'ta kontrol et.';
            }

            $response = $combination === null
                ? $this->update('products', 'product', $productId, ['price' => self::decimal($net)], self::PRODUCT_READ_ONLY)
                : $this->update('combinations', 'combination', $attributeId, ['price' => self::decimal($net - (float) $product['price'])], ['associations']);

            return $this->itemError($response);
        });
    }

    public function maxPriceBatchSize(): int
    {
        return self::MAX_PRICE_BATCH;
    }

    /** @param list<Listing> $listings */
    public function fetchPrices(array $listings): RemotePriceSnapshot
    {
        $keys = self::listingKeys($listings);
        [$products, $combinations, $combined] = $this->priceRecords(array_map('strval', array_keys($keys)));
        $prices = [];

        foreach ($keys as $externalId => [$productId, $attributeId]) {
            $product = $products[$productId] ?? null;
            $combination = $attributeId > 0 ? ($combinations[$attributeId] ?? null) : null;

            if ($product === null
                || ($attributeId > 0 && (int) ($combination['id_product'] ?? 0) !== $productId)
                || ($attributeId === 0 && isset($combined[$productId]))) {
                continue;
            }

            $net = self::unitNet($product, $combination);
            $price = PrestaShopPrice::fromRecord($combination ?? $product);

            if ($price !== null && $net !== null) {
                $prices[$externalId] = $price->gross($net);
            }
        }

        return new RemotePriceSnapshot($prices, new DateTimeImmutable);
    }

    /**
     * @param  list<string>  $externalIds
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>, 2: array<int, true>}
     *                                                                                                              ürünler, kombinasyonlar, kombinasyonu olan ürün kimlikleri
     */
    private function priceRecords(array $externalIds): array
    {
        $keys = array_filter(array_map(self::parseId(...), $externalIds));
        $productIds = array_column($keys, 0);
        $attributeIds = array_values(array_filter(array_column($keys, 1)));
        $simpleIds = array_column(array_filter($keys, static fn (array $k): bool => $k[1] === 0), 0);

        $products = array_column(
            $this->rowsWhere('products', 'id', $productIds, ['display' => self::priceDisplay('id,price'), 'price' => PrestaShopPrice::query()]),
            null,
            'id',
        );
        $combinations = array_column(
            $this->rowsWhere('combinations', 'id', $attributeIds, ['display' => self::priceDisplay('id,id_product,price'), 'price' => PrestaShopPrice::query()]),
            null,
            'id',
        );
        $combined = array_fill_keys(array_map(
            static fn (array $c): int => (int) $c['id_product'],
            $this->rowsWhere('combinations', 'id_product', $simpleIds, ['display' => '[id,id_product]']),
        ), true);

        return [$products, $combinations, $combined];
    }

    private static function priceDisplay(string $fields): string
    {
        return '['.$fields.','.implode(',', array_keys(PrestaShopPrice::query())).']';
    }

    /**
     * Satılabilir birimin KDV hariç liste fiyatı: ürün + kombinasyon farkı.
     *
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>|null  $combination
     */
    private static function unitNet(array $product, ?array $combination): ?float
    {
        $impact = $combination === null ? 0 : ($combination['price'] ?? null);

        return is_numeric($product['price'] ?? null) && is_numeric($impact)
            ? (float) $product['price'] + (float) $impact
            : null;
    }

    // ------------------------------------------------------------- siparişler

    /**
     * Güncellenme tarihine göre (`date_upd`), kimlik sırasıyla.
     *
     * ⚠️ TARİH SÜZGECİ MAĞAZA SAATİNDEDİR. PrestaShop tarihleri dilimsiz,
     * kendi saatinde yazar. UTC gönderilseydi Türkiye mağazasında pencere üç
     * saat geriye, ABD mağazasında İLERİYE kayar ve siparişler hiç
     * görülmezdi. Dilim okunamazsa tur istisnayla biter, imleç ilerlemez.
     */
    public function fetchOrders(CarbonInterface $since, ?string $cursor = null): OrderPage
    {
        $offset = $cursor === null ? 0 : max(0, (int) $cursor);
        $states = $this->states();

        $query = [
            'display' => 'full',
            'date' => 1,
            'filter[date_upd]' => '['.self::storeTime($since, $this->timezone(), new DateTimeImmutable).',2099-12-31 23:59:59]',
            'sort' => '[id_ASC]',
            'limit' => $offset.','.self::ORDER_PAGE_SIZE,
        ];

        if ($this->shopId() !== null) {
            $query['filter[id_shop]'] = '['.$this->shopId().']';
        }

        $orders = $this->rows('orders', $query);
        $records = [];

        foreach ($orders as $order) {
            if (($record = $this->orderRecord($order, $states)) !== null) {
                $records[] = $record;
            }
        }

        $hasMore = count($orders) >= self::ORDER_PAGE_SIZE;

        return new OrderPage(
            orders: $records,
            nextCursor: $hasMore ? (string) ($offset + self::ORDER_PAGE_SIZE) : null,
            hasMore: $hasMore,
        );
    }

    /**
     * Sorgu başlangıcı, mağaza saatinde.
     *
     * Yaz saatinden çıkarken yerel saat bir saat GERİ alınır: önceki turun
     * "02:50"si, şimdi yazılan "02:10"dan büyüktür. Fark kadar geriye gidilir;
     * fazladan gelen sipariş olay kimliğiyle elenir.
     */
    public static function storeTime(CarbonInterface $since, DateTimeZone $zone, DateTimeImmutable $now): string
    {
        $shift = max(0, $zone->getOffset($since->toDateTimeImmutable()) - $zone->getOffset($now));

        return $since->copy()->subSeconds($shift)->setTimezone($zone)->format('Y-m-d H:i:s');
    }

    /**
     * Inbox'a yazılacak kayıt. Kişisel veri (müşteri, adres, not) GİRMEZ.
     *
     * İptal/iade yalnız sipariş daha önce alındıysa üretilir: iki tur
     * arasında verilip iptal edilen siparişin stoğu hiç düşülmemiştir, geri
     * eklemek bakiyeyi şişirirdi.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>|null
     */
    private function orderRecord(array $order, PrestaShopOrderStates $states): ?array
    {
        $id = (int) ($order['id'] ?? 0);
        $state = (int) ($order['current_state'] ?? 0);

        // `current_state=0`: sipariş henüz kuruluyor (durumu yazılmadı).
        if ($id <= 0 || $state <= 0) {
            return null;
        }

        $kind = $states->stockReturn($state);

        if ($kind !== null && ! $this->alreadyIngested($id)) {
            return null;
        }

        $rows = [];

        foreach ((array) ($order['associations']['order_rows'] ?? []) as $row) {
            if (is_array($row)) {
                $rows[] = array_intersect_key($row, array_flip([
                    'id', 'product_id', 'product_attribute_id', 'product_quantity', 'product_name',
                    'product_reference', 'unit_price_tax_incl', 'unit_price_tax_excl',
                ]));
            }
        }

        $keep = ['id', 'reference', 'current_state', 'date_add', 'date_upd', 'total_paid_tax_incl', 'total_paid_tax_excl',
            'total_products_wt', 'total_shipping_tax_incl', 'total_discounts_tax_incl'];

        return [
            ...array_intersect_key($order, array_flip($keep)),
            'order_rows' => $rows,
            '_kind' => $kind ?? ($this->orderExists($id) ? 'updated' : 'created'),
            '_canonical' => $states->canonical($state),
            '_state_name' => $this->stateNames[$state] ?? null,
            '_currency' => $this->currencyCodes()[(int) ($order['id_currency'] ?? 0)] ?? null,
            '_timezone' => $this->timezone()->getName(),
        ];
    }

    /** @param array<string, mixed> $order */
    public function pollingEventIdFor(array $order): ?string
    {
        $id = (int) ($order['id'] ?? 0);
        $state = (int) ($order['current_state'] ?? 0);

        return $id > 0 && $state > 0 ? "{$id}:{$state}" : null;
    }

    public function parseOrderEvent(InboxMessage $message): ?NormalizedOrderEvent
    {
        /** @var array<string, mixed> $payload */
        $payload = is_array($message->payload) ? $message->payload : [];
        $id = (int) ($payload['id'] ?? 0);
        $kind = $payload['_kind'] ?? null;
        $ref = $this->pollingEventIdFor($payload);

        if ($ref === null || ! in_array($kind, ['created', 'updated', 'cancelled', 'returned'], true)) {
            return null;
        }

        $rows = array_values(array_filter((array) ($payload['order_rows'] ?? []), 'is_array'));
        $boundSkus = $this->boundSkus($rows);
        $discounted = (float) ($payload['total_discounts_tax_incl'] ?? 0) > 0;
        $lines = [];

        foreach ($rows as $row) {
            $quantity = (int) ($row['product_quantity'] ?? 0);
            $externalId = self::externalId((int) ($row['product_id'] ?? 0), (int) ($row['product_attribute_id'] ?? 0));
            $unit = self::money($row['unit_price_tax_incl'] ?? 0);
            $total = self::money((float) ($row['unit_price_tax_incl'] ?? 0) * $quantity);
            $vat = self::money(((float) ($row['unit_price_tax_incl'] ?? 0) - (float) ($row['unit_price_tax_excl'] ?? 0)) * $quantity);

            $lines[] = [
                'external_line_id' => (string) ($row['id'] ?? ''),
                // ⚠️ BAĞLI KİMLİK REFERANSTAN ÖNCE GELİR: referans mağazada
                // tekil değildir ve çekirdek önce SKU'ya bakar.
                'sku' => $boundSkus[$externalId] ?? trim((string) ($row['product_reference'] ?? '')),
                'external_variant_id' => $externalId,
                'title' => (string) ($row['product_name'] ?? ''),
                'quantity' => $quantity,
                'unit_price' => $unit,
                'line_total' => $total,
                // Sepet indirimi sipariş düzeyindedir, satıra dağıtılmaz; o
                // siparişte satırın neti BİLİNMEZ ve yazılmaz.
                ...LineFinancials::from(
                    gross: $total,
                    net: $discounted ? null : $total,
                    vatAmount: $discounted ? null : $vat,
                    includesVat: true,
                    source: ['gross' => 'unit_price_tax_incl'],
                ),
            ];
        }

        $zone = new DateTimeZone((string) ($payload['_timezone'] ?? 'UTC'));
        $placedAt = self::storeDate($payload['date_add'] ?? null, $zone);
        $updatedAt = self::storeDate($payload['date_upd'] ?? null, $zone);

        $status = [
            'status' => (string) ($payload['_state_name'] ?? '') ?: 'Durum '.(int) $payload['current_state'],
            'canonical' => $payload['_canonical'] ?? null,
        ];

        if ($kind === 'cancelled' || $kind === 'returned') {
            return new NormalizedOrderEvent(
                type: $kind,
                externalOrderId: (string) $id,
                externalRef: $ref,
                payload: [...$status, 'lines' => $lines],
                occurredAt: $updatedAt,
            );
        }

        $paid = (float) ($payload['total_paid_tax_incl'] ?? 0);

        return new NormalizedOrderEvent(
            type: $kind,
            externalOrderId: (string) $id,
            externalRef: $ref,
            payload: [
                'type' => $kind,
                ...$status,
                'external_number' => (string) ($payload['reference'] ?? '') ?: (string) $id,
                'currency' => $payload['_currency'] ?? $this->channelCurrency(),
                'subtotal' => self::money($payload['total_products_wt'] ?? 0),
                'shipping_total' => self::money($payload['total_shipping_tax_incl'] ?? 0),
                'tax_total' => self::money($paid - (float) ($payload['total_paid_tax_excl'] ?? $paid)),
                'grand_total' => self::money($paid),
                'lines' => $lines,
                'customer_ref' => [],
            ],
            occurredAt: $kind === 'created' ? $placedAt : $updatedAt,
            placedAt: $placedAt,
        );
    }

    /**
     * Kanonik durum (ADR-001) — durumun ADINDAN değil, yoklama anında
     * mağaza yapılandırmasından çözülen anlamından.
     */
    public function orderStateFor(NormalizedOrderEvent $event): ?OrderState
    {
        $canonical = $event->payload['canonical'] ?? null;

        return is_string($canonical) ? OrderState::tryFrom($canonical) : null;
    }

    /** PrestaShop'ta siparişi "üstlenme" adımı yok. */
    public function acknowledgeOrder(Order $order): AdapterResult
    {
        return AdapterResult::success(['acknowledged' => true]);
    }

    /**
     * Satırların bağlı olduğu varyantların SKU'ları (bu bağlantının bağları).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private function boundSkus(array $rows): array
    {
        $ids = array_map(static fn (array $r): string => self::externalId((int) ($r['product_id'] ?? 0), (int) ($r['product_attribute_id'] ?? 0)), $rows);

        return TenantContext::runAsSystem(fn (): array => Listing::query()
            ->where('channel_connection_id', $this->connection->id)
            ->whereIn('external_id', $ids)
            ->with('variant:id,sku')
            ->get()
            ->filter(static fn (Listing $l): bool => (string) $l->variant?->sku !== '')
            ->mapWithKeys(static fn (Listing $l): array => [(string) $l->external_id => (string) $l->variant->sku])
            ->all());
    }

    private function alreadyIngested(int $orderId): bool
    {
        return $this->orderExists($orderId) || TenantContext::runAsSystem(fn (): bool => InboxMessage::query()
            ->where('channel_connection_id', $this->connection->id)
            ->where('external_event_id', 'like', $orderId.':%')
            ->exists());
    }

    private function orderExists(int $orderId): bool
    {
        return TenantContext::runAsSystem(fn (): bool => Order::query()
            ->where('channel_connection_id', $this->connection->id)
            ->where('external_id', (string) $orderId)
            ->exists());
    }

    // -------------------------------------------------------------- kargo

    /**
     * Takip numarası `order_carriers`'a, "kargoda" durumu `order_histories`'e.
     *
     * Önce okunur, yalnız eksik adım atılır: yanıtı kaybolan iş yeniden
     * denendiğinde ikinci durum kaydı açılmaz. `sendemail` GÖNDERİLMEZ →
     * PrestaShop müşteriye e-posta atmaz (belge: yalnız açıkça istenirse).
     */
    public function pushFulfillment(Fulfillment $fulfillment): AdapterResult
    {
        $orderId = (int) $fulfillment->order?->external_id;

        if ($orderId <= 0) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Kargo bildirimi için siparişin kanal kimliği yok.');
        }

        $tracking = trim((string) $fulfillment->tracking_number);

        if ($tracking === '') {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'PrestaShop için takip numarası boş olamaz.');
        }

        $order = $this->rowsWhere('orders', 'id', [$orderId], ['display' => '[id,current_state]'])[0] ?? null;

        if ((int) ($order['id'] ?? 0) !== $orderId) {
            return AdapterResult::failure(ErrorClass::NOT_FOUND, 'Sipariş PrestaShop\'ta bulunamadı.');
        }

        $states = $this->states();
        $state = (int) ($order['current_state'] ?? 0);

        if ($states->stockReturn($state) !== null) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Sipariş PrestaShop\'ta iptal ya da iade durumunda; kargo bildirilmedi.');
        }

        // Kargosuz (sanal) siparişte kayıt yoktur; birden çoksa en yenisi.
        $carriers = $this->rowsWhere('order_carriers', 'id_order', [$orderId], ['display' => '[id,id_order,tracking_number]']);
        usort($carriers, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);
        $carrier = $carriers[0] ?? null;

        if ((int) ($carrier['id_order'] ?? 0) !== $orderId) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Siparişin PrestaShop\'ta kargo kaydı yok; takip numarası yazılamadı.');
        }

        $written = false;

        if (trim((string) ($carrier['tracking_number'] ?? '')) !== $tracking) {
            $error = $this->itemError($this->update('order_carriers', 'order_carrier', (int) $carrier['id'], ['tracking_number' => $tracking], ['associations']));

            if ($error !== null) {
                return AdapterResult::failure(ErrorClass::VALIDATION, $error);
            }

            $written = true;
        }

        if ($states->isShipped($state)) {
            return AdapterResult::success(['tracking_written' => $written, 'already_shipped' => true]);
        }

        $shipping = $states->shippingState();

        if ($shipping === null) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'PrestaShop\'ta "kargoda" durumu tanımlı değil; takip numarası yazıldı, durum değişmedi.');
        }

        $error = $this->itemError($this->send('POST', 'order_histories', xml: PrestaShopXml::build('order_history', [
            'id_order' => $orderId,
            'id_order_state' => $shipping,
        ])));

        return $error !== null
            ? AdapterResult::failure(ErrorClass::VALIDATION, $error)
            : AdapterResult::success(['tracking_written' => $written]);
    }

    /** @return array<string, string> */
    public function fetchCarriers(): array
    {
        $carriers = [];

        foreach ($this->rows('carriers', ['display' => '[id,name]', 'filter[deleted]' => '[0]', 'filter[active]' => '[1]']) as $carrier) {
            $name = trim((string) ($carrier['name'] ?? ''));

            // "0" PrestaShop'ta "mağazanın kendi adı" demektir.
            if ($name !== '' && $name !== '0') {
                $carriers[(string) (int) $carrier['id']] = $name;
            }
        }

        return $carriers;
    }

    // ------------------------------------------------------ mağaza ayarları

    private function states(): PrestaShopOrderStates
    {
        if ($this->states !== null) {
            return $this->states;
        }

        $config = $this->config();

        // İptal durumu bilinmeden sipariş okunmaz: iptal "güncelleme"
        // sanılır, olay kimliği yanar ve stok bir daha geri dönmezdi.
        if ((int) ($config['PS_OS_CANCELED'] ?? 0) <= 0) {
            throw new RuntimeException('PrestaShop iptal durumu (PS_OS_CANCELED) okunamadı.');
        }

        $flags = [];

        foreach ($this->rows('order_states', ['display' => '[id,name,paid,shipped]']) as $state) {
            $flags[(int) $state['id']] = $state;
            $this->stateNames[(int) $state['id']] = $this->text($state['name'] ?? null);
        }

        return $this->states = new PrestaShopOrderStates(
            $config,
            $flags,
            $this->idList(self::CANCEL_STATES_KEY),
            $this->idList(self::RETURN_STATES_KEY),
        );
    }

    /**
     * Mağaza yapılandırması. Çok mağazada aynı ad birden çok satırda gelir:
     * bizim mağazanın satırı, yoksa genel satır geçerlidir.
     *
     * @return array<string, string>
     */
    private function config(): array
    {
        if ($this->config !== null) {
            return $this->config;
        }

        $names = [...PrestaShopOrderStates::CONFIG_KEYS, 'PS_TIMEZONE', 'PS_CURRENCY_DEFAULT', 'PS_LANG_DEFAULT', 'PS_SHOP_DEFAULT'];

        $rows = $this->rows('configurations', [
            'display' => '[id,name,value,id_shop,id_shop_group]',
            'filter[name]' => '['.implode('|', $names).']',
        ]);

        $pick = static function (?int $shopId) use ($rows): array {
            $values = [];
            $rank = [];

            foreach ($rows as $row) {
                $shop = (int) ($row['id_shop'] ?? 0);
                $own = $shop > 0 && $shop === $shopId;

                if ($shop > 0 && ! $own) {
                    continue;
                }

                $score = $own ? 2 : ((int) ($row['id_shop_group'] ?? 0) === 0 ? 1 : 0);
                $name = (string) ($row['name'] ?? '');

                if ($score >= ($rank[$name] ?? -1)) {
                    $rank[$name] = $score;
                    $values[$name] = trim((string) ($row['value'] ?? ''));
                }
            }

            return $values;
        };

        return $this->config = $pick($this->shopId() ?? ((int) ($pick(null)['PS_SHOP_DEFAULT'] ?? 0) ?: null));
    }

    private function timezone(): DateTimeZone
    {
        try {
            return new DateTimeZone($this->config()['PS_TIMEZONE'] ?? '');
        } catch (RequestException $e) {
            throw $e;
        } catch (Throwable) {
            throw new RuntimeException('PrestaShop mağazasının saat dilimi (PS_TIMEZONE) okunamadı.');
        }
    }

    /** @return array<int, string> */
    private function currencyCodes(): array
    {
        if ($this->currencies === null) {
            $codes = [];

            foreach ($this->rows('currencies', ['display' => '[id,iso_code]']) as $currency) {
                $code = strtoupper(trim((string) ($currency['iso_code'] ?? '')));

                if (preg_match('/^[A-Z]{3}$/', $code) === 1) {
                    $codes[(int) $currency['id']] = $code;
                }
            }

            $this->currencies = $codes;
        }

        return $this->currencies;
    }

    /** Çok dilli alan: tek dilde düz metin, çok dilde `[{id, value}]`. */
    private function text(mixed $value): string
    {
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        $default = (int) ($this->config()['PS_LANG_DEFAULT'] ?? 0);
        $first = '';

        foreach ((array) $value as $entry) {
            $text = is_array($entry) && is_scalar($entry['value'] ?? null) ? trim((string) $entry['value']) : '';

            if ($text !== '' && (int) ($entry['id'] ?? 0) === $default) {
                return $text;
            }

            $first = $first !== '' ? $first : $text;
        }

        return $first;
    }

    private function shopId(): ?int
    {
        $id = (int) ($this->connection->settings[self::SHOP_ID_KEY] ?? 0);

        return $id > 0 ? $id : null;
    }

    /** @return list<int> */
    private function idList(string $key): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) ($this->connection->settings[$key] ?? '')))));
    }

    // ------------------------------------------------------------------- iç

    /**
     * Liste okuma. Başarısız ya da beklenmeyen yanıt BOŞ LİSTE SAYILMAZ:
     * "okuyamadım" ile "yok" karışsaydı yazma yanlış dayanakla yapılırdı.
     *
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    private function rows(string $resource, array $query): array
    {
        $response = $this->send('GET', $resource, $query);
        $response->throw();

        $json = $response->json();

        // Boş liste `[]` döner (kaynak adı olmadan).
        if ($json === []) {
            return [];
        }

        $rows = is_array($json) ? ($json[$resource] ?? null) : null;

        if (! is_array($rows)) {
            throw new RuntimeException("PrestaShop {$resource} yanıtı beklenen biçimde değil.");
        }

        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * `filter[alan]=[a|b|c]` — parçalar hâlinde. Değer yoksa istek ATILMAZ:
     * süzgeçsiz sorgu bütün tabloyu getirirdi.
     *
     * @param  list<int|string>  $values
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    private function rowsWhere(string $resource, string $field, array $values, array $query): array
    {
        $values = array_values(array_unique(array_filter($values)));
        $rows = [];

        foreach (array_chunk($values, self::FILTER_CHUNK) as $chunk) {
            array_push($rows, ...$this->rows($resource, [...$query, "filter[{$field}]" => '['.implode('|', $chunk).']']));
        }

        return $rows;
    }

    /**
     * Tek kaydın verilen alanlarını değiştirir (sınıf notu: PUT tam
     * değiştirmedir).
     *
     * @param  array<string, scalar>  $changes
     * @param  list<string>  $drop
     */
    private function update(string $resource, string $node, int $id, array $changes, array $drop): Response
    {
        $endpoint = "{$resource}/{$id}";

        if (! $this->patchDenied && version_compare($this->version ?? '0', '8.0.0', '>=')) {
            $response = $this->send('PATCH', $endpoint, xml: PrestaShopXml::build($node, ['id' => $id, ...$changes]));

            // 405: anahtarda PATCH kutusu işaretli değil → oku-birleştir-yaz.
            if ($response->status() !== 405) {
                return $response;
            }

            $this->patchDenied = true;
        }

        $current = $this->send('GET', $endpoint, json: false);

        if ($current->failed()) {
            return $current;
        }

        return $this->send('PUT', $endpoint, xml: PrestaShopXml::merge($current->body(), $node, $changes, $drop, self::NULLABLE));
    }

    /**
     * Kalemleri sırayla işler; `$push` hata metni dönerse yalnız o kalem düşer.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<SyncOperation>  $operations
     * @param  callable(array<string, mixed>): ?string  $push
     */
    private function eachItem(array $items, array $operations, callable $push): AdapterResult
    {
        $operationByListing = [];

        foreach ($operations as $operation) {
            $operationByListing[(string) $operation->entity_id] = $operation->id;
        }

        $failed = [];
        $orphanError = null;

        foreach ($items as $item) {
            $error = $push($item);

            if ($error === null) {
                continue;
            }

            $operationId = $operationByListing[(string) $item['listing_id']] ?? null;

            if ($operationId === null) {
                $orphanError ??= $error;
            } else {
                $failed[$operationId] = $error;
            }
        }

        // Operasyonu bilinmeyen kalemin hatası yutulmaz.
        if ($orphanError !== null) {
            return AdapterResult::failure(ErrorClass::VALIDATION, $orphanError);
        }

        return $failed === []
            ? AdapterResult::success(['pushed' => count($items)])
            : AdapterResult::partial($failed, ['pushed' => count($items) - count($failed)], ErrorClass::VALIDATION);
    }

    /**
     * Kalemin kendi hatası mı, bağlantının hatası mı?
     *
     * Kimlik, kota ve sunucu hatası fırlatılır (tüm parti yeniden denenir).
     * Kaydın reddi metin olarak döner ve yalnız o kalemi düşürür.
     */
    private function itemError(Response $response): ?string
    {
        if ($response->successful()) {
            return null;
        }

        $error = $response->json('errors.0');
        $code = (int) (is_array($error) ? ($error['code'] ?? 0) : 0);

        // 1.7: stok gelişmiş stok yönetiminden geliyorsa (depends_on_stock)
        // yazma HTTP 500 + kod 133 ile reddedilir; yeniden denemek çözmez.
        if ($code === 133) {
            return 'PrestaShop bu ürünün stoğunu depolardan hesaplıyor; stok elle yazılamaz. Üründe "gelişmiş stok yönetimi"ni kapat.';
        }

        if ($response->serverError() || in_array($response->status(), [401, 403, 408, 429], true)) {
            $response->throw();
        }

        $message = is_array($error) ? trim((string) ($error['message'] ?? '')) : '';

        return trim('PrestaShop kaydı reddetti ('.$response->status().'). '.mb_substr($message, 0, 300));
    }

    /**
     * Tek çıkış kapısı. Anahtar yoksa istek ATILMAZ: kimliksiz istek 401
     * alır ve doğru anahtar "yanlış" damgası yerdi.
     *
     * @param  array<string, mixed>  $query
     */
    private function send(string $method, string $endpoint, array $query = [], ?string $xml = null, bool $json = true): Response
    {
        $key = TenantContext::runAsSystem(fn (): array => app(CredentialVault::class)->read($this->connection))[self::KEY_SECRET] ?? null;

        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('PrestaShop webservice anahtarı kasada yok.');
        }

        // Kök (`/api/`) izin listesidir ve yalnız XML okunur.
        if ($json && $endpoint !== '') {
            $query['output_format'] = 'JSON';
        }

        if ($this->shopId() !== null) {
            $query['id_shop'] = $this->shopId();
        }

        $response = $this->client->request(
            $method,
            $this->baseUrl().'/'.$endpoint,
            body: $xml === null ? null : ['raw' => $xml],
            query: $query,
            headers: ['Authorization' => 'Basic '.base64_encode(trim($key).':')],
            raw: $xml === null ? null : [$xml, 'text/xml; charset=utf-8'],
        );

        $this->version = $response->header('PSWS-Version') ?: $this->version;

        return $response;
    }

    private function baseUrl(): string
    {
        $url = rtrim((string) ($this->connection->settings['base_url'] ?? ''), '/');

        if (! str_starts_with($url, 'https://')) {
            throw new RuntimeException('PrestaShop mağaza adresi tanımsız ya da https değil.');
        }

        return $url;
    }

    private static function externalId(int $productId, int $attributeId): string
    {
        return $attributeId > 0 ? "{$productId}-{$attributeId}" : (string) $productId;
    }

    /** @return array{0: int, 1: int}|null */
    private static function parseId(mixed $externalId): ?array
    {
        return preg_match('/^([1-9]\d*)(?:-([1-9]\d*))?$/', (string) $externalId, $m) === 1
            ? [(int) $m[1], (int) ($m[2] ?? 0)]
            : null;
    }

    /**
     * @param  list<Listing>  $listings
     * @return array<string, array{0: int, 1: int}>
     */
    private static function listingKeys(array $listings): array
    {
        $keys = [];

        foreach ($listings as $listing) {
            if (($key = self::parseId($listing->external_id)) !== null) {
                $keys[(string) $listing->external_id] = $key;
            }
        }

        return $keys;
    }

    private static function decimal(float $value): string
    {
        return number_format($value, 6, '.', '');
    }

    private static function money(mixed $value): string
    {
        return number_format(round((float) $value, 2), 2, '.', '');
    }

    private static function storeDate(mixed $raw, DateTimeZone $zone): ?DateTimeImmutable
    {
        if (! is_string($raw) || trim($raw) === '' || str_starts_with($raw, '0000')) {
            return null;
        }

        try {
            return new DateTimeImmutable(trim($raw), $zone);
        } catch (Throwable) {
            return null;
        }
    }
}
