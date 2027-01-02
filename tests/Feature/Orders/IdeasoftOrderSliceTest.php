<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Adapters\Ideasoft\IdeasoftAdapter;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsLedgerIntegrity;
use Tests\TestCase;

/**
 * IdeaSoft siparişi stoğu düşürür, iptali geri ekler — zincir gerçek
 * sınıflarla (TicimaxOrderSliceTest'in kardeşi).
 */
final class IdeasoftOrderSliceTest extends TestCase
{
    use AssertsLedgerIntegrity;
    use RefreshDatabase;

    private string $status = 'approved';

    private string $payment = 'success';

    private string $createdAt = '2026-10-08T11:30:00+0300';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(fn () => Http::response([$this->order()]));
    }

    #[Test]
    public function an_order_reduces_stock_once_and_its_cancellation_returns_it(): void
    {
        [$tenant] = $this->setUpConnection();
        $kupa = $this->variant($tenant, 'KUPA-01');
        $this->seedStock($tenant, $kupa, 10);

        $this->poll($tenant);
        $this->assertSame(7, $this->availableFor($tenant, $kupa));

        $order = $this->asTenant($tenant, fn () => Order::query()->where('external_id', '501')->firstOrFail());
        $this->assertSame('ID-501', $order->external_number);
        $this->assertSame('2026-10-08T08:30:00+00:00', $order->placed_at->toIso8601String());
        $this->assertSame('TRY', $order->currency);
        $this->assertSame('150.00', (string) $order->grand_total);

        // Kargoya verilmesi stoğu ikinci kez düşürmez, durumu ilerletir.
        $this->status = 'fulfilled';
        $this->poll($tenant);
        $this->assertSame(7, $this->availableFor($tenant, $kupa));
        $this->assertSame('fulfilled', $this->asTenant($tenant, fn () => $order->fresh()->status));

        // Sonraki durum ayrı olaydır; aynı kimliği taşısaydı yutulurdu.
        $this->status = 'delivered';
        $this->poll($tenant);
        $this->assertSame('delivered', $this->asTenant($tenant, fn () => $order->fresh()->status));

        $this->status = 'cancelled';
        $this->poll($tenant);
        $this->poll($tenant);
        $this->assertSame(10, $this->availableFor($tenant, $kupa));

        $this->assertLedgerMatchesProjection($tenant->id, $this->warehouse($tenant)->id, $kupa->id);

        // Süzgeç yalnız gün alır; sıralama id.
        Http::assertSent(static fn (Request $r): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r['startUpdatedAt']) === 1
            && $r['sort'] === 'id');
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

    /** Bağlantıdan önceki satış açılış stoğuna zaten yansımıştır. */
    #[Test]
    public function an_order_placed_before_the_connection_is_not_ingested(): void
    {
        $this->createdAt = '2026-09-30T23:00:00+0300';
        $this->status = 'fulfilled';

        $this->assertStockUntouched();
    }

    /** Yarım kalan kart ödemesi stok düşürmez; ödeme geçince alınır. */
    #[Test]
    public function an_unfinished_payment_waits(): void
    {
        $this->status = 'waiting_for_approval';
        $this->payment = 'in_transaction';

        [$tenant, $kupa] = $this->assertStockUntouched();

        $this->payment = 'success';
        $this->poll($tenant);
        $this->assertSame(7, $this->availableFor($tenant, $kupa));
    }

    #[Test]
    public function a_failed_payment_is_not_an_order(): void
    {
        $this->payment = 'failed';

        $this->assertStockUntouched();
    }

    #[Test]
    public function an_order_first_seen_cancelled_changes_nothing(): void
    {
        $this->status = 'cancelled';

        $this->assertStockUntouched();
    }

    /** Para iadesi malın döndüğünü söylemez: stok EKLENMEZ. */
    #[Test]
    public function a_refund_does_not_restock(): void
    {
        [$tenant] = $this->setUpConnection();
        $kupa = $this->variant($tenant, 'KUPA-01');
        $this->seedStock($tenant, $kupa, 10);
        $this->poll($tenant);

        $this->status = 'refunded';
        $this->poll($tenant);

        $this->assertSame(7, $this->availableFor($tenant, $kupa));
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
            'id' => 501, 'transactionId' => 'ID-501', 'status' => $this->status, 'paymentStatus' => $this->payment,
            'customerFirstname' => 'Ayşe', 'customerEmail' => 'musteri@ornek.com', 'customerPhone' => '5550000000',
            'currency' => 'TL', 'amount' => 125, 'taxAmount' => 25, 'generalAmount' => 150, 'finalAmount' => 150, 'shippingAmount' => 0,
            'createdAt' => $this->createdAt, 'updatedAt' => '2026-10-08T12:00:00+0300',
            'shippingAddress' => ['address' => 'Gizli Sokak 1'],
            'orderItems' => [[
                'id' => 9001, 'productName' => 'Kupa', 'productSku' => 'KUPA-01', 'productPrice' => 50, 'productCurrency' => 'TL',
                'productQuantity' => 3, 'productTax' => 20, 'product' => ['id' => 101, 'name' => 'Kupa'],
            ]],
        ];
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
        $tenant = (new CreateTenant)->run(name: 'IdeaSoft Dilim '.uniqid(), owner: User::factory()->create());

        $this->asSystem(fn () => ChannelType::query()->updateOrCreate(
            ['code' => 'ideasoft'],
            [
                'name' => 'IdeaSoft',
                'kind' => 'storefront',
                'adapter_class' => IdeasoftAdapter::class,
                'capabilities' => [
                    'catalog' => false, 'catalog_import' => true, 'inventory' => true, 'pricing' => true,
                    'orders' => true, 'taxonomy' => false, 'approval' => false, 'fulfillment' => true,
                ],
                'rate_limit_profile' => ['requests_per_second' => 50, 'burst_capacity' => 50],
                'supports_webhooks' => false,
                'is_active' => true,
            ],
        ));

        $connection = $this->asTenant($tenant, function (): ChannelConnection {
            $connection = ChannelConnection::factory()->create([
                'channel_type_code' => 'ideasoft',
                'external_account_id' => 'magazam.myideasoft.com',
                'status' => 'active',
                'connected_at' => now()->setDate(2026, 10, 1),
                'settings' => [],
            ]);

            app(CredentialVault::class)->store($connection, ['client_id' => 'CID-12345', 'client_secret' => 'CSECRET-123', 'access_token' => 'TOKEN-12345']);

            return $connection;
        });

        return [$tenant, $connection];
    }
}
