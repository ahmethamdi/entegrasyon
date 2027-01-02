<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Adapters\Tsoft\TsoftAdapter;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Registry\AdapterRegistry;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Actions\ApplyMovement;
use App\Domain\Inventory\Enums\MovementType;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Messaging\Jobs\ProcessInboxMessage;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Routing\OrderEventRouter;
use App\Domain\Orders\Support\PollChannelOrders;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsLedgerIntegrity;
use Tests\TestCase;

/**
 * T-Soft siparişi stoğu düşürür, iptali geri ekler — zincir gerçek
 * sınıflarla (TicimaxOrderSliceTest'in kardeşi).
 */
final class TsoftOrderSliceTest extends TestCase
{
    use AssertsLedgerIntegrity;
    use RefreshDatabase;

    private int $status = 2;

    private string $createdAt = '2026-10-08T08:30:00.000000Z';

    private ?string $deliveredAt = null;

    private bool $marketplace = false;

    /** Sipariş durumu hiç değişmediyse `updatedAt` boştur ve ikinci geçişte çıkmaz. */
    private bool $inPlacedPass = true;

    private bool $inUpdatedPass = false;

    private bool $withIncluded = true;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(function (Request $r) {
            if (str_ends_with($r->url(), 'order/orders/1042/items')) {
                return Http::response(['data' => $this->items()]);
            }

            $updatedPass = str_contains(urldecode($r->url()), 'rangeBetween.updatedAt');

            return Http::response(($updatedPass ? $this->inUpdatedPass : $this->inPlacedPass)
                ? ['data' => [$this->order()], ...$this->withIncluded ? ['included' => $this->items()] : []]
                : ['data' => []]);
        });
    }

    #[Test]
    public function an_order_reduces_stock_once_and_its_cancellation_returns_it(): void
    {
        [$tenant] = $this->setUpConnection();
        $kupa = $this->variant($tenant, 'KUPA-01');
        $this->seedStock($tenant, $kupa, 10);

        $this->poll($tenant);
        $this->assertSame(7, $this->availableFor($tenant, $kupa));

        $order = $this->asTenant($tenant, fn () => Order::query()->where('external_id', '1042')->firstOrFail());
        $this->assertSame('TS-1042', $order->external_number);
        $this->assertSame('2026-10-08T08:30:00+00:00', $order->placed_at->toIso8601String());
        $this->assertSame('TRY', $order->currency);
        $this->assertSame('180.00', (string) $order->grand_total);

        // `totalSalePrice` KDV dahil BİRİM fiyattır; satır toplamı adetle çarpılır.
        $line = $this->asTenant($tenant, fn () => $order->lines()->firstOrFail());
        $this->assertSame('60.00', (string) $line->unit_price);
        $this->assertSame('180.00', (string) $line->line_total);

        // Eski sipariş artık yalnız "değişenler" geçişinde görünür.
        [$this->inPlacedPass, $this->inUpdatedPass] = [false, true];

        $this->status = 4;
        $this->poll($tenant);
        $this->assertSame(7, $this->availableFor($tenant, $kupa));
        $this->assertSame('shipped', $this->asTenant($tenant, fn () => $order->fresh()->status));

        $this->status = 6;
        $this->deliveredAt = '2026-10-10T08:00:00.000000Z';
        $this->poll($tenant);
        $this->assertSame('delivered', $this->asTenant($tenant, fn () => $order->fresh()->status));

        $this->status = 9;
        $this->poll($tenant);
        $this->poll($tenant);
        $this->assertSame(10, $this->availableFor($tenant, $kupa));

        $this->assertLedgerMatchesProjection($tenant->id, $this->warehouse($tenant)->id, $kupa->id);
    }

    /** Süzgeçler Türkiye saatiyle; sıralama id (sayfa sınırında sipariş atlanmasın). */
    #[Test]
    public function both_passes_are_sent_in_the_store_time_zone(): void
    {
        [$tenant, $connection] = $this->setUpConnection();

        $this->asTenant($tenant, function () use ($connection): void {
            $adapter = app(AdapterRegistry::class)->for($connection);
            $since = CarbonImmutable::parse('2026-10-08T21:30:00Z');

            $first = $adapter->fetchOrders($since);
            $this->assertTrue($first->hasMore);
            $this->assertFalse($adapter->fetchOrders($since, $first->nextCursor)->hasMore);
        });

        $queries = Http::recorded()->map(static function (array $pair): array {
            parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

            return $query;
        })->values()->all();

        // 21:30 UTC = ertesi gün 00:30; bir saatlik pay önceki günü de alır.
        $this->assertSame('2026-10-08,', $queries[0]['filter']['placedBetween']);
        $this->assertSame('2026-10-09 00:30:00,', $queries[1]['filter']['rangeBetween.updatedAt']);
        $this->assertSame(['id', 'id'], array_column($queries, 'sort'));
        $this->assertSame(['items', 'items'], array_column($queries, 'include'));
    }

    /** Kişisel veri adapter'dan hiç çıkmaz (çekirdeğin maskesine bırakılmaz). */
    #[Test]
    public function personal_data_never_leaves_the_adapter(): void
    {
        [$tenant, $connection] = $this->setUpConnection();

        $page = $this->asTenant($tenant, fn () => app(AdapterRegistry::class)->for($connection)->fetchOrders(now()));
        $payload = (string) json_encode($page->orders, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('KUPA-01', $payload);

        foreach (['Ayşe', 'musteri@ornek.com', '5550000000', 'Gizli Sokak'] as $personal) {
            $this->assertStringNotContainsString($personal, $payload);
        }
    }

    /** Kalemler yanıta eklenmemişse ayrıca okunur; sipariş stoksuz kalmaz. */
    #[Test]
    public function missing_lines_are_read_separately(): void
    {
        $this->withIncluded = false;
        [$tenant] = $this->setUpConnection();
        $kupa = $this->variant($tenant, 'KUPA-01');
        $this->seedStock($tenant, $kupa, 10);

        $this->poll($tenant);

        $this->assertSame(7, $this->availableFor($tenant, $kupa));
    }

    /** Bağlantıdan önceki satış açılış stoğuna zaten yansımıştır. */
    #[Test]
    public function an_order_placed_before_the_connection_is_not_ingested(): void
    {
        $this->createdAt = '2026-09-30T20:00:00.000000Z';
        $this->status = 4;

        $this->assertStockUntouched();
    }

    /** Ödemesi bitmemiş sipariş stok düşürmez; tamamlanınca alınır. */
    #[Test]
    public function an_incomplete_order_waits(): void
    {
        $this->status = 1;

        [$tenant, $kupa] = $this->assertStockUntouched();

        $this->status = 2;
        $this->poll($tenant);
        $this->assertSame(7, $this->availableFor($tenant, $kupa));
    }

    /** T-Soft'un pazaryerinden çektiği sipariş ikinci kez stok düşürmez. */
    #[Test]
    public function a_marketplace_order_is_left_to_the_marketplace_connection(): void
    {
        $this->marketplace = true;

        $this->assertStockUntouched();
    }

    #[Test]
    public function an_order_first_seen_cancelled_changes_nothing(): void
    {
        $this->status = 9;

        $this->assertStockUntouched();
    }

    /** @return array{0: Tenant, 1: Variant} */
    private function assertStockUntouched(): array
    {
        [$tenant] = $this->setUpConnection();
        $kupa = $this->variant($tenant, 'KUPA-01');
        $this->seedStock($tenant, $kupa, 10);

        $this->poll($tenant);

        $this->assertSame(10, $this->availableFor($tenant, $kupa));
        $this->assertSame(0, $this->asTenant($tenant, fn (): int => Order::query()->count()));

        return [$tenant, $kupa];
    }

    /** @return array<string, mixed> */
    private function order(): array
    {
        return [
            'type' => 'orders', 'id' => '1042',
            'attributes' => [
                'orderNumber' => 'TS-1042', 'orderStatus' => $this->status, 'currency' => 'TL', 'orderTotal' => 180, 'productsTotal' => 180,
                'cargoTotal' => 0, 'cargoNumber' => '', 'createdAt' => $this->createdAt, 'updatedAt' => null, 'deliveredAt' => $this->deliveredAt,
                'isMarketplace' => $this->marketplace, 'platform' => 'website',
                'customerFirstName' => 'Ayşe', 'customerEmail' => 'musteri@ornek.com', 'customerPhone' => '5550000000', 'generalOrderNote' => 'Gizli Sokak 1',
            ],
            'relationships' => ['items' => ['data' => [['type' => 'order-products', 'id' => '5521']]]],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function items(): array
    {
        return [['type' => 'order-products', 'id' => '5521', 'attributes' => [
            'productId' => 45789, 'variantId' => 90211, 'productName' => 'Kupa', 'variantName' => 'Mavi', 'productCode' => 'KUPA', 'sku' => 'KUPA-01',
            'barcode' => '', 'quantity' => 3, 'quantityRefund' => 1, 'salePrice' => '50.00000000', 'totalSalePrice' => '60.00000000', 'taxRate' => 20,
        ]]];
    }

    private function poll(Tenant $tenant): void
    {
        app(PollChannelOrders::class)->run();

        $ids = $this->asTenant($tenant, fn (): array => InboxMessage::query()
            ->where('status', 'pending')
            ->orderBy('received_at')
            ->orderBy('id')
            ->pluck('id')
            ->all());

        foreach ($ids as $id) {
            (new ProcessInboxMessage($tenant->id, $id))->handle(app(OrderEventRouter::class));
        }
    }

    private function availableFor(Tenant $tenant, Variant $variant): int
    {
        return (int) $this->asTenant($tenant, fn () => DB::table('inventory_levels')
            ->where('tenant_id', $tenant->id)
            ->where('variant_id', $variant->id)
            ->value('available'));
    }

    private function variant(Tenant $tenant, string $sku): Variant
    {
        return $this->asTenant($tenant, function () use ($sku): Variant {
            $product = Product::factory()->create();

            return Variant::factory()->create(['product_id' => $product->id, 'sku' => $sku]);
        });
    }

    private function seedStock(Tenant $tenant, Variant $variant, int $quantity): void
    {
        $this->asTenant($tenant, fn () => app(ApplyMovement::class)->run(
            warehouseId: $this->warehouse($tenant)->id,
            variantId: $variant->id,
            type: MovementType::IMPORT,
            quantity: $quantity,
            idempotencyKey: 'import:'.$variant->id,
            sourceType: 'test',
        ));
    }

    private function warehouse(Tenant $tenant): Warehouse
    {
        return $this->asTenant($tenant, fn (): Warehouse => Warehouse::query()
            ->where('is_default', true)
            ->firstOrFail());
    }

    /** @return array{0: Tenant, 1: ChannelConnection} */
    private function setUpConnection(): array
    {
        $tenant = (new CreateTenant)->run(name: 'T-Soft Dilim '.uniqid(), owner: User::factory()->create());

        $this->asSystem(fn () => ChannelType::query()->updateOrCreate(
            ['code' => 'tsoft'],
            [
                'name' => 'T-Soft',
                'kind' => 'storefront',
                'adapter_class' => TsoftAdapter::class,
                'capabilities' => [
                    'catalog' => true, 'catalog_import' => true, 'inventory' => true, 'pricing' => true,
                    'orders' => true, 'taxonomy' => false, 'approval' => false, 'fulfillment' => true,
                ],
                'rate_limit_profile' => ['requests_per_second' => 50, 'burst_capacity' => 50],
                'supports_webhooks' => false,
                'is_active' => true,
            ],
        ));

        $connection = $this->asTenant($tenant, function (): ChannelConnection {
            $connection = ChannelConnection::factory()->create([
                'channel_type_code' => 'tsoft',
                'external_account_id' => 'magazam.tsoft.biz',
                'status' => 'active',
                'connected_at' => now()->setDate(2026, 10, 1),
                'settings' => [TsoftAdapter::SETTING_CANCELLED_STATUS => '9', TsoftAdapter::SETTING_SHIPPED_STATUS => '4'],
            ]);

            app(CredentialVault::class)->store($connection, ['client_id' => 'CID-12345', 'client_secret' => 'CSECRET-123', 'access_token' => 'TOKEN-12345']);

            return $connection;
        });

        return [$tenant, $connection];
    }
}
