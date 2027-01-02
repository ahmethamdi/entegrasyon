<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Adapters\Shopier\ShopierAdapter;
use App\Domain\Channels\Contracts\SupportsApprovalWorkflow;
use App\Domain\Channels\Contracts\SupportsCatalog;
use App\Domain\Channels\Contracts\SupportsCatalogImport;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Contracts\SupportsInventory;
use App\Domain\Channels\Contracts\SupportsOrders;
use App\Domain\Channels\Contracts\SupportsPricing;
use App\Domain\Channels\Contracts\SupportsReturns;
use App\Domain\Channels\Contracts\SupportsTaxonomy;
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
 * ShopierAdapter — REST API v1.
 *
 * Gövdeler developer.shopier.com'daki modellerle aynı biçimde kurulur
 * (docs/SHOPIER-API-NOTLARI.md). Gerçek hesapla denenmedi.
 */
final class ShopierAdapterTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.shopier.com/v1/';

    #[Test]
    public function it_declares_only_the_capabilities_it_implements(): void
    {
        $adapter = $this->adapter();

        foreach ([SupportsCatalog::class, SupportsCatalogImport::class, SupportsInventory::class, SupportsPricing::class, SupportsOrders::class, SupportsFulfillment::class] as $contract) {
            $this->assertInstanceOf($contract, $adapter);
        }

        foreach ([SupportsReturns::class, SupportsTaxonomy::class, SupportsApprovalWorkflow::class, SupportsTokenRefresh::class] as $contract) {
            $this->assertNotInstanceOf($contract, $adapter);
        }
    }

    // ─────────────────────────────────────────────── sağlık ve kimlik

    #[Test]
    public function health_check_confirms_the_shop_and_reads_every_resource(): void
    {
        Http::fake([self::API.'shop/settings' => Http::response(['name' => 'Magazam']), '*' => Http::response([])]);

        $this->assertTrue($this->adapter()->healthCheck()->healthy);

        foreach (['shop/settings', 'products', 'orders', 'refunds'] as $resource) {
            Http::assertSent(static fn (Request $r): bool => str_starts_with($r->url(), self::API.$resource)
                && $r->header('Authorization') === ['Bearer TOKEN-12345']);
        }

        // IBAN ve kişisel veri döndüren uç hiç çağrılmaz.
        Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), 'shop/owner'));
    }

    /** Başka mağazanın anahtarı bu bağlantıyla kullanılamaz. */
    #[Test]
    public function a_token_of_another_shop_is_unhealthy(): void
    {
        Http::fake([self::API.'shop/settings' => Http::response(['name' => 'baskamagaza']), '*' => Http::response([])]);

        $health = $this->adapter()->healthCheck();

        $this->assertFalse($health->healthy);
        $this->assertStringContainsString('baskamagaza', (string) $health->message);
    }

    #[Test]
    public function a_missing_permission_is_named(): void
    {
        Http::fake([
            self::API.'shop/settings' => Http::response(['name' => 'magazam']),
            self::API.'products*' => Http::response([]),
            self::API.'orders*' => Http::response([], 403),
        ]);

        $this->assertStringContainsString('sipariş', (string) $this->adapter()->healthCheck()->message);
    }

    #[Test]
    public function without_a_token_nothing_is_sent(): void
    {
        Http::fake();

        $this->assertFalse($this->adapter(secrets: ['baska' => 'x'])->healthCheck()->healthy);
        Http::assertNothingSent();
    }

    /** @return iterable<string, array{0: int, 1: ErrorClass}> */
    public static function errors(): iterable
    {
        yield 'geçersiz anahtar' => [401, ErrorClass::AUTHENTICATION];
        yield 'eksik izin' => [403, ErrorClass::VALIDATION];
        yield 'doğrulama' => [400, ErrorClass::VALIDATION];
        yield 'yok' => [404, ErrorClass::NOT_FOUND];
        yield 'sınır' => [429, ErrorClass::RATE_LIMITED];
        yield 'sunucu' => [503, ErrorClass::SERVER_ERROR];
        yield 'yönlendirme başarı DEĞİL' => [301, ErrorClass::SERVER_ERROR];
    }

    #[DataProvider('errors')]
    #[Test]
    public function errors_are_classified(int $status, ErrorClass $expected): void
    {
        Http::fake(['*' => Http::response(['error' => 'x'], $status)]);

        $adapter = $this->adapter();

        try {
            $adapter->fetchProductPage();
            $this->fail('İstisna bekleniyordu.');
        } catch (RequestException $e) {
            $this->assertSame($expected, $adapter->classifyError($e));
        }
    }

    /** Belgedeki reçete: HEX hmac_sha256(ham gövde, abonelik token'ı). */
    #[Test]
    public function webhook_signatures_are_verified_over_the_raw_body(): void
    {
        $raw = '{"id": "1"}';
        $adapter = $this->adapter(secrets: ['access_token' => 'TOKEN-12345', ShopierAdapter::WEBHOOK_TOKEN_SECRET => 'WH-TOKEN-1']);
        $good = hash_hmac('sha256', $raw, 'WH-TOKEN-1');

        $this->assertTrue($adapter->verifyWebhookSignature($raw, ['shopier-signature' => [$good]]));
        $this->assertFalse($adapter->verifyWebhookSignature('{"id":"1"}', ['shopier-signature' => [$good]]));
        $this->assertFalse($adapter->verifyWebhookSignature($raw, []));
        $this->assertSame('W-1', $adapter->extractEventId(['shopier-webhook-id' => ['W-1']]));
    }

    /** İmza anahtarı yoksa boş anahtarla üretilmiş imza da reddedilir. */
    #[Test]
    public function without_a_webhook_token_every_signature_is_rejected(): void
    {
        $this->assertFalse($this->adapter()->verifyWebhookSignature('{}', ['Shopier-Signature' => hash_hmac('sha256', '{}', '')]));
    }

    // ─────────────────────────────────────────────────── içe aktarma

    /**
     * Seçim kimlikleri mağaza geneli: iki ürünün "Kırmızı"sı aynı kimliği
     * taşır. SKU'lar ayrışmazsa iki ürün birleşirdi.
     */
    #[Test]
    public function variants_sharing_a_selection_get_distinct_skus(): void
    {
        Http::fake(['*' => Http::response([$this->variantProduct('101'), $this->variantProduct('202')])]);

        $products = $this->adapter()->fetchProductPage()->products;

        $this->assertSame(
            ['SHOPIER-101-31-77', 'SHOPIER-101-32-77', 'SHOPIER-202-31-77', 'SHOPIER-202-32-77'],
            array_map(static fn ($p) => $p->sku, $products),
        );

        $first = $products[0];
        $this->assertSame(['external_id' => '101-31-77', 'external_parent_id' => '101', 'external_url' => 'https://www.shopier.com/101'], $first->listingIdentity);
        $this->assertSame(['Beden' => 'M', 'Renk' => 'Kırmızı'], $first->options);
        $this->assertSame(4, $first->quantity);
        $this->assertSame('250.00', $first->price, 'Varyantın kendi fiyatı.');
        $this->assertSame('200.00', $products[1]->price, 'Fiyatı olmayan varyant ürünün fiyatını taşır.');
    }

    /** Liste fiyatı alınır; kampanya fiyatı kanonik fiyata yazılmaz. */
    #[Test]
    public function the_list_price_is_imported_not_the_campaign_price(): void
    {
        Http::fake(['*' => Http::response([$this->product(['priceData' => ['currency' => 'USD', 'price' => '100.00', 'discount' => true, 'discountedPrice' => '70.00']])])]);

        $product = $this->adapter()->fetchProductPage()->products[0];

        $this->assertSame('100.00', $product->price);
        $this->assertSame('USD', $product->currency);
        $this->assertSame('SHOPIER-101', $product->sku);
        $this->assertSame(['https://cdn.shopier.test/1.jpg', 'https://cdn.shopier.test/2.jpg'], $product->images, 'Sıra `placement` ile.');
    }

    /** Webhook örneğinde seçim kimliği dizi değil tek dizedir. */
    #[Test]
    public function a_scalar_selection_id_is_accepted(): void
    {
        Http::fake(['*' => Http::response([$this->product(['variants' => [
            ['variationId' => '7', 'variationTitle' => 'Renk', 'selectionId' => '31', 'selectionTitle' => 'Mor', 'stockQuantity' => 4],
        ]])])]);

        $product = $this->adapter()->fetchProductPage()->products[0];

        $this->assertSame('101-31', $product->externalId);
        $this->assertSame(['Renk' => 'Mor'], $product->options);
    }

    #[Test]
    public function pages_follow_the_pagination_header(): void
    {
        Http::fake(['*' => Http::response([$this->product()], 200, ['Shopier-Pagination-Total-Pages' => '3'])]);

        $adapter = $this->adapter();
        $page = $adapter->fetchProductPage('2');

        $this->assertTrue($page->hasMore);
        $this->assertSame('3', $page->nextCursor);
        $this->assertFalse($adapter->fetchProductPage('3')->hasMore);

        Http::assertSent(static fn (Request $r): bool => $r['page'] == 2 && $r['limit'] == 50 && $r['sort'] === 'dateAsc');
    }

    #[Test]
    public function an_unexpected_body_is_not_an_empty_catalog(): void
    {
        Http::fake(['*' => Http::response(['message' => 'bakım'])]);

        $this->expectException(RuntimeException::class);

        $this->adapter()->fetchProductPage();
    }

    // ─────────────────────────────────────────────────────── stok

    #[Test]
    public function stock_is_absolute_and_carries_nothing_else(): void
    {
        $this->fakeProduct($this->product());

        $this->assertTrue($this->adapter()->pushInventory($this->stock('101', 7))->successful);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PUT'
            && $r->url() === self::API.'products/101' && $r->data() === ['stockQuantity' => 7]);
    }

    /** Stok zaten doğruysa yazma isteği atılmaz. */
    #[Test]
    public function an_unchanged_stock_is_not_written(): void
    {
        $this->fakeProduct($this->product(['stockQuantity' => 0]));

        $this->assertTrue($this->adapter()->pushInventory($this->stock('101', 0))->successful);
        $this->assertNothingWritten();
    }

    /** Varyant dizisi TAM gider: öbür varyantın stoğu, fiyatı ve görseli korunur. */
    #[Test]
    public function a_variant_update_keeps_its_siblings(): void
    {
        $this->fakeProduct($this->variantProduct('101'));

        $this->assertTrue($this->adapter()->pushInventory($this->stock('101-32-77', 9))->successful);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PUT' && $r->data() === ['variants' => [
            [
                'selectionId' => ['77', '31'], 'stockQuantity' => 4, 'priceData' => ['currency' => 'TRY', 'price' => '250.00'],
                'media' => [['type' => 'image', 'url' => 'https://cdn.shopier.test/k.jpg']], 'primary' => true,
            ],
            ['selectionId' => ['32', '77'], 'stockQuantity' => 9, 'primary' => false],
        ]]);
    }

    #[Test]
    public function a_variant_deleted_on_shopier_is_not_found(): void
    {
        $this->fakeProduct($this->variantProduct('101'));

        $this->assertSame(ErrorClass::NOT_FOUND, $this->adapter()->pushInventory($this->stock('101-99', 9))->errorClass);
        $this->assertNothingWritten();
    }

    /** Sonradan varyant eklenmiş ürüne toplam stok yazılmaz. */
    #[Test]
    public function a_product_that_gained_variants_is_not_written(): void
    {
        $this->fakeProduct($this->variantProduct('101'));

        $this->assertSame(ErrorClass::VALIDATION, $this->adapter()->pushInventory($this->stock('101', 9))->errorClass);
        $this->assertNothingWritten();
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function losses(): iterable
    {
        yield 'ad silindi' => [['title' => '']];
        yield 'varyant silindi' => [['variants' => []]];
        yield 'fiyat değişti' => [['priceData' => ['currency' => 'TRY', 'price' => '1.00']]];
        yield 'kampanya açıldı' => [['priceData' => ['currency' => 'TRY', 'price' => '200.00', 'discount' => true, 'discountedPrice' => '5.00']]];
    }

    /** `PUT` öbür alanları bozarsa (belgesiz) başarı SAYILMAZ. @param array<string, mixed> $damage */
    #[DataProvider('losses')]
    #[Test]
    public function a_damaged_product_in_the_response_stops_the_push(array $damage): void
    {
        $this->fakeProduct($this->variantProduct('101'), $damage);

        $this->assertSame(ErrorClass::VALIDATION, $this->adapter()->pushInventory($this->stock('101-32-77', 9))->errorClass);
    }

    #[Test]
    public function inventory_and_prices_are_read_per_variant(): void
    {
        Http::fake([
            self::API.'products/101' => Http::response($this->variantProduct('101')),
            self::API.'products/404' => Http::response([], 404),
        ]);

        $listings = array_map(static fn (string $id): Listing => new Listing(['external_id' => $id]), ['101-31-77', '101-32-77', '101-99', '404']);
        $adapter = $this->adapter();

        $this->assertSame(['101-31-77' => 4, '101-32-77' => 2], $adapter->fetchInventory($listings)->quantitiesByExternalId);
        $this->assertSame(['101-31-77' => '250.00', '101-32-77' => '200.00'], $adapter->fetchPrices($listings)->pricesByExternalId);
        Http::assertSentCount(4);
    }

    /** Çok ürün tek tek sorulmaz: dakikada 200 istek sınırı var. */
    #[Test]
    public function many_products_are_read_from_the_list(): void
    {
        Http::fake(['*' => Http::response(array_map(fn (int $id): array => $this->product(['id' => (string) $id]), range(1, 50)))]);

        $listings = array_map(static fn (int $id): Listing => new Listing(['external_id' => (string) $id]), range(1, 45));

        $this->assertCount(45, $this->adapter()->fetchInventory($listings)->quantitiesByExternalId);
        Http::assertSentCount(1);
    }

    // ─────────────────────────────────────────────────────── fiyat

    /** Kampanya, KDV ve kargo bedeli okunduğu gibi geri yazılır. */
    #[Test]
    public function a_price_update_keeps_the_campaign(): void
    {
        $this->fakeProduct($this->product(['priceData' => [
            'currency' => 'TRY', 'price' => '200.00', 'vatPercent' => '20', 'discount' => true, 'discountedPrice' => '150.00', 'shippingPrice' => '30.00',
        ]]));

        $this->assertTrue($this->adapter()->pushPrices($this->price('101', '240.00'))->successful);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PUT' && $r->data() === ['priceData' => [
            'vatPercent' => '20', 'discount' => true, 'discountedPrice' => '150.00', 'shippingPrice' => '30.00', 'price' => '240.00',
        ]]);
    }

    /** Kampanya fiyatının altına inen liste fiyatı yazılmaz. */
    #[Test]
    public function a_price_below_the_campaign_is_refused(): void
    {
        $this->fakeProduct($this->product(['priceData' => ['currency' => 'TRY', 'price' => '200.00', 'discount' => true, 'discountedPrice' => '150.00']]));

        $this->assertSame(ErrorClass::VALIDATION, $this->adapter()->pushPrices($this->price('101', '150.00'))->errorClass);
        $this->assertNothingWritten();
    }

    #[Test]
    public function a_product_in_another_currency_is_not_repriced(): void
    {
        $this->fakeProduct($this->product(['priceData' => ['currency' => 'EUR', 'price' => '20.00']]));

        $this->assertSame(ErrorClass::VALIDATION, $this->adapter()->pushPrices($this->price('101', '240.00'))->errorClass);
        $this->assertNothingWritten();
    }

    /** Fiyat turu stoğu okunduğu gibi bırakır. */
    #[Test]
    public function a_variant_price_keeps_every_stock(): void
    {
        $this->fakeProduct($this->variantProduct('101'));

        $this->assertTrue($this->adapter()->pushPrices($this->price('101-32-77', '260.00'))->successful);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PUT'
            && array_column($r['variants'], 'stockQuantity') === [4, 2]
            && $r['variants'][0]['priceData'] === ['currency' => 'TRY', 'price' => '250.00']
            && $r['variants'][1]['priceData'] === ['currency' => 'TRY', 'price' => '260.00']);
    }

    // ───────────────────────────────────────────────────── ürün açma

    #[Test]
    public function a_single_variant_product_is_created(): void
    {
        Http::fake(['*' => Http::response($this->product(['id' => '900', 'url' => 'https://www.shopier.com/900']))]);

        [$adapter, $payload] = $this->publication();
        $result = $adapter->createListing($payload);

        $this->assertSame(['external_id' => '900', 'external_url' => 'https://www.shopier.com/900'], $result->data);

        // WebP belgede yok, gönderilmez. KDV oranı bilinmediği için yazılmaz.
        Http::assertSent(static fn (Request $r): bool => $r->method() === 'POST' && $r->data() === [
            'title' => 'Deri Cüzdan', 'description' => 'El yapımı', 'type' => 'physical',
            'media' => [['type' => 'image', 'url' => 'https://cdn.example.com/a.jpg', 'placement' => 1]],
            'priceData' => ['currency' => 'TRY', 'price' => '240.00'], 'stockQuantity' => 0, 'shippingPayer' => 'buyerPays',
        ]);
    }

    #[Test]
    public function an_incomplete_product_is_not_sent(): void
    {
        Http::fake();

        foreach ([['siblings' => 1], ['settings' => [ShopierAdapter::SHOP_KEY => 'magazam']], ['images' => ['https://cdn.example.com/a.webp']]] as $i => $case) {
            [$adapter, $payload] = $this->publication(...$case);

            try {
                $adapter->createListing($payload);
                $this->fail("ListingNotPublishable bekleniyordu ({$i}).");
            } catch (ListingNotPublishable) {
                Http::assertNothingSent();
            }
        }
    }

    /** İçerik turu stok ve fiyat taşımaz; varyantın adı bütün ürüne yazılmaz. */
    #[Test]
    public function a_content_update_sends_only_title_and_description(): void
    {
        $this->fakeProduct($this->product());

        [$adapter, $payload] = $this->publication(externalId: '101');
        $this->assertTrue($adapter->updateListing($payload)->successful);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PUT' && $r->data() === ['title' => 'Deri Cüzdan', 'description' => 'El yapımı']);

        [$adapter, $payload] = $this->publication(externalId: '101-31');
        $this->expectException(ListingNotPublishable::class);
        $adapter->updateListing($payload);
    }

    /** Cevabı kaybolmuş açma isteği: yalnız o andan beri açılan aynı adlı TEK ürün sahiplenilir. */
    #[Test]
    public function a_lost_create_is_found_again_by_title(): void
    {
        $rows = [$this->product(['id' => '900', 'title' => 'Deri Cüzdan']), $this->product(['id' => '901', 'title' => 'Başka'])];
        Http::fake(['*' => Http::sequence()->push($rows)->push([...$rows, $this->product(['id' => '902', 'title' => 'Deri Cüzdan'])])]);

        [$adapter, $payload] = $this->publication();
        $variant = $payload->listing->variant()->withoutGlobalScopes()->firstOrFail();

        // Hiç açma isteği gitmemişse Shopier'e sorulmaz.
        $this->assertNull($adapter->findExistingListing($variant));
        Http::assertNothingSent();

        $this->asSystem(function () use ($payload): void {
            $payload->listing->variant->product->forceFill(['title' => 'Deri Cüzdan'])->save();
            $payload->listing->forceFill(['create_requested_at' => now()])->save();
        });

        $this->assertSame('900', $adapter->findExistingListing($variant)?->externalId);
        $this->assertNull($adapter->findExistingListing($variant), 'İki aday varsa seçilmez.');
    }

    // ─────────────────────────────────────────────────────── kargo

    #[Test]
    public function the_shipment_closes_the_order(): void
    {
        $this->fakeOrder(['status' => 'unfulfilled']);

        $this->assertSame('YK123', $this->adapter()->pushFulfillment($this->shipment())->data['external_id']);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PUT' && $r->url() === self::API.'orders/501'
            && $r->data() === ['fulfillments' => ['productType' => 'physical', 'shippingCompany' => 'yurtici', 'trackingNumber' => 'YK123']]);
    }

    /** Listede olmayan firma `other` gider; tahmin edilmez. */
    #[Test]
    public function an_unknown_carrier_is_sent_as_other(): void
    {
        $this->fakeOrder(['status' => 'unfulfilled']);

        $this->adapter()->pushFulfillment($this->shipment('Kolay Gelsin'));

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PUT' && $r['fulfillments']['shippingCompany'] === 'other');
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: bool}> */
    public static function closedOrders(): iterable
    {
        yield 'zaten kargolanmış' => [['status' => 'fulfilled'], true];
        yield 'tamamı iade' => [['status' => 'unfulfilled', 'refunds' => [['id' => '1', 'type' => 'full', 'status' => 'succeeded', 'total' => '150.00']]], false];
        yield 'yalnız dijital' => [['status' => 'unfulfilled', 'lineItems' => [['productId' => '1', 'type' => 'digital', 'quantity' => 1]]], false];
    }

    /** @param array<string, mixed> $order */
    #[DataProvider('closedOrders')]
    #[Test]
    public function a_closed_order_is_not_written(array $order, bool $successful): void
    {
        $this->fakeOrder($order);

        $result = $this->adapter()->pushFulfillment($this->shipment());

        $this->assertSame($successful, $result->successful);
        $this->assertNothingWritten();
    }

    // ──────────────────────────────────────────────────── yardımcılar

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function product(array $overrides = []): array
    {
        return [
            'id' => '101', 'title' => 'Kupa', 'description' => 'Seramik', 'type' => 'physical', 'url' => 'https://www.shopier.com/101',
            'media' => [
                ['id' => '2', 'type' => 'image', 'url' => 'https://cdn.shopier.test/2.jpg', 'placement' => 2],
                ['id' => '1', 'type' => 'image', 'url' => 'https://cdn.shopier.test/1.jpg', 'placement' => 1],
            ],
            'priceData' => ['currency' => 'TRY', 'price' => '200.00', 'discount' => false, 'discountedPrice' => '', 'shippingPrice' => ''],
            'stockStatus' => 'inStock', 'stockQuantity' => 3, 'shippingPayer' => 'buyerPays', 'variants' => [],
            ...$overrides,
        ];
    }

    /** @return array<string, mixed> */
    private function variantProduct(string $id): array
    {
        return $this->product(['id' => $id, 'url' => "https://www.shopier.com/{$id}", 'stockQuantity' => 6, 'variants' => [
            [
                // Kanalın seçim sırası kimliği değiştirmez.
                'variationId' => ['8', '7'], 'variationTitle' => ['Beden', 'Renk'], 'selectionId' => ['77', '31'], 'selectionTitle' => ['M', 'Kırmızı'],
                'stockQuantity' => 4, 'priceData' => ['currency' => 'TRY', 'price' => '250.00'], 'primary' => true,
                'media' => [['type' => 'image', 'url' => 'https://cdn.shopier.test/k.jpg']],
            ],
            [
                'variationId' => ['7', '8'], 'variationTitle' => ['Renk', 'Beden'], 'selectionId' => ['32', '77'], 'selectionTitle' => ['Mavi', 'M'],
                'stockQuantity' => 2, 'primary' => false,
            ],
        ]]);
    }

    /**
     * GET ürünü, PUT ise gövdeyle birleşmiş ürünü döndürür.
     *
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>  $damage
     */
    private function fakeProduct(array $product, array $damage = []): void
    {
        Http::fake(static function (Request $r) use ($product, $damage) {
            if ($r->method() === 'GET') {
                return Http::response($product);
            }

            $body = $r->data();

            if (isset($body['priceData'])) {
                $body['priceData'] += $product['priceData'];
            }

            return Http::response([...$product, ...$body, ...$damage]);
        });
    }

    /** @param array<string, mixed> $overrides */
    private function fakeOrder(array $overrides): void
    {
        Http::fake(['*' => Http::response([
            'id' => '501', 'paymentStatus' => 'paid', 'totals' => ['total' => '150.00'], 'refunds' => [], 'fulfillments' => [],
            'lineItems' => [['productId' => '101', 'type' => 'physical', 'quantity' => 1]],
            ...$overrides,
        ])]);
    }

    private function assertNothingWritten(): void
    {
        Http::assertSent(static fn (Request $r): bool => $r->method() === 'GET');
        Http::assertNotSent(static fn (Request $r): bool => $r->method() !== 'GET');
    }

    private function stock(string $externalId, int $quantity): InventoryPushBatch
    {
        return new InventoryPushBatch('c1', [
            new InventoryPushItem(listingId: 'l1', externalId: $externalId, sku: 'X', quantity: $quantity, version: 1),
        ]);
    }

    private function price(string $externalId, string $price): PricePushBatch
    {
        return new PricePushBatch(channelConnectionId: 'c1', items: [
            ['listing_id' => 'l1', 'external_id' => $externalId, 'external_parent_id' => null, 'price' => $price, 'compare_at_price' => '999.00', 'currency' => 'TRY', 'version' => 1],
        ]);
    }

    private function shipment(string $carrier = 'Yurtiçi Kargo'): Fulfillment
    {
        $order = new Order;
        $order->forceFill(['external_id' => '501']);
        $fulfillment = new Fulfillment;
        $fulfillment->forceFill(['tracking_number' => 'YK123', 'carrier' => $carrier]);
        $fulfillment->setRelation('order', $order);

        return $fulfillment;
    }

    /**
     * @param  array<string, string>|null  $settings
     * @param  list<string>  $images
     * @return array{0: ShopierAdapter, 1: ListingPayload}
     */
    private function publication(
        ?array $settings = null,
        int $siblings = 0,
        array $images = ['https://cdn.example.com/b.webp', 'https://cdn.example.com/a.jpg'],
        ?string $externalId = null,
    ): array {
        [$tenant, $connection] = $this->connection(settings: $settings);

        return $this->asTenant($tenant, function () use ($connection, $siblings, $images, $externalId): array {
            $product = Product::factory()->create();
            $variant = Variant::factory()->create(['product_id' => $product->id, 'sku' => 'CZD-01', 'price' => '240.00', 'currency' => 'TRY']);

            for ($i = 0; $i < $siblings; $i++) {
                Variant::factory()->create(['product_id' => $product->id]);
            }

            foreach ($images as $position => $url) {
                ProductImage::query()->forceCreate([
                    'tenant_id' => $product->tenant_id, 'product_id' => $product->id, 'variant_id' => null,
                    'storage_path' => $url, 'position' => $position,
                ]);
            }

            $listing = Listing::factory()->create([
                'channel_connection_id' => $connection->id, 'variant_id' => $variant->id, 'external_id' => $externalId,
            ]);

            return [$this->adapterFor($connection), new ListingPayload(listing: $listing, title: 'Deri Cüzdan', description: 'El yapımı', version: 1)];
        });
    }

    /** @param array<string, string>|null $secrets */
    private function adapter(?array $secrets = null): ShopierAdapter
    {
        [$tenant, $connection] = $this->connection($secrets);

        return $this->asTenant($tenant, fn () => $this->adapterFor($connection));
    }

    /**
     * @param  array<string, string>|null  $secrets
     * @param  array<string, string>|null  $settings
     * @return array{0: Tenant, 1: ChannelConnection}
     */
    private function connection(?array $secrets = null, ?array $settings = null): array
    {
        $secrets ??= ['access_token' => 'TOKEN-12345'];
        $settings ??= [ShopierAdapter::SHOP_KEY => 'magazam', ShopierAdapter::SETTING_SHIPPING_PAYER => 'buyerPays'];

        $this->asSystem(fn (): ChannelType => ChannelType::query()->updateOrCreate(['code' => 'shopier'], [
            'name' => 'Shopier', 'kind' => 'storefront', 'adapter_class' => ShopierAdapter::class,
            'rate_limit_profile' => [], 'supports_webhooks' => false, 'is_active' => false,
        ]));

        $tenant = (new CreateTenant)->run(name: 'Shopier '.uniqid(), owner: User::factory()->create());

        return [$tenant, $this->asTenant($tenant, function () use ($secrets, $settings): ChannelConnection {
            $connection = ChannelConnection::factory()->create([
                'channel_type_code' => 'shopier', 'external_account_id' => 'magazam-'.uniqid(), 'settings' => $settings,
            ]);
            app(CredentialVault::class)->store($connection, $secrets);

            return $connection;
        })];
    }

    private function adapterFor(ChannelConnection $connection): ShopierAdapter
    {
        return new ShopierAdapter($connection, new ChannelHttpClient($connection, app(CredentialVault::class), app(PayloadRedactor::class)));
    }
}
