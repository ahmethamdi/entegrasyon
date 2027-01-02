<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Adapters\Wix\WixAdapter;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\ChannelHttpClient;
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
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\InventoryPushItem;
use App\Support\Logging\PayloadRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsLedgerIntegrity;
use Tests\TestCase;

/**
 * Wix siparişi gerçek zincirle: yoklama → inbox → yönlendirme → ledger.
 */
final class WixOrderSliceTest extends TestCase
{
    use AssertsLedgerIntegrity;
    use RefreshDatabase;

    private const STORES = '215238eb-22a5-4c36-9e7b-e7c08025e04e';

    private const PRODUCT = 'bbbbbbbb-0000-4000-8000-000000000001';

    private const VARIANT = 'cccccccc-0000-4000-8000-000000000001';

    /** @var list<array<string, mixed>> */
    private array $orders = [];

    private int $wixStock = 10;

    protected function setUp(): void
    {
        parent::setUp();

        // Küçük bir Wix: stok kalemini tutar ve mutlak yazmayı uygular.
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/orders/search')) {
                return Http::response(['orders' => $this->orders, 'metadata' => ['hasNext' => false]]);
            }
            if (str_contains($request->url(), '/locations/query')) {
                return Http::response(['storesLocations' => [['id' => 'loc', 'defaultLocation' => true]]]);
            }
            if (str_contains($request->url(), '/inventory-items/query')) {
                return Http::response(['inventoryItems' => [['id' => 'i-1', 'revision' => '1', 'productId' => self::PRODUCT, 'variantId' => self::VARIANT, 'locationId' => 'loc', 'trackQuantity' => true, 'quantity' => $this->wixStock]]]);
            }

            $this->wixStock = $request['inventoryItems'][0]['inventoryItem']['quantity'];

            return Http::response(['results' => [['itemMetadata' => ['id' => 'i-1', 'success' => true]]]]);
        });
    }

    /** Wix satışı kendi düşer; biz MUTLAK değer yazdığımız için ikinci kez düşmez. */
    #[Test]
    public function a_sale_is_counted_once_on_both_sides(): void
    {
        [$tenant, $connection] = $this->setUpConnection();
        $kupa = $this->variant($tenant, 'KUPA-01');
        $this->seedStock($tenant, $kupa, 10);

        $this->wixStock = 7;
        $this->orders = [$this->order('o-1', [$this->line('l-1', 'KUPA-01', 3)])];
        $this->poll($tenant);
        $this->poll($tenant);

        $available = $this->availableFor($tenant, $kupa);
        $this->assertSame(7, $available);

        $this->asTenant($tenant, fn () => (new WixAdapter($connection, new ChannelHttpClient($connection, app(CredentialVault::class), app(PayloadRedactor::class))))
            ->pushInventory(new InventoryPushBatch('c', [new InventoryPushItem('l', self::PRODUCT.':'.self::VARIANT, 'KUPA-01', $available, 1)])));
        $this->assertSame(7, $this->wixStock);

        $order = $this->asTenant($tenant, fn () => Order::query()->where('external_id', 'o-1')->firstOrFail());
        $this->assertSame('10001', $order->external_number);
        $this->assertSame('EUR', $order->currency);
        $this->assertSame('not_paid', $order->financial_status);
        $this->assertSame('awaiting_shipment', $order->state);
        $this->assertLedgerMatchesProjection($tenant->id, $this->warehouse($tenant)->id, $kupa->id);
    }

    /** Kargo ve ödeme güncellemesi durumu değiştirir, stoğa dokunmaz. */
    #[Test]
    public function payment_and_shipping_updates_do_not_move_stock(): void
    {
        [$tenant] = $this->setUpConnection();
        $kupa = $this->variant($tenant, 'KUPA-01');
        $this->seedStock($tenant, $kupa, 10);

        $lines = [$this->line('l-1', 'KUPA-01', 3)];
        $this->orders = [$this->order('o-1', $lines)];
        $this->poll($tenant);
        $this->orders = [$this->order('o-1', $lines, ['paymentStatus' => 'PAID', 'fulfillmentStatus' => 'FULFILLED'])];
        $this->poll($tenant);

        $order = $this->asTenant($tenant, fn () => Order::query()->where('external_id', 'o-1')->firstOrFail());
        $this->assertSame(['fulfilled', 'paid', 'shipped'], [$order->status, $order->financial_status, $order->state]);
        $this->assertSame(7, $this->availableFor($tenant, $kupa));
    }

    /**
     * Para iadesi stoğu geri eklemez; `restockQuantity` TOPLAMDIR ve iptal,
     * iade edilmiş adedi ikinci kez eklemez.
     */
    #[Test]
    public function only_restocked_units_return_and_never_twice(): void
    {
        [$tenant] = $this->setUpConnection();
        $kupa = $this->variant($tenant, 'KUPA-01');
        $this->seedStock($tenant, $kupa, 10);

        $step = function (array $line, array $order = []) use ($tenant, $kupa): int {
            $this->orders = [$this->order('o-1', [[...$this->line('l-1', 'KUPA-01', 4), ...$line]], $order)];
            $this->poll($tenant);

            return $this->availableFor($tenant, $kupa);
        };

        $this->assertSame(6, $step([]));
        $this->assertSame(6, $step(['refundQuantity' => 2], ['paymentStatus' => 'PARTIALLY_REFUNDED']));
        $this->assertSame(7, $step(['refundQuantity' => 2, 'restockQuantity' => 1], ['paymentStatus' => 'PARTIALLY_REFUNDED']));
        $this->assertSame(8, $step(['refundQuantity' => 2, 'restockQuantity' => 2], ['paymentStatus' => 'PARTIALLY_REFUNDED']));
        $this->assertSame(2, (int) DB::table('order_refund_lines')->sum('quantity'));
        $this->assertSame(10, $step(['refundQuantity' => 4, 'restockQuantity' => 2], ['status' => 'CANCELED']));

        $this->assertLedgerMatchesProjection($tenant->id, $this->warehouse($tenant)->id, $kupa->id);
    }

    /** Ödenmemiş taslak, reddedilen, test ve bağlantı öncesi sipariş stok düşürmez. */
    #[Test]
    public function orders_that_are_not_new_sales_are_skipped(): void
    {
        [$tenant] = $this->setUpConnection();
        $kupa = $this->variant($tenant, 'KUPA-01');
        $this->seedStock($tenant, $kupa, 10);

        $lines = [$this->line('l-1', 'KUPA-01', 1)];
        $this->orders = [
            $this->order('o-1', $lines, ['status' => 'PENDING']),
            $this->order('o-2', $lines, ['status' => 'REJECTED']),
            $this->order('o-3', $lines, ['status' => 'INITIALIZED']),
            $this->order('o-4', $lines, ['demo' => true]),
            $this->order('o-5', $lines, ['createdDate' => '2025-09-01T10:00:00.000Z', 'fulfillmentStatus' => 'FULFILLED']),
            $this->order('o-6', $lines, ['status' => 'YENI_DURUM']),
        ];
        $this->poll($tenant);

        $this->assertSame(10, $this->availableFor($tenant, $kupa));
        $this->assertSame(0, $this->asTenant($tenant, fn () => Order::query()->count()));
        $this->assertSame(['o-6:YENI_DURUM:NOT_PAID:NOT_FULFILLED'], $this->asTenant($tenant, fn () => InboxMessage::query()->pluck('external_event_id')->all()));
    }

    /** Bağlı ürünün kimliği, Wix'teki yanıltıcı SKU'nun önüne geçer. */
    #[Test]
    public function the_linked_variant_wins_over_a_misleading_sku(): void
    {
        [$tenant, $connection] = $this->setUpConnection();
        $linked = $this->variant($tenant, 'WIX-ABC');
        $other = $this->variant($tenant, 'AYNI');
        $this->seedStock($tenant, $linked, 10);
        $this->seedStock($tenant, $other, 10);
        $this->asTenant($tenant, fn () => Listing::factory()->create([
            'channel_connection_id' => $connection->id, 'variant_id' => $linked->id, 'external_id' => self::PRODUCT.':'.self::VARIANT,
        ]));

        // İkinci kalem Wix Stores ürünü değil: kimliği kullanılmaz, SKU'su boş.
        $foreign = $this->line('l-2', '', 1);
        $foreign['catalogReference']['appId'] = 'baska-uygulama';
        $this->orders = [$this->order('o-1', [$this->line('l-1', 'AYNI', 2), $foreign])];
        $this->poll($tenant);

        $this->assertSame(8, $this->availableFor($tenant, $linked));
        $this->assertSame(10, $this->availableFor($tenant, $other));
    }

    /** Alıcı bilgisi gelen kutusuna hiç yazılmaz. */
    #[Test]
    public function buyer_data_is_not_stored(): void
    {
        [$tenant] = $this->setUpConnection();
        $this->orders = [$this->order('o-1', [$this->line('l-1', 'KUPA-01', 1)], [
            'buyerInfo' => ['email' => 'alici@example.com'],
            'billingInfo' => ['contactDetails' => ['firstName' => 'Aliciadi']],
            'shippingInfo' => ['logistics' => ['shippingDestination' => ['address' => ['city' => 'Sehiradi']]]],
        ])];
        $this->poll($tenant);

        $stored = (string) json_encode($this->asTenant($tenant, fn () => InboxMessage::query()->get()->map->payload));
        $this->assertStringContainsString('KUPA-01', $stored);
        foreach (['alici@', 'Aliciadi', 'Sehiradi'] as $private) {
            $this->assertStringNotContainsString($private, $stored);
        }
    }

    /** @return array<string, mixed> */
    private function line(string $id, string $sku, int $quantity): array
    {
        return [
            'id' => $id, 'quantity' => $quantity, 'productName' => ['original' => 'Kupa'], 'physicalProperties' => ['sku' => $sku],
            'price' => ['amount' => '10.00'], 'lineItemPrice' => ['amount' => (string) (10 * $quantity)],
            'catalogReference' => ['appId' => self::STORES, 'catalogItemId' => self::PRODUCT, 'options' => ['variantId' => self::VARIANT]],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function order(string $id, array $lines, array $extra = []): array
    {
        return [
            'id' => $id, 'number' => '10001', 'createdDate' => '2025-10-09T10:00:00.000Z', 'updatedDate' => '2025-10-09T11:00:00.000Z',
            'status' => 'APPROVED', 'paymentStatus' => 'NOT_PAID', 'fulfillmentStatus' => 'NOT_FULFILLED', 'currency' => 'EUR',
            'priceSummary' => ['subtotal' => ['amount' => '30.00'], 'total' => ['amount' => '30.00']],
            'lineItems' => $lines, ...$extra,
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
        $tenant = (new CreateTenant)->run(name: 'Wix Dilim '.uniqid(), owner: User::factory()->create());

        $this->asSystem(fn () => ChannelType::query()->updateOrCreate(['code' => 'wix'], [
            'name' => 'Wix', 'kind' => 'storefront', 'adapter_class' => WixAdapter::class,
            'supports_webhooks' => false, 'is_active' => true,
        ]));

        $connection = $this->asTenant($tenant, function (): ChannelConnection {
            $connection = ChannelConnection::factory()->create([
                'channel_type_code' => 'wix', 'external_account_id' => 'site', 'status' => 'active',
                'connected_at' => now()->setDate(2025, 10, 1),
                'settings' => [WixAdapter::SITE_ID_KEY => 'site', WixAdapter::CURRENCY_KEY => 'EUR'],
            ]);

            app(CredentialVault::class)->store($connection, [WixAdapter::API_KEY_SECRET => 'IST.anahtar']);

            return $connection;
        });

        return [$tenant, $connection];
    }
}
