<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Adapters\Tsoft\TsoftAdapter;
use App\Domain\Channels\Contracts\AdapterResult;
use App\Domain\Channels\Contracts\SupportsCatalog;
use App\Domain\Channels\Contracts\SupportsCatalogImport;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Contracts\SupportsInventory;
use App\Domain\Channels\Contracts\SupportsOrders;
use App\Domain\Channels\Contracts\SupportsPricing;
use App\Domain\Channels\Contracts\SupportsReturns;
use App\Domain\Channels\Contracts\SupportsTokenRefresh;
use App\Domain\Channels\Exceptions\ListingNotPublishable;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Models\SyncOperation;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\InventoryPushItem;
use App\Domain\Sync\Support\ListingPayload;
use App\Domain\Sync\Support\PricePushBatch;
use App\Support\Logging\PayloadRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * TsoftAdapter — Admin API 2026-01 (JSON:API).
 *
 * Gövdeler T-Soft'un belge örnekleriyle aynı biçimde kurulur
 * (docs/TSOFT-API-NOTLARI.md). Gerçek mağazada denenmedi.
 */
final class TsoftAdapterTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://magazam.tsoft.biz/api/v3/admin/2026-01/';

    private const SETTINGS = [
        TsoftAdapter::SETTING_CANCELLED_STATUS => '9',
        TsoftAdapter::SETTING_SHIPPED_STATUS => '4',
        TsoftAdapter::SETTING_CATEGORY => '352',
        TsoftAdapter::SETTING_VAT_RATE => '20',
    ];

    #[Test]
    public function it_declares_only_the_capabilities_it_implements(): void
    {
        $adapter = $this->adapter();

        foreach ([SupportsCatalog::class, SupportsCatalogImport::class, SupportsInventory::class, SupportsPricing::class, SupportsOrders::class, SupportsFulfillment::class, SupportsTokenRefresh::class] as $contract) {
            $this->assertInstanceOf($contract, $adapter);
        }

        $this->assertNotInstanceOf(SupportsReturns::class, $adapter);
        $this->assertFalse($adapter->verifyWebhookSignature('{}', ['X-Signature' => 'x']));
    }

    // ─────────────────────────────────────────────── sağlık ve kimlik

    #[Test]
    public function health_check_reads_every_resource_the_sync_needs(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->assertTrue($this->adapter()->healthCheck()->healthy);

        foreach (['config/shop', 'catalog/products', 'order/orders', 'catalog/warehouses'] as $resource) {
            // `Accept` TEK değer: ikinci bir değer 406 riskidir.
            Http::assertSent(static fn (Request $r): bool => str_starts_with($r->url(), self::API.$resource)
                && $r->header('Authorization') === ['Bearer TOKEN-12345']
                && $r->header('Accept') === ['application/vnd.api+json']);
        }
    }

    /** Sipariş kapsamı unutulmuş anahtar sağlıklı SAYILMAZ; eksik kapsam adıyla söylenir. */
    #[Test]
    public function a_missing_scope_is_named(): void
    {
        $this->route(['order/orders' => Http::response(['errors' => [['status' => '403', 'code' => 'forbidden']]], 403)]);

        $health = $this->adapter()->healthCheck();

        $this->assertFalse($health->healthy);
        $this->assertStringContainsString('read_orders', (string) $health->message);
    }

    /** Kapsam istemeyen uç da 403 verirse sorun ağ kısıtıdır. */
    #[Test]
    public function a_blocked_ip_address_is_explained(): void
    {
        Http::fake(['*' => Http::response(['errors' => [['status' => '403']]], 403)]);

        $this->assertStringContainsString('Ağ kısıtı', (string) $this->adapter()->healthCheck()->message);
    }

    #[Test]
    public function without_an_access_token_nothing_is_sent(): void
    {
        Http::fake();

        $this->assertFalse($this->adapter(secrets: ['client_id' => 'CID-12345', 'client_secret' => 'CSECRET-123'])->healthCheck()->healthy);
        Http::assertNothingSent();
    }

    /** Anahtar çifti GÖVDEDE gider; ölü Bearer bu isteğe eklenmez. */
    #[Test]
    public function the_token_request_carries_the_pair_and_no_dead_bearer(): void
    {
        Http::fake(['*' => Http::response(['data' => ['type' => 'client-tokens', 'id' => '1', 'attributes' => [
            'accessToken' => 'NEW-TOKEN', 'tokenType' => 'Bearer', 'expiresIn' => 86400,
        ]]], 201)]);

        $fresh = $this->adapter()->refreshCredentials();

        $this->assertSame('NEW-TOKEN', $fresh->secrets['access_token']);
        $this->assertSame('CSECRET-123', $fresh->secrets['client_secret'], 'Çift korunur; yoksa ertesi gün yenilenemez.');
        $this->assertEqualsWithDelta(time() + 86400, $fresh->expiresAt?->getTimestamp(), 5);

        Http::assertSent(static fn (Request $r): bool => $r->url() === self::API.'auth/client-tokens'
            && ! $r->hasHeader('Authorization')
            && $r->header('Content-Type') === ['application/vnd.api+json']
            && json_decode($r->body(), true) === ['data' => ['type' => 'client-tokens', 'attributes' => ['clientId' => 'CID-12345', 'clientSecret' => 'CSECRET-123']]]);
    }

    /** @return iterable<string, array{int, ErrorClass}> */
    public static function errors(): iterable
    {
        yield 'süresi dolmuş anahtar' => [401, ErrorClass::AUTHENTICATION];
        // Kimlik hatası sayılsaydı devre kesici bütün akışı süresiz durdururdu.
        yield 'eksik kapsam' => [403, ErrorClass::VALIDATION];
        yield 'yok' => [404, ErrorClass::NOT_FOUND];
        yield 'çakışma' => [409, ErrorClass::CONFLICT];
        yield 'doğrulama' => [422, ErrorClass::VALIDATION];
        yield 'hız sınırı' => [429, ErrorClass::RATE_LIMITED];
        yield 'sunucu' => [503, ErrorClass::SERVER_ERROR];
    }

    #[Test]
    #[DataProvider('errors')]
    public function errors_are_classified(int $status, ErrorClass $expected): void
    {
        Http::fake(['*' => Http::response(['errors' => []], $status)]);
        $adapter = $this->adapter();

        try {
            $adapter->fetchProductPage();
            $this->fail('İstisna bekleniyordu.');
        } catch (RequestException $e) {
            $this->assertSame($expected, $adapter->classifyError($e));
        }
    }

    /** Yönlendirme başarı sayılmaz. */
    #[Test]
    public function a_redirect_is_an_error(): void
    {
        Http::fake(['*' => Http::response('', 301, ['Location' => 'https://www.ornek.com'])]);

        $this->expectException(RequestException::class);
        $this->adapter()->fetchProductPage();
    }

    // ─────────────────────────────────────────────────────── ayarlar

    #[Test]
    public function the_order_statuses_are_required_settings(): void
    {
        $adapter = $this->adapter(settings: [TsoftAdapter::SETTING_VAT_RATE => '20']);
        $this->assertSame([TsoftAdapter::SETTING_CANCELLED_STATUS, TsoftAdapter::SETTING_SHIPPED_STATUS], $adapter->missingConnectionSettings());

        $adapter->connection()->settings = self::SETTINGS;
        $this->assertSame([], $adapter->missingConnectionSettings());
    }

    /** Seçenekler mağazadan okunur; yalnız yaprak kategori seçilebilir. */
    #[Test]
    public function setting_options_come_from_the_store(): void
    {
        $this->route([
            'order/order-statuses' => Http::response(['data' => [
                ['type' => 'order-statuses', 'id' => '4', 'attributes' => ['name' => 'Kargoya Verildi', 'isActive' => 1]],
                ['type' => 'order-statuses', 'id' => '12', 'attributes' => ['name' => 'Eski', 'isActive' => 0]],
            ]]),
            'catalog/category-trees' => Http::response(['data' => [['type' => 'category-trees', 'id' => '351', 'attributes' => [
                'name' => 'Aksesuar', 'hasChild' => 1, 'children' => [['id' => 352, 'name' => 'Cüzdanlar', 'children' => []]],
            ]]]]),
        ]);

        [$cancelled, $shipped, $category, $vat] = $this->adapter()->connectionSettingFields();

        $this->assertTrue($shipped->accepts('4'));
        $this->assertFalse($cancelled->accepts('12'));
        $this->assertSame([['value' => '352', 'label' => 'Aksesuar › Cüzdanlar', 'usable' => true]], $category->options);
        $this->assertFalse($category->required);
        $this->assertTrue($vat->accepts('20'));
    }

    /** Okunamayan liste "hiç yok" gibi görünmez. */
    #[Test]
    public function unreadable_options_are_reported(): void
    {
        Http::fake(['*' => Http::response([], 403)]);

        $fields = $this->adapter()->connectionSettingFields();

        $this->assertNotNull($fields[0]->optionsError);
        $this->assertNotNull($fields[2]->optionsError);
    }

    // ─────────────────────────────────────────────────── içe aktarma

    /** Varyantlar ayrı kayıt; ana ürün alınmaz; fiyat KDV dahile çevrilir. */
    #[Test]
    public function each_variant_is_imported_and_the_parent_is_not(): void
    {
        Http::fake(['*' => Http::response([
            'data' => [
                $this->product(45789, ['name' => 'Gömlek', 'productCode' => 'GML', 'price' => 100, 'taxRate' => 20, 'detail' => '<p>Keten</p>']),
                $this->product(45790, ['name' => 'Kupa', 'productCode' => 'KUPA', 'price' => 50, 'discountPrice' => 40, 'taxRate' => 10, 'stock' => 7.9]),
            ],
            'included' => [
                ['type' => 'variants', 'id' => '90211', 'attributes' => ['productId' => 45789, 'sku' => 'GML-K-M', 'typeName1' => 'Kırmızı', 'typeName2' => 'M', 'salePrice' => 100, 'salePriceDiscount' => 0, 'stock' => 3, 'isActive' => true, 'productBarcode' => '8690000000017']],
                ['type' => 'variants', 'id' => '90212', 'attributes' => ['productId' => 45789, 'sku' => '', 'typeName1' => 'Mavi', 'typeName2' => '', 'salePrice' => 120, 'stock' => 0, 'isActive' => false]],
                ['type' => 'product-images', 'id' => '2', 'attributes' => ['productId' => 45789, 'variantId' => 0, 'listNo' => 2, 'largeUrl' => 'https://cdn.example.com/b.jpg']],
                ['type' => 'product-images', 'id' => '1', 'attributes' => ['productId' => 45789, 'variantId' => 90211, 'listNo' => 1, 'largeUrl' => 'https://cdn.example.com/a.jpg']],
                $this->currency(),
            ],
            'links' => ['next' => self::API.'catalog/products?page[number]=2'],
        ])]);

        $page = $this->adapter()->fetchProductPage('100');

        $this->assertSame(['45789-90211', '45789-90212', '45790'], array_map(static fn ($p) => $p->externalId, $page->products));

        [$red, $blue, $cup] = $page->products;
        $this->assertSame('Gömlek - Kırmızı / M', $red->title);
        $this->assertSame('GML-K-M', $red->sku);
        $this->assertSame('120.00', $red->price);
        $this->assertSame('TRY', $red->currency);
        $this->assertSame(['https://cdn.example.com/a.jpg', 'https://cdn.example.com/b.jpg'], $red->images);
        $this->assertSame('45789', $red->groupId());
        $this->assertSame('<p>Keten</p>', $red->description);

        $this->assertNull($blue->sku, 'Ürün koduna düşülseydi bütün varyantlar aynı SKU\'yu alırdı.');
        $this->assertSame('inactive', $blue->status);
        $this->assertSame(['https://cdn.example.com/b.jpg'], $blue->images);

        $this->assertSame('44.00', $cup->price, 'Müşterinin ödediği indirimli fiyat.');
        $this->assertSame(7, $cup->quantity);

        $this->assertTrue($page->hasMore);
        $this->assertSame('45790', $page->nextCursor);

        Http::assertSent(fn (Request $r): bool => $this->query($r)['filter'] === ['idGreaterThan' => '100']
            && $this->query($r)['page'] === ['size' => '25'] && $this->query($r)['sort'] === 'id');
    }

    #[Test]
    public function the_last_page_ends_the_import(): void
    {
        Http::fake(['*' => Http::response(['data' => [$this->product(1)], 'included' => [$this->currency()], 'links' => []])]);

        $page = $this->adapter()->fetchProductPage();

        $this->assertFalse($page->hasMore);
        $this->assertNull($page->nextCursor);
    }

    /** Para birimi çözülemeyen ürünün fiyatı lira diye YAZILMAZ. */
    #[Test]
    public function an_unknown_currency_leaves_the_price_empty(): void
    {
        Http::fake(['*' => Http::response(['data' => [$this->product(1, ['currencyId' => 7])], 'included' => [$this->currency()]])]);

        $this->assertNull($this->adapter()->fetchProductPage()->products[0]->price);
    }

    /** Liste olmayan yanıt "kanalda ürün yok" sanılmaz. */
    #[Test]
    public function an_unexpected_body_is_not_an_empty_catalog(): void
    {
        Http::fake(['*' => Http::response('<html></html>')]);

        $this->expectException(RuntimeException::class);
        $this->adapter()->fetchProductPage();
    }

    // ─────────────────────────────────────────────────────────── stok

    /** Ana depoya mutlak değer; geçmeyen satır kendi operasyonuna yazılır. */
    #[Test]
    public function stock_is_written_to_the_main_warehouse_and_failures_stay_with_their_item(): void
    {
        $this->route([
            'catalog/warehouses' => $this->warehouse(),
            'catalog/warehouse-stocks/-actions/batch-set' => Http::response(['meta' => ['updated' => 1, 'failed' => 1, 'results' => [
                ['index' => 1, 'status' => 'updated', 'productId' => 45790],
                ['index' => 0, 'status' => 'failed', 'errors' => [['status' => '422', 'detail' => 'Varyant bu ürüne ait değil.']]],
            ]]]),
        ]);

        $result = $this->adapter()->pushInventory($this->stockBatch(['45789-1203' => 25, '45790' => 40]));

        $this->assertTrue($result->successful);
        $this->assertSame(['op-0'], array_keys($result->failedOperations));
        $this->assertStringContainsString('ait değil', $result->failedOperations['op-0']);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'POST' && $r->data() === ['stocks' => [
            ['productId' => 45789, 'variantId' => 1203, 'warehouseId' => 1, 'quantity' => 25],
            ['productId' => 45790, 'warehouseId' => 1, 'quantity' => 40],
        ]]);
    }

    /** Sonucu bildirilmeyen satır "senkron" SAYILMAZ. */
    #[Test]
    public function a_row_without_a_result_is_not_a_success(): void
    {
        $this->route(['catalog/warehouses' => $this->warehouse(), 'catalog/warehouse-stocks/-actions/batch-set' => Http::response(['meta' => ['results' => []]])]);

        $this->assertSame(['op-0'], array_keys($this->adapter()->pushInventory($this->stockBatch(['45790' => 4]))->failedOperations));
    }

    /** Geçici satır hatası kalemi kalıcı hatayla ÖLDÜRMEZ. */
    #[Test]
    public function a_temporary_row_error_is_retried(): void
    {
        $this->route(['catalog/warehouses' => $this->warehouse(), 'catalog/warehouse-stocks/-actions/batch-set' => Http::response(['meta' => ['results' => [
            ['index' => 0, 'status' => 'failed', 'errors' => [['status' => '500', 'detail' => 'Satır yazılamadı']]],
        ]]])]);

        $adapter = $this->adapter();

        // `fail()` burada kullanılmaz: PHPUnit istisnası da RuntimeException'dır.
        $thrown = null;

        try {
            $adapter->pushInventory($this->stockBatch(['45790' => 4]));
        } catch (RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown);
        $this->assertSame(ErrorClass::NETWORK, $adapter->classifyError($thrown));
    }

    /** @return iterable<string, array{array<string, mixed>|null}> */
    public static function unusableWarehouses(): iterable
    {
        yield 'pasif' => [['stockField' => 1, 'isActive' => false, 'tracksLocations' => false]];
        yield 'raf bazında' => [['stockField' => 1, 'isActive' => true, 'tracksLocations' => true]];
        // Süzgeç yok sayılırsa başka depoya yazılmaz.
        yield 'ana depo değil' => [['stockField' => 2, 'isActive' => true, 'tracksLocations' => false]];
        yield 'yok' => [null];
    }

    /** @param array<string, mixed>|null $attributes */
    #[Test]
    #[DataProvider('unusableWarehouses')]
    public function stock_is_not_written_without_a_usable_main_warehouse(?array $attributes): void
    {
        Http::fake(['*' => Http::response(['data' => $attributes === null ? [] : [['type' => 'warehouses', 'id' => '5', 'attributes' => $attributes]]])]);

        $this->assertSame(ErrorClass::VALIDATION, $this->adapter()->pushInventory($this->stockBatch(['45790' => 4]))->errorClass);
        Http::assertNotSent(static fn (Request $r): bool => $r->method() === 'POST');
    }

    /** Aynı numaralı ürün ve varyant karışmaz; silinmiş varyant "0 stok" okunmaz. */
    #[Test]
    public function remote_values_are_read_by_product_and_variant(): void
    {
        $this->route([
            'catalog/products' => Http::response(['data' => [
                $this->product(77, ['stock' => 5, 'price' => 100, 'taxRate' => 20]),
                $this->product(50, ['stock' => 99, 'price' => 10, 'taxRate' => 10]),
                $this->product(999, ['stock' => 1]),
            ], 'included' => [$this->currency()]]),
            'catalog/variants' => Http::response(['data' => [
                ['type' => 'variants', 'id' => '77', 'attributes' => ['productId' => 50, 'stock' => 3, 'salePrice' => 200, 'salePriceDiscount' => 150]],
                ['type' => 'variants', 'id' => '78', 'attributes' => ['productId' => 51, 'stock' => 8, 'salePrice' => 1]],
            ]]),
        ]);

        $adapter = $this->adapter();
        $listings = array_map(static fn (string $id): Listing => new Listing(['external_id' => $id]), ['77', '50-77', '50-78', '50-79']);

        $this->assertSame([77 => 5, '50-77' => 3], $adapter->fetchInventory($listings)->quantitiesByExternalId);
        $this->assertSame([77 => '120.00', '50-77' => '165.00'], $adapter->fetchPrices($listings)->pricesByExternalId);
    }

    /** Kimliksiz listing süzgeçsiz sorguya dönüşmez. */
    #[Test]
    public function listings_without_an_identity_are_not_queried(): void
    {
        Http::fake();

        $this->assertSame([], $this->adapter()->fetchInventory([new Listing(['external_id' => null])])->quantitiesByExternalId);
        Http::assertNothingSent();
    }

    // ────────────────────────────────────────────────────────── fiyat

    /** NET yazılır; ürün ve varyant ayrı uçlara gider; eski indirim kapanır. */
    #[Test]
    public function prices_are_written_net_with_the_products_own_tax_rate(): void
    {
        $this->routePrices();

        $result = $this->adapter()->pushPrices($this->priceBatch([
            ['45790', '240.00', null],
            ['45789-90211', '90.00', '120.00'],
        ]));

        $this->assertTrue($result->successful);
        $this->assertSame([], $result->failedOperations);

        Http::assertSent(static fn (Request $r): bool => $r->url() === self::API.'catalog/products/-actions/batch-prices'
            && $r->data() == ['products' => [['id' => 45790, 'price' => 200, 'discountPrice' => 0]]]
            && $r['products'][0]['discountPrice'] === 0);
        // Üstü çizili fiyat liste fiyatıdır; ürünün oranı %10.
        Http::assertSent(static fn (Request $r): bool => $r->url() === self::API.'catalog/variants/-actions/batch-prices'
            && $r->data() == ['variants' => [['id' => 90211, 'salePrice' => 109.0909, 'salePriceDiscount' => 81.8182]]]);
    }

    /** 240 TRY dolar fiyatlı ürüne 240 USD yazılmaz; diğer kalem geçer. */
    #[Test]
    public function a_product_in_another_currency_is_not_repriced(): void
    {
        $this->routePrices(currencyId: 2);

        $result = $this->adapter()->pushPrices($this->priceBatch([['45790', '240.00', null], ['45789-90211', '90.00', null]]));

        $this->assertSame(['op-0'], array_keys($result->failedOperations));
        $this->assertStringContainsString('USD', $result->failedOperations['op-0']);
        Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), 'catalog/products/-actions/batch-prices'));
    }

    // ───────────────────────────────────────────────────────── katalog

    /** Ürün NET fiyat, KDV oranı ve açılış stoğuyla; tekrar ikinci ürün açmaz. */
    #[Test]
    public function a_product_is_created_with_an_idempotency_key(): void
    {
        $this->route(['config/shop' => $this->shop(), 'catalog/products' => Http::response(['data' => $this->product(501)], 201)]);

        [$adapter, $payload] = $this->publication();

        $result = $adapter->createListing($payload);
        $adapter->createListing($payload);

        $this->assertSame('501', $result->data['external_id']);
        $this->assertSame('501', $result->data['external_parent_id']);

        $creates = Http::recorded(static fn (Request $r): bool => $r->method() === 'POST')->values();
        $this->assertCount(2, $creates);
        $this->assertSame($creates[0][0]->header('X-Idempotency-Key'), $creates[1][0]->header('X-Idempotency-Key'));
        $this->assertNotEmpty($creates[0][0]->header('X-Idempotency-Key')[0]);
        $this->assertSame(['application/vnd.api+json'], $creates[0][0]->header('Content-Type'));

        $body = json_decode($creates[0][0]->body(), true)['data'];
        $this->assertSame('products', $body['type']);
        $this->assertEquals([
            'name' => 'Deri Cüzdan', 'productCode' => 'CZD-01', 'categoryId' => 352, 'barcode' => '8690000000017',
            'brandName' => 'Atölye', 'detail' => 'El yapımı', 'price' => 200, 'taxRate' => 20, 'isTaxIncluded' => true,
            'stock' => 0, 'visibility' => 1,
        ], $body['attributes']);
    }

    /** Kategori ya da KDV seçilmemişse tahmin edilmez. */
    #[Test]
    #[DataProvider('publicationSettings')]
    public function a_product_is_not_created_without_its_settings(string $missing): void
    {
        $this->route(['config/shop' => $this->shop()]);
        [$adapter, $payload] = $this->publication(settings: array_diff_key(self::SETTINGS, [$missing => true]));

        $this->assertNotPublishable(fn () => $adapter->createListing($payload));
    }

    /** @return iterable<string, array{string}> */
    public static function publicationSettings(): iterable
    {
        yield 'kategori' => [TsoftAdapter::SETTING_CATEGORY];
        yield 'KDV' => [TsoftAdapter::SETTING_VAT_RATE];
    }

    /** Mağaza dolar kullanıyorsa 240 TRY, 240 USD olarak açılmaz. */
    #[Test]
    public function a_product_is_not_created_in_a_store_with_another_currency(): void
    {
        $this->route(['config/shop' => $this->shop('USD')]);
        [$adapter, $payload] = $this->publication();

        $this->assertNotPublishable(fn () => $adapter->createListing($payload));
    }

    /** Varyantlı ürün aynı adlı kopyalar olarak AÇILMAZ. */
    #[Test]
    public function a_product_with_variants_is_not_split_into_copies(): void
    {
        $this->route(['config/shop' => $this->shop()]);
        [$adapter, $payload] = $this->publication(siblings: 1);

        $this->assertNotPublishable(fn () => $adapter->createListing($payload));
    }

    /** Görsel işi düşerse açılan ürünün kimliği KAYBOLMAZ. */
    #[Test]
    public function a_failed_image_job_does_not_lose_the_created_product(): void
    {
        $this->route([
            'config/shop' => $this->shop(),
            'catalog/products' => Http::response(['data' => $this->product(501)], 201),
            'catalog/product-images/-actions/batch-from-url' => Http::response([], 500),
        ]);
        [$adapter, $payload] = $this->publication(image: true);

        $result = $adapter->createListing($payload);

        $this->assertSame('501', $result->data['external_id']);
        $this->assertTrue($result->data['channel_metadata']['tsoft_images_failed']);
        Http::assertSent(static fn (Request $r): bool => str_contains($r->url(), 'batch-from-url')
            && $r['images'][0]['productId'] === 501 && $r['images'][0]['listNo'] === 1);
    }

    /** Güncelleme yalnız ad ve açıklama yazar; stok ve fiyat taşımaz. */
    #[Test]
    public function an_update_touches_only_the_content(): void
    {
        Http::fake(['*' => Http::response(['data' => $this->product(501)])]);
        [$adapter, $payload] = $this->publication(externalId: '501');

        $this->assertTrue($adapter->updateListing($payload)->successful);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PATCH' && $r->url() === self::API.'catalog/products/501'
            && json_decode($r->body(), true)['data'] === ['type' => 'products', 'id' => '501', 'attributes' => ['name' => 'Deri Cüzdan', 'detail' => 'El yapımı']]);
    }

    /** Varyantın adı ana ürünün adının üzerine yazılmaz. */
    #[Test]
    public function a_variant_listing_does_not_rename_its_parent(): void
    {
        Http::fake();
        [$adapter, $payload] = $this->publication(externalId: '501-7');

        $this->assertNotPublishable(fn () => $adapter->updateListing($payload));
        $this->assertSame(ErrorClass::VALIDATION, $adapter->delist($payload->listing)->errorClass);
        Http::assertNothingSent();
    }

    /** Listeden çıkarma SİLMEZ. */
    #[Test]
    public function delisting_hides_the_product(): void
    {
        Http::fake(['*' => Http::response(['data' => $this->product(501)])]);

        $this->assertTrue($this->adapter()->delist(new Listing(['external_id' => '501']))->successful);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PATCH'
            && json_decode($r->body(), true)['data']['attributes'] === ['visibility' => 0]);
    }

    /** Önce varyant SKU'su, sonra ürün kodu; kısmi eşleşme kabul edilmez. */
    #[Test]
    public function an_existing_product_is_found_by_its_exact_code(): void
    {
        $this->route([
            'catalog/variants' => Http::response(['data' => [['type' => 'variants', 'id' => '7', 'attributes' => ['productId' => 9, 'sku' => 'CZD-010']]]]),
            'catalog/products' => Http::response(['data' => [$this->product(8, ['productCode' => 'CZD-010']), $this->product(501, ['productCode' => 'CZD-01'])]]),
        ]);

        $this->assertSame('501', $this->adapter()->findExistingListing(new Variant(['sku' => 'CZD-01']))?->externalId);
    }

    /** Virgül süzgeçte ayraçtır; SKU iki koda bölünür, yanlış ürün bulunurdu. */
    #[Test]
    public function a_sku_with_a_comma_is_not_searched(): void
    {
        Http::fake();

        $this->assertNull($this->adapter()->findExistingListing(new Variant(['sku' => 'CZD-01,CZD-02'])));
        Http::assertNothingSent();
    }

    #[Test]
    public function an_existing_variant_is_found_with_its_parent(): void
    {
        $this->route(['catalog/variants' => Http::response(['data' => [['type' => 'variants', 'id' => '7', 'attributes' => ['productId' => 9, 'sku' => 'CZD-01']]]])]);

        $found = $this->adapter()->findExistingListing(new Variant(['sku' => 'CZD-01']));

        $this->assertSame('9-7', $found?->externalId);
        $this->assertSame('9', $found->parentExternalId);
    }

    /** Kod varyantlı bir ana ürününse benimsenmez: stoğu varyantsız yazılamaz. */
    #[Test]
    public function a_parent_with_variants_is_not_adopted(): void
    {
        $this->route([
            'catalog/variants' => Http::response(['data' => []]),
            'catalog/products' => Http::response([
                'data' => [$this->product(501, ['productCode' => 'CZD-01'])],
                'included' => [['type' => 'variants', 'id' => '7', 'attributes' => ['productId' => 501, 'sku' => 'CZD-01-K']]],
            ]),
        ]);

        $this->assertNotPublishable(fn () => $this->adapter()->findExistingListing(new Variant(['sku' => 'CZD-01'])));
    }

    // ─────────────────────────────────────────────────────────── kargo

    #[Test]
    public function the_tracking_number_and_status_are_written_together(): void
    {
        $this->routeOrder(['orderStatus' => 2, 'cargoNumber' => '']);

        $this->assertTrue($this->ship()->successful);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'POST' && $r->url() === self::API.'order/orders/1042/-actions/status'
            && $r->data() === ['orderStatusId' => 4, 'currentStatusId' => 2, 'cargoNumber' => 'YK123', 'cargoCompanyId' => 3]);
    }

    /** Aynı numara yazılıysa müşteriye ikinci bildirim gitmez. */
    #[Test]
    public function an_already_written_number_is_not_sent_again(): void
    {
        $this->routeOrder(['orderStatus' => 4, 'cargoNumber' => 'yk 123']);

        $this->assertTrue($this->ship()->data['already_shipped'] ?? false);
        Http::assertNotSent(static fn (Request $r): bool => $r->method() === 'POST');
    }

    #[Test]
    public function a_cancelled_order_is_not_reopened(): void
    {
        $this->routeOrder(['orderStatus' => 9]);

        $this->assertSame(ErrorClass::VALIDATION, $this->ship()->errorClass);
        Http::assertNotSent(static fn (Request $r): bool => $r->method() === 'POST');
    }

    /** Teslim edilmiş siparişin durumu geri çekilmez; yalnız numara yazılır. */
    #[Test]
    public function a_delivered_order_keeps_its_status(): void
    {
        $this->routeOrder(['orderStatus' => 6, 'deliveredAt' => '2026-12-30T22:30:00.000000Z', 'cargoNumber' => 'ESKI']);

        $this->assertTrue($this->ship()->successful);
        Http::assertSent(static fn (Request $r): bool => $r->method() === 'POST' && $r['orderStatusId'] === 6);
    }

    /** Kargo firmaları okunamasa da takip numarası gider. */
    #[Test]
    public function an_unreadable_carrier_list_does_not_block_the_tracking_number(): void
    {
        $this->routeOrder(['orderStatus' => 2], carriers: Http::response([], 403));

        $this->assertTrue($this->ship()->successful);
        Http::assertSent(static fn (Request $r): bool => $r->method() === 'POST' && ! array_key_exists('cargoCompanyId', $r->data()));
    }

    /** Aynı adlı iki firmadan biri TAHMİN edilmez: takip adresi yanlış olurdu. */
    #[Test]
    public function an_ambiguous_carrier_is_left_out(): void
    {
        $this->routeOrder(['orderStatus' => 2], carriers: Http::response(['data' => [
            ['type' => 'cargo-companies', 'id' => '3', 'attributes' => ['name' => 'Yurtiçi Kargo']],
            ['type' => 'cargo-companies', 'id' => '4', 'attributes' => ['name' => 'YURTİÇİ']],
        ]]));

        $this->assertTrue($this->ship()->successful);
        Http::assertSent(static fn (Request $r): bool => $r->method() === 'POST' && ! array_key_exists('cargoCompanyId', $r->data()));
    }

    /** Panelde araya giren değişiklik ezilmez; iş yeniden okur. */
    #[Test]
    public function a_concurrent_status_change_is_a_conflict(): void
    {
        $this->routeOrder(['orderStatus' => 2], write: Http::response(['errors' => [['status' => '409']]], 409));
        $adapter = $this->adapter();

        try {
            $this->ship($adapter);
            $this->fail('İstisna bekleniyordu.');
        } catch (RequestException $e) {
            $this->assertSame(ErrorClass::CONFLICT, $adapter->classifyError($e));
        }
    }

    #[Test]
    public function the_shipped_status_must_be_chosen(): void
    {
        Http::fake();

        $result = $this->ship($this->adapter(settings: []));

        $this->assertSame(ErrorClass::VALIDATION, $result->errorClass);
        $this->assertStringContainsString('Kargoya verildi durumu', (string) $result->errorMessage);
        Http::assertNothingSent();
    }

    #[Test]
    public function a_missing_write_scope_is_validation(): void
    {
        $this->routeOrder(['orderStatus' => 2], write: Http::response([], 403));

        $result = $this->ship();

        $this->assertSame(ErrorClass::VALIDATION, $result->errorClass);
        $this->assertStringContainsString('write_order_status', (string) $result->errorMessage);
    }

    // ──────────────────────────────────────────────────── yardımcılar

    /**
     * Yol → yanıt. Eşleşmeyen yol boş liste döner.
     *
     * @param  array<string, mixed>  $routes
     */
    private function route(array $routes): void
    {
        Http::fake(static function (Request $r) use ($routes) {
            $path = substr((string) strtok($r->url(), '?'), strlen(self::API));

            return $routes[$path] ?? Http::response(['data' => []]);
        });
    }

    private function routePrices(int $currencyId = 1): void
    {
        $ok = Http::response(['meta' => ['updated' => 1, 'failed' => 0, 'results' => [['index' => 0, 'status' => 'updated']]]]);

        $this->route([
            'catalog/products' => Http::response(['data' => [
                $this->product(45790, ['taxRate' => 20, 'currencyId' => $currencyId]),
                $this->product(45789, ['taxRate' => 10]),
            ], 'included' => [$this->currency(), $this->currency('2', 'USD')]]),
            'catalog/variants' => Http::response(['data' => [['type' => 'variants', 'id' => '90211', 'attributes' => ['productId' => 45789]]]]),
            'catalog/products/-actions/batch-prices' => $ok,
            'catalog/variants/-actions/batch-prices' => $ok,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function routeOrder(array $attributes, mixed $carriers = null, mixed $write = null): void
    {
        $order = Http::response(['data' => ['type' => 'orders', 'id' => '1042', 'attributes' => $attributes]]);

        $this->route([
            'order/orders/1042' => $order,
            'order/orders/1042/-actions/status' => $write ?? $order,
            'order/cargo-companies' => $carriers ?? Http::response(['data' => [
                ['type' => 'cargo-companies', 'id' => '3', 'attributes' => ['name' => 'YURTİÇİ KARGO']],
                ['type' => 'cargo-companies', 'id' => '7', 'attributes' => ['name' => 'Aras Kargo']],
            ]]),
        ]);
    }

    private function ship(?TsoftAdapter $adapter = null): AdapterResult
    {
        $order = new Order;
        $order->forceFill(['external_id' => '1042']);
        $fulfillment = new Fulfillment;
        $fulfillment->forceFill(['tracking_number' => 'YK123', 'carrier' => 'Yurtiçi Kargo']);
        $fulfillment->setRelation('order', $order);

        return ($adapter ?? $this->adapter())->pushFulfillment($fulfillment);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function product(int $id, array $attributes = []): array
    {
        return ['type' => 'products', 'id' => (string) $id, 'attributes' => [
            'name' => 'Ürün', 'productCode' => 'KOD-'.$id, 'barcode' => '', 'brand' => null, 'price' => 10, 'discountPrice' => 0,
            'taxRate' => 20, 'currencyId' => 1, 'stock' => 1, 'visibility' => 1, 'shortDescription' => '', ...$attributes,
        ]];
    }

    /** @return array<string, mixed> */
    private function currency(string $id = '1', string $code = 'TRY'): array
    {
        return ['type' => 'currencies', 'id' => $id, 'attributes' => ['code' => $code]];
    }

    private function warehouse(): mixed
    {
        return Http::response(['data' => [['type' => 'warehouses', 'id' => '1', 'attributes' => ['name' => 'Ana Depo', 'stockField' => 1, 'isActive' => true, 'tracksLocations' => false]]]]);
    }

    private function shop(string $currency = 'TRY'): mixed
    {
        return Http::response(['data' => ['type' => 'shops', 'id' => 'x', 'attributes' => ['domain' => 'magazam.tsoft.biz', 'defaultCurrency' => $currency]]]);
    }

    /** @param array<string, int> $quantities */
    private function stockBatch(array $quantities): InventoryPushBatch
    {
        $items = [];

        foreach ($quantities as $id => $quantity) {
            $items[] = new InventoryPushItem(listingId: 'l'.$id, externalId: (string) $id, sku: 'S', quantity: $quantity, version: 1);
        }

        return new InventoryPushBatch('c1', $items, $this->operations(count($items)));
    }

    /** @param list<array{0: string, 1: string, 2: string|null}> $rows */
    private function priceBatch(array $rows): PricePushBatch
    {
        return new PricePushBatch('c1', array_map(static fn (array $row): array => [
            'listing_id' => 'l', 'external_id' => $row[0], 'external_parent_id' => null, 'price' => $row[1],
            'compare_at_price' => $row[2], 'currency' => 'TRY', 'version' => 1,
        ], $rows), $this->operations(count($rows)));
    }

    /** @return list<SyncOperation> */
    private function operations(int $count): array
    {
        return array_map(static function (int $i): SyncOperation {
            $operation = new SyncOperation;
            $operation->forceFill(['id' => "op-{$i}"]);

            return $operation;
        }, range(0, $count - 1));
    }

    /** @return array<string, mixed> */
    private function query(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    private function assertNotPublishable(callable $action): void
    {
        try {
            $action();
            $this->fail('ListingNotPublishable bekleniyordu.');
        } catch (ListingNotPublishable) {
            Http::assertNotSent(static fn (Request $r): bool => $r->method() !== 'GET');
        }
    }

    /**
     * @param  array<string, string>|null  $settings
     * @return array{0: TsoftAdapter, 1: ListingPayload}
     */
    private function publication(?array $settings = null, int $siblings = 0, bool $image = false, ?string $externalId = null): array
    {
        [$tenant, $connection] = $this->connection(settings: $settings);

        return $this->asTenant($tenant, function () use ($connection, $siblings, $image, $externalId): array {
            $product = Product::factory()->create(['brand' => 'Atölye']);
            $variant = Variant::factory()->create(['product_id' => $product->id, 'sku' => 'CZD-01', 'barcode' => '8690000000017', 'price' => '240.00', 'currency' => 'TRY']);

            for ($i = 0; $i < $siblings; $i++) {
                Variant::factory()->create(['product_id' => $product->id]);
            }

            if ($image) {
                ProductImage::query()->forceCreate([
                    'tenant_id' => $product->tenant_id, 'product_id' => $product->id, 'variant_id' => null,
                    'storage_path' => 'https://cdn.example.com/a.jpg', 'position' => 0,
                ]);
            }

            $listing = Listing::factory()->create([
                'channel_connection_id' => $connection->id, 'variant_id' => $variant->id, 'external_id' => $externalId,
            ]);

            return [$this->adapterFor($connection), new ListingPayload(listing: $listing, title: 'Deri Cüzdan', description: 'El yapımı', version: 1)];
        });
    }

    /**
     * @param  array<string, string>|null  $secrets
     * @param  array<string, string>|null  $settings
     */
    private function adapter(?array $secrets = null, ?array $settings = null): TsoftAdapter
    {
        [$tenant, $connection] = $this->connection($secrets, $settings);

        return $this->asTenant($tenant, fn () => $this->adapterFor($connection));
    }

    /**
     * @param  array<string, string>|null  $secrets
     * @param  array<string, string>|null  $settings
     * @return array{0: Tenant, 1: ChannelConnection}
     */
    private function connection(?array $secrets = null, ?array $settings = null): array
    {
        $secrets ??= ['client_id' => 'CID-12345', 'client_secret' => 'CSECRET-123', 'access_token' => 'TOKEN-12345'];
        $settings ??= self::SETTINGS;

        $this->asSystem(fn (): ChannelType => ChannelType::query()->updateOrCreate(['code' => 'tsoft'], [
            'name' => 'T-Soft', 'kind' => 'storefront', 'adapter_class' => TsoftAdapter::class,
            'rate_limit_profile' => [], 'supports_webhooks' => false, 'is_active' => false,
        ]));

        $tenant = (new CreateTenant)->run(name: 'T-Soft '.uniqid(), owner: User::factory()->create());

        return [$tenant, $this->asTenant($tenant, function () use ($secrets, $settings): ChannelConnection {
            $connection = ChannelConnection::factory()->create([
                'channel_type_code' => 'tsoft', 'external_account_id' => 'magazam.tsoft.biz', 'settings' => $settings,
            ]);
            app(CredentialVault::class)->store($connection, $secrets);

            return $connection;
        })];
    }

    private function adapterFor(ChannelConnection $connection): TsoftAdapter
    {
        return new TsoftAdapter($connection, new ChannelHttpClient($connection, app(CredentialVault::class), app(PayloadRedactor::class)));
    }
}
