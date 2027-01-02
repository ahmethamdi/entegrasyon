<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Adapters\Ideasoft\IdeasoftAdapter;
use App\Domain\Channels\Contracts\AdapterResult;
use App\Domain\Channels\Contracts\SupportsCatalog;
use App\Domain\Channels\Contracts\SupportsCatalogImport;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Contracts\SupportsInventory;
use App\Domain\Channels\Contracts\SupportsOrders;
use App\Domain\Channels\Contracts\SupportsPricing;
use App\Domain\Channels\Contracts\SupportsReturns;
use App\Domain\Channels\Contracts\SupportsTokenRefresh;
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
use App\Domain\Sync\Support\PricePushBatch;
use App\Support\Logging\PayloadRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * IdeasoftAdapter — Admin API REST + OAuth 2.
 *
 * Gövdeler IdeaSoft'un yayınladığı OpenAPI şemasındaki alan adlarıyla
 * kurulur (docs/IDEASOFT-API-NOTLARI.md). Gerçek mağazada denenmedi.
 */
final class IdeasoftAdapterTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://magazam.myideasoft.com/admin-api/';

    #[Test]
    public function it_declares_only_the_capabilities_it_implements(): void
    {
        $adapter = $this->adapter();

        foreach ([SupportsCatalogImport::class, SupportsInventory::class, SupportsPricing::class, SupportsOrders::class, SupportsFulfillment::class, SupportsTokenRefresh::class] as $contract) {
            $this->assertInstanceOf($contract, $adapter);
        }

        // Zorunlu alanlar belgesiz; para iadesi onayı malın döndüğünü söylemez.
        $this->assertNotInstanceOf(SupportsCatalog::class, $adapter);
        $this->assertNotInstanceOf(SupportsReturns::class, $adapter);
    }

    // ─────────────────────────────────────────────── sağlık ve kimlik

    /** Ürün VE sipariş okuma izni birlikte denenir; istek Bearer taşır. */
    #[Test]
    public function health_check_reads_products_and_orders_with_the_bearer_token(): void
    {
        Http::fake(['*' => Http::response([])]);

        $this->assertTrue($this->adapter()->healthCheck()->healthy);

        foreach (['products', 'orders'] as $resource) {
            Http::assertSent(fn (Request $r): bool => str_starts_with($r->url(), self::API.$resource)
                && $r->header('Authorization') === ['Bearer TOKEN-12345']);
        }
    }

    /** Sipariş izni unutulmuş bağlantı sağlıklı SAYILMAZ. */
    #[Test]
    public function a_missing_order_permission_is_unhealthy(): void
    {
        Http::fake([
            self::API.'products*' => Http::response([]),
            self::API.'orders*' => Http::response(['code' => 401, 'errorMessage' => 'Yetkiniz yok'], 401),
        ]);

        $health = $this->adapter()->healthCheck();

        $this->assertFalse($health->healthy);
        $this->assertStringContainsString('sipariş okuma izni', (string) $health->message);
    }

    /** Yetkilendirilmemiş mağazaya kimliksiz istek gitmez. */
    #[Test]
    public function without_an_access_token_nothing_is_sent(): void
    {
        Http::fake();

        $health = $this->adapter(secrets: ['client_id' => 'CID-12345', 'client_secret' => 'CSECRET-123'])->healthCheck();

        $this->assertFalse($health->healthy);
        $this->assertStringContainsString('yetkilendir', (string) $health->message);
        Http::assertNothingSent();
    }

    /** Yenileme anahtarı tek kullanımlık: yanıttaki YENİSİ saklanır. */
    #[Test]
    public function the_rotated_refresh_token_is_kept(): void
    {
        Http::fake(['*' => Http::response([
            'access_token' => 'TOKEN-2', 'expires_in' => 86400, 'token_type' => 'bearer', 'scope' => 'product_read', 'refresh_token' => 'REFRESH-2',
        ])]);

        $fresh = $this->adapter()->refreshCredentials();

        $this->assertSame('TOKEN-2', $fresh->secrets['access_token']);
        $this->assertSame('REFRESH-2', $fresh->secrets['refresh_token']);
        $this->assertSame('CSECRET-123', $fresh->secrets['client_secret']);
        $this->assertEqualsWithDelta(time() + 86400, $fresh->expiresAt?->getTimestamp(), 5);
        $this->assertGreaterThan(time() + 50 * 86400, $fresh->refreshExpiresAt?->getTimestamp());

        Http::assertSent(static fn (Request $r): bool => $r->url() === 'https://magazam.myideasoft.com/oauth/v2/token'
            && str_contains($r->header('Content-Type')[0] ?? '', 'application/x-www-form-urlencoded')
            && ! $r->hasHeader('Authorization')
            && $r['grant_type'] === 'refresh_token'
            && $r['refresh_token'] === 'REFRESH-1'
            && $r['client_secret'] === 'CSECRET-123');
    }

    /** @return iterable<string, array{0: int, 1: array<string, mixed>, 2: ErrorClass}> */
    public static function errors(): iterable
    {
        yield 'geçersiz anahtar' => [401, ['error' => 'invalid_grant', 'error_description' => 'expired'], ErrorClass::AUTHENTICATION];
        yield 'eksik izin 401 kimlik hatası DEĞİL' => [401, ['code' => 401, 'errorMessage' => 'Yetkiniz yok'], ErrorClass::VALIDATION];
        yield 'eksik izin 403' => [403, [], ErrorClass::VALIDATION];
        yield 'doğrulama' => [400, ['errorMessage' => 'x'], ErrorClass::VALIDATION];
        yield 'yok' => [404, [], ErrorClass::NOT_FOUND];
        yield 'sınır 429' => [429, [], ErrorClass::RATE_LIMITED];
        yield 'sunucu' => [503, [], ErrorClass::SERVER_ERROR];
        yield 'yönlendirme başarı DEĞİL' => [301, [], ErrorClass::SERVER_ERROR];
    }

    /** @param array<string, mixed> $body */
    #[Test]
    #[DataProvider('errors')]
    public function errors_are_classified(int $status, array $body, ErrorClass $expected): void
    {
        Http::fake(['*' => Http::response($body, $status)]);

        $adapter = $this->adapter();

        try {
            $adapter->fetchProductPage();
            $this->fail('İstisna bekleniyordu.');
        } catch (RequestException $e) {
            $this->assertSame($expected, $adapter->classifyError($e));
        }
    }

    /** İmza ham gövdeden; sır ya da başlık yoksa reddedilir. */
    #[Test]
    public function webhook_signatures_are_verified_over_the_raw_body(): void
    {
        $raw = '{"id": 1}';
        $good = base64_encode(hash_hmac('sha256', $raw, 'CSECRET-123', true));
        $adapter = $this->adapter();

        $this->assertTrue($adapter->verifyWebhookSignature($raw, ['x-ideashop-hmac-sha256' => [$good]]));
        $this->assertFalse($adapter->verifyWebhookSignature('{"id":1}', ['x-ideashop-hmac-sha256' => [$good]]));
        $this->assertFalse($adapter->verifyWebhookSignature($raw, []));

        $unsigned = base64_encode(hash_hmac('sha256', $raw, '', true));
        [$tenant, $connection] = $this->connection(['access_token' => 'TOKEN-12345'], 'baska.myideasoft.com');
        $this->assertFalse($this->asTenant($tenant, fn () => $this->adapterFor($connection))->verifyWebhookSignature($raw, ['X-Ideashop-Hmac-Sha256' => $unsigned]));
    }

    // ─────────────────────────────────────────────────── içe aktarma

    /** Varyant ayrı ürün; seçenekli ana ürün atlanır; fiyat KDV dahil; TL → TRY. */
    #[Test]
    public function products_are_imported_with_gross_prices(): void
    {
        Http::fake(['*' => Http::response([
            $this->product(['id' => 10, 'sku' => 'TS', 'hasOption' => 1]),
            $this->product([
                'id' => 11, 'sku' => 'TS-M', 'name' => 'Tişört', 'fullName' => 'Tişört Kırmızı M', 'parent' => ['id' => 10],
                'price1' => 100, 'tax' => 20, 'taxIncluded' => 0, 'stockAmount' => 2.7, 'barcode' => '8690000000011',
                'images' => [['originalUrl' => '//cdn.ornek.com/a.jpg'], ['originalUrl' => '']],
            ]),
            $this->product(['id' => 12, 'sku' => '', 'price1' => 59.9, 'taxIncluded' => 1]),
        ])]);

        $page = $this->adapter()->fetchProductPage('9');

        $this->assertFalse($page->hasMore);
        $this->assertCount(2, $page->products);

        [$variant, $simple] = $page->products;

        $this->assertSame('11', $variant->externalId);
        $this->assertSame('Tişört Kırmızı M', $variant->title);
        $this->assertSame('120.00', $variant->price);
        $this->assertSame(2, $variant->quantity);
        $this->assertSame('TRY', $variant->currency);
        $this->assertSame(['https://cdn.ornek.com/a.jpg'], $variant->images);
        $this->assertSame(['external_id' => '11', 'external_parent_id' => '10'], $variant->listingIdentity);

        $this->assertNull($simple->sku);
        $this->assertSame('59.90', $simple->price);

        Http::assertSent(static fn (Request $r): bool => $r['sinceId'] == 9 && $r['sort'] === 'id' && $r['limit'] == 100);
    }

    /** Dolu sayfada imleç SON id'dir. */
    #[Test]
    public function a_full_page_continues_after_the_last_id(): void
    {
        Http::fake(['*' => Http::response(array_map(fn (int $id): array => $this->product(['id' => $id]), range(101, 200)))]);

        $page = $this->adapter()->fetchProductPage();

        $this->assertTrue($page->hasMore);
        $this->assertSame('200', $page->nextCursor);
    }

    /** Beklenmeyen gövde boş katalog sanılmaz. */
    #[Test]
    public function an_unexpected_body_is_not_an_empty_catalog(): void
    {
        Http::fake(['*' => Http::response(['message' => 'bakım'])]);

        $this->expectException(\RuntimeException::class);

        $this->adapter()->fetchProductPage();
    }

    // ─────────────────────────────────────────────────────── stok

    /** Mutlak stok; gövdede fiyat ya da başka alan YOK. */
    #[Test]
    public function stock_is_pushed_as_an_absolute_value_and_nothing_else(): void
    {
        Http::fake(['*' => Http::response($this->product(['id' => 11, 'sku' => 'TS-M', 'stockAmount' => 7]))]);

        $this->assertTrue($this->adapter()->pushInventory($this->stockBatch(7))->successful);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PUT'
            && $r->url() === self::API.'products/11'
            && $r->data() === ['id' => 11, 'stockAmount' => 7]);
    }

    /** `PUT` öbür alanları silerse (belgesiz) başarı SAYILMAZ. */
    #[Test]
    public function a_wiped_sku_in_the_response_stops_the_push(): void
    {
        Http::fake(['*' => Http::response($this->product(['id' => 11, 'sku' => '']))]);

        [$tenant, $connection] = $this->connection();
        $this->asTenant($tenant, fn () => Listing::factory()->create([
            'tenant_id' => $tenant->id, 'channel_connection_id' => $connection->id, 'external_id' => '11',
        ]));

        $result = $this->asTenant($tenant, fn () => $this->adapterFor($connection)->pushInventory($this->stockBatch(7)));

        $this->assertTrue($result->failed());
        $this->assertSame(ErrorClass::VALIDATION, $result->errorClass);
    }

    /** Mutabakat: yalnız sorulan kimlikler, kimlikle eşlenir. */
    #[Test]
    public function inventory_and_prices_are_read_by_id(): void
    {
        Http::fake(['*' => Http::response([
            $this->product(['id' => 11, 'stockAmount' => 4, 'price1' => 100, 'tax' => 10, 'taxIncluded' => 0]),
            $this->product(['id' => 99, 'stockAmount' => 50]),
        ])]);

        $listings = [new Listing(['external_id' => '11']), new Listing(['external_id' => '12'])];
        $adapter = $this->adapter();

        $this->assertSame([11 => 4], $adapter->fetchInventory($listings)->quantitiesByExternalId);
        $this->assertSame([11 => '110.00'], $adapter->fetchPrices($listings)->pricesByExternalId);

        Http::assertSent(static fn (Request $r): bool => $r['ids'] === '11,12');
    }

    // ─────────────────────────────────────────────────────── fiyat

    /** KDV hariç ürüne NET yazılır; eski indirim sıfırlanır; stok alanı yok. */
    #[Test]
    public function prices_follow_the_tax_mode_of_the_product(): void
    {
        Http::fake(['*' => Http::response($this->product(['id' => 11, 'sku' => 'TS-M', 'tax' => 20, 'taxIncluded' => 0, 'discount' => 15]))]);

        $this->assertTrue($this->adapter()->pushPrices($this->priceBatch('240.00'))->successful);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PUT'
            && $r['price1'] == 200 && $r['discount'] === 0 && ! array_key_exists('stockAmount', $r->data()));
    }

    /** KDV dahil ürüne brüt fiyat olduğu gibi. */
    #[Test]
    public function tax_inclusive_products_get_the_gross_price(): void
    {
        Http::fake(['*' => Http::response($this->product(['id' => 11, 'sku' => 'TS-M', 'tax' => 20, 'taxIncluded' => 1]))]);

        $this->assertTrue($this->adapter()->pushPrices($this->priceBatch('240.00'))->successful);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PUT' && $r['price1'] == 240);
    }

    /** 240 TRY, dolar fiyatlı ürüne 240 USD olarak yazılmaz. */
    #[Test]
    public function a_product_in_another_currency_is_not_repriced(): void
    {
        Http::fake(['*' => Http::response($this->product(['id' => 11, 'currency' => ['abbr' => 'USD']]))]);

        $result = $this->adapter()->pushPrices($this->priceBatch('240.00'));

        $this->assertSame(ErrorClass::VALIDATION, $result->errorClass);
        Http::assertNotSent(static fn (Request $r): bool => $r->method() === 'PUT');
    }

    // ─────────────────────────────────────────────────────── kargo

    #[Test]
    public function the_tracking_code_and_status_are_written_together(): void
    {
        Http::fake(['*' => Http::response(['id' => 501, 'status' => 'approved', 'shippingTrackingCode' => null])]);

        $this->assertTrue($this->ship()->successful);

        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PUT' && $r->url() === self::API.'orders/501'
            && $r->data() === ['id' => 501, 'shippingTrackingCode' => 'YK123', 'status' => 'fulfilled']);
    }

    /** Aynı kod yazılıysa ikinci istek yok (müşteri iki kez bilgilendirilmesin). */
    #[Test]
    public function an_already_written_code_is_not_sent_again(): void
    {
        Http::fake(['*' => Http::response(['id' => 501, 'status' => 'fulfilled', 'shippingTrackingCode' => 'yk 123'])]);

        $this->assertTrue($this->ship()->data['already_shipped'] ?? false);
        Http::assertNotSent(static fn (Request $r): bool => $r->method() === 'PUT');
    }

    /** İptal edilmiş sipariş kargoya verildi durumuna ÇEKİLMEZ. */
    #[Test]
    public function a_cancelled_order_is_not_reopened(): void
    {
        Http::fake(['*' => Http::response(['id' => 501, 'status' => 'cancelled'])]);

        $this->assertSame(ErrorClass::VALIDATION, $this->ship()->errorClass);
        Http::assertNotSent(static fn (Request $r): bool => $r->method() === 'PUT');
    }

    /** Teslim edilmiş siparişin durumu geri çekilmez. */
    #[Test]
    public function a_delivered_order_keeps_its_status(): void
    {
        Http::fake(['*' => Http::response(['id' => 501, 'status' => 'delivered', 'shippingTrackingCode' => 'ESKI'])]);

        $this->assertTrue($this->ship()->successful);
        Http::assertSent(static fn (Request $r): bool => $r->method() === 'PUT' && ! array_key_exists('status', $r->data()));
    }

    /** Eksik izin kargo bildirimini düşürür, bağlantıyı değil. */
    #[Test]
    public function a_missing_update_permission_is_validation(): void
    {
        Http::fake(static fn (Request $r) => $r->method() === 'GET'
            ? Http::response(['id' => 501, 'status' => 'approved'])
            : Http::response(['errorMessage' => 'Yetkiniz yok'], 401));

        $result = $this->ship();

        $this->assertSame(ErrorClass::VALIDATION, $result->errorClass);
        $this->assertStringContainsString('sipariş güncelleme izni', (string) $result->errorMessage);
    }

    // ──────────────────────────────────────────────────── yardımcılar

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function product(array $overrides = []): array
    {
        return [
            'id' => 1, 'name' => 'Ürün', 'fullName' => 'Ürün', 'sku' => 'SKU-1', 'barcode' => null, 'stockAmount' => 1,
            'price1' => 10, 'currency' => ['id' => 3, 'label' => 'TL', 'abbr' => 'TL'], 'discount' => 0, 'discountType' => 0,
            'tax' => 20, 'taxIncluded' => 1, 'status' => 1, 'hasOption' => 0, 'parent' => null, 'images' => [],
            ...$overrides,
        ];
    }

    private function stockBatch(int $quantity): InventoryPushBatch
    {
        return new InventoryPushBatch('c1', [new InventoryPushItem(listingId: 'l1', externalId: '11', sku: 'TS-M', quantity: $quantity, version: 1)]);
    }

    private function priceBatch(string $price): PricePushBatch
    {
        return new PricePushBatch(channelConnectionId: 'c1', items: [
            ['listing_id' => 'l1', 'external_id' => '11', 'external_parent_id' => null, 'price' => $price, 'compare_at_price' => null, 'currency' => 'TRY', 'version' => 1],
        ]);
    }

    private function ship(): AdapterResult
    {
        $order = new Order;
        $order->forceFill(['external_id' => '501']);
        $fulfillment = new Fulfillment;
        $fulfillment->forceFill(['tracking_number' => 'YK123', 'carrier' => 'Yurtiçi Kargo']);
        $fulfillment->setRelation('order', $order);

        return $this->adapter()->pushFulfillment($fulfillment);
    }

    /** @param array<string, string>|null $secrets */
    private function adapter(?array $secrets = null): IdeasoftAdapter
    {
        [$tenant, $connection] = $this->connection($secrets);

        return $this->asTenant($tenant, fn () => $this->adapterFor($connection));
    }

    /**
     * @param  array<string, string>|null  $secrets
     * @return array{0: Tenant, 1: ChannelConnection}
     */
    private function connection(?array $secrets = null, string $domain = 'magazam.myideasoft.com'): array
    {
        $secrets ??= ['client_id' => 'CID-12345', 'client_secret' => 'CSECRET-123', 'access_token' => 'TOKEN-12345', 'refresh_token' => 'REFRESH-1'];

        $this->asSystem(fn (): ChannelType => ChannelType::query()->updateOrCreate(['code' => 'ideasoft'], [
            'name' => 'IdeaSoft', 'kind' => 'storefront', 'adapter_class' => IdeasoftAdapter::class,
            'rate_limit_profile' => [], 'supports_webhooks' => false, 'is_active' => false,
        ]));

        $tenant = (new CreateTenant)->run(name: 'IdeaSoft '.uniqid(), owner: User::factory()->create());

        return [$tenant, $this->asTenant($tenant, function () use ($secrets, $domain): ChannelConnection {
            $connection = ChannelConnection::factory()->create([
                'channel_type_code' => 'ideasoft', 'external_account_id' => $domain, 'settings' => [],
            ]);
            app(CredentialVault::class)->store($connection, $secrets);

            return $connection;
        })];
    }

    private function adapterFor(ChannelConnection $connection): IdeasoftAdapter
    {
        return new IdeasoftAdapter($connection, new ChannelHttpClient($connection, app(CredentialVault::class), app(PayloadRedactor::class)));
    }
}
