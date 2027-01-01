<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Adapters\Peaksite\PeaksiteAdapter;
use App\Domain\Channels\Adapters\Peaksite\PeaksiteOrderNormalizer;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Actions\ApplyMovement;
use App\Domain\Inventory\Actions\LockInventoryRows;
use App\Domain\Inventory\Enums\MovementType;
use App\Domain\Inventory\Support\MovementKey;
use App\Domain\Messaging\Jobs\ProcessInboxMessage;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Enums\OrderState;
use App\Domain\Orders\Models\Order;
use App\Support\Logging\PayloadRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Uid\UuidV7;
use Tests\TestCase;

/**
 * Peaksite siparişleri — imzalı webhook (zarflı gövde) → inbox → sipariş +
 * stok; kaçan webhook `reconcile:orders` ile kurtarılır. Peaksite'a başka
 * kanaldan aktarılmış sipariş (`source_name`) ALINMAZ: aynı satış iki kez
 * düşerdi.
 */
final class PeaksiteOrderSliceTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'pk-webhook-sirri';

    private const SHOP = 'lavanta.peaksite.io';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.peaksite.webhook_secret', self::SECRET);
        Queue::fake();
    }

    #[Test]
    public function a_storefront_order_webhook_creates_the_order_and_deducts_stock(): void
    {
        [$tenant, $connection, $variant, $warehouse] = $this->shop(stock: 10);

        $this->deliver($connection, 'orders/create', $this->order(1043, $variant->sku, 2))->assertStatus(202);
        $this->processAll($tenant);

        $order = $this->asTenant($tenant, fn () => Order::query()->where('external_id', '1043')->firstOrFail());
        $this->assertSame('1043', (string) $order->external_number);
        $this->assertSame(8, $this->onHand($tenant, $warehouse, $variant));
    }

    #[Test]
    public function an_order_imported_into_peaksite_from_another_channel_is_ignored(): void
    {
        [$tenant, $connection, $variant, $warehouse] = $this->shop(stock: 10);

        foreach (['trendyol', 'import'] as $i => $source) {
            $this->deliver($connection, 'orders/create', $this->order(2000 + $i, $variant->sku, 3, source: $source))->assertStatus(202);
        }
        $this->processAll($tenant);

        $this->assertSame(0, $this->asTenant($tenant, fn (): int => Order::query()->count()));
        $this->assertSame(10, $this->onHand($tenant, $warehouse, $variant));
    }

    #[Test]
    public function a_refund_put_back_on_the_shelf_restocks_once_and_records_the_money(): void
    {
        [$tenant, $connection, $variant, $warehouse] = $this->shop(stock: 10);

        $this->deliver($connection, 'orders/create', $this->order(1060, $variant->sku, 3));
        $this->processAll($tenant);
        $this->assertSame(7, $this->onHand($tenant, $warehouse, $variant));

        // Peaksite aynı iadeyi iki kez gönderse de (yeniden deneme) bir kez stoklanır
        $refund = $this->refund(301, orderId: 1060, lineId: 10600, quantity: 2, restock: true);
        $this->deliverRefund($connection, $refund);
        $this->deliverRefund($connection, $refund);
        $this->processAll($tenant);

        $this->assertSame(9, $this->onHand($tenant, $warehouse, $variant));
        $refunds = $this->asSystem(fn () => DB::table('order_refunds')->get(['external_refund_id', 'amount', 'shipping_amount', 'reason']));
        $this->assertCount(1, $refunds);
        $this->assertSame('301', $refunds[0]->external_refund_id);
        $this->assertSame('229.90', number_format((float) $refunds[0]->amount, 2, '.', ''));
        $this->assertSame('29.90', number_format((float) $refunds[0]->shipping_amount, 2, '.', ''));
        $this->assertSame('Beden uymadı', $refunds[0]->reason);
    }

    #[Test]
    public function a_missed_refund_webhook_is_recovered_by_reconciliation_exactly_once(): void
    {
        [$tenant, $connection, $variant, $warehouse] = $this->shop(stock: 10);

        $node = $this->graphqlOrder(5003, $variant->sku, 3) + ['refunds' => [[
            'id' => 'gid://peaksite/Refund/401', 'note' => 'Kusurlu', 'createdAt' => now()->toIso8601String(),
            'totalRefunded' => ['amount' => '100.00'], 'shippingRefunded' => ['amount' => '0.00'],
            'refundLineItems' => [['lineItemId' => 'gid://peaksite/LineItem/50031', 'quantity' => 2, 'restocked' => true, 'subtotal' => ['amount' => '100.00']]],
        ]]];
        Http::fake(fn () => Http::response(['data' => ['orders' => [
            'edges' => [['node' => $node]],
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'c1'],
        ]]]));

        // Sipariş de iadesi de kaçmış: tarama ikisini birden getirir
        $this->artisan('reconcile:orders')->assertSuccessful();
        $this->processAll($tenant);

        $this->assertSame(9, $this->onHand($tenant, $warehouse, $variant));   // 10 − 3 + 2
        $this->assertSame(['401'], $this->asSystem(fn (): array => DB::table('order_refunds')->pluck('external_refund_id')->all()));

        // Sonraki tarama ve geç gelen webhook iadeyi ikinci kez uygulamaz
        $this->artisan('reconcile:orders')->assertSuccessful();
        $this->deliverRefund($connection, $this->refund(401, orderId: 5003, lineId: 50031, quantity: 2, restock: true));
        $this->processAll($tenant);

        $this->assertSame(9, $this->onHand($tenant, $warehouse, $variant));
        $this->assertSame(1, $this->asSystem(fn (): int => DB::table('order_refunds')->count()));
    }

    #[Test]
    public function reconciliation_skips_a_refund_we_already_recorded(): void
    {
        [$tenant, $connection, $variant] = $this->shop(stock: 10);

        $this->deliver($connection, 'orders/create', $this->order(1070, $variant->sku, 1));
        $this->deliverRefund($connection, $this->refund(402, orderId: 1070, lineId: 10700, quantity: 1, restock: true));
        $this->processAll($tenant);

        $node = $this->graphqlOrder(1070, $variant->sku, 1) + ['refunds' => [[
            'id' => 'gid://peaksite/Refund/402', 'note' => null, 'createdAt' => now()->toIso8601String(),
            'totalRefunded' => ['amount' => '229.90'], 'shippingRefunded' => ['amount' => '29.90'],
            'refundLineItems' => [['lineItemId' => 'gid://peaksite/LineItem/10700', 'quantity' => 1, 'restocked' => true, 'subtotal' => ['amount' => '200.00']]],
        ]]];
        Http::fake(fn () => Http::response(['data' => ['orders' => ['edges' => [['node' => $node]], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]]));

        // Kayıtlı iade (eski referansla işlenmiş olabilir) için olay üretilmez
        $page = $this->asTenant($tenant, fn () => $this->adapter($connection)->fetchOrdersForReconciliation(now()->subHour()));
        $this->assertSame(['orders/create'], array_map(static fn ($e) => $e->eventType, $page->events));
    }

    #[Test]
    public function a_damaged_item_refund_records_the_money_but_does_not_restock(): void
    {
        [$tenant, $connection, $variant, $warehouse] = $this->shop(stock: 10);

        $this->deliver($connection, 'orders/create', $this->order(1061, $variant->sku, 2));
        $this->processAll($tenant);

        $this->deliverRefund($connection, $this->refund(302, orderId: 1061, lineId: 10610, quantity: 1, restock: false));
        $this->processAll($tenant);

        $this->assertSame(8, $this->onHand($tenant, $warehouse, $variant));
        $this->assertSame(1, $this->asSystem(fn (): int => DB::table('order_refunds')->count()));

        // Stok değişmese de iade sipariş ekranında görünür
        $order = $this->asTenant($tenant, fn () => Order::query()->where('external_id', '1061')->firstOrFail());
        $this->actingAs($this->owner)->get('/orders/'.$order->id)->assertInertia(fn ($page) => $page
            ->where('order.refundedTotal', '229.90')
            ->where('order.refunds.0.reason', 'Beden uymadı')
            ->where('order.refunds.0.shippingAmount', '29.90')
            ->where('order.refunds.0.lines.0.quantity', 1)
            ->where('order.refunds.0.lines.0.restock', false));
    }

    #[Test]
    public function refunds_of_orders_we_never_took_are_skipped_without_waiting(): void
    {
        [$tenant, $connection, $variant, $warehouse] = $this->shop(stock: 10);

        // Trendyol'dan Peaksite'a aktarılmış sipariş ve bağlantıdan önce verilmiş sipariş
        $this->deliverRefund($connection, $this->refund(303, orderId: 2000, lineId: 20000, quantity: 1, restock: true, source: 'trendyol'));
        $this->deliverRefund($connection, $this->refund(304, orderId: 900, lineId: 9000, quantity: 1, restock: true, placedAt: now()->subDays(30)->toIso8601String()));
        $this->processAll($tenant);

        $this->assertSame(10, $this->onHand($tenant, $warehouse, $variant));
        $this->assertSame(0, $this->asSystem(fn (): int => DB::table('order_refunds')->count()));
        // "Sipariş gelsin" diye ertelenmedi: ikisi de işlendi
        $this->assertSame(['processed'], $this->asSystem(fn (): array => InboxMessage::query()->distinct()->pluck('status')->all()));
    }

    #[Test]
    public function a_cancelled_order_puts_the_stock_back_and_a_later_update_does_not_cancel_again(): void
    {
        [$tenant, $connection, $variant, $warehouse] = $this->shop(stock: 10);

        $this->deliver($connection, 'orders/create', $this->order(1050, $variant->sku, 4));
        $this->processAll($tenant);
        $this->assertSame(6, $this->onHand($tenant, $warehouse, $variant));

        $cancelled = $this->order(1050, $variant->sku, 4, status: 'cancelled');
        $this->deliver($connection, 'orders/cancelled', $cancelled);
        $this->deliver($connection, 'orders/updated', $cancelled);
        $this->processAll($tenant);

        $this->assertSame(10, $this->onHand($tenant, $warehouse, $variant));
    }

    #[Test]
    public function a_missed_webhook_is_recovered_by_reconciliation_and_a_late_webhook_does_not_double_deduct(): void
    {
        [$tenant, $connection, $variant, $warehouse] = $this->shop(stock: 10);

        $queries = [];
        Http::fake(function (Request $request) use ($variant, &$queries) {
            $queries[] = (string) ($request['variables']['query'] ?? '');

            return Http::response(['data' => ['orders' => [
                'edges' => [
                    ['node' => $this->graphqlOrder(5001, $variant->sku, 2)],
                    ['node' => $this->graphqlOrder(5002, $variant->sku, 5, source: 'hepsiburada')],
                ],
                'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'c1'],
            ]]]);
        });

        $this->artisan('reconcile:orders')->assertSuccessful();
        $this->processAll($tenant);

        $this->assertSame(['5001'], $this->asTenant($tenant, fn (): array => Order::query()->pluck('external_id')->map('strval')->all()));
        $this->assertSame(8, $this->onHand($tenant, $warehouse, $variant));
        $this->assertStringStartsWith('updated_at_min:', $queries[0]);

        // Webhook sonradan gelir: sipariş zaten var, stok ikinci kez düşmez.
        $this->deliver($connection, 'orders/create', $this->order(5001, $variant->sku, 2));
        $this->processAll($tenant);

        $this->assertSame(1, $this->asTenant($tenant, fn (): int => Order::query()->count()));
        $this->assertSame(8, $this->onHand($tenant, $warehouse, $variant));
    }

    #[Test]
    public function the_order_state_follows_payment_and_cash_on_delivery_waits_for_shipment(): void
    {
        [, $connection] = $this->shop(stock: 1);
        $adapter = $this->adapter($connection);

        $state = fn (array $order): ?OrderState => $adapter->orderStateFor(
            PeaksiteOrderNormalizer::normalize($this->message('orders/create', ['resource' => $order]))
        );

        $this->assertSame(OrderState::AWAITING_PAYMENT, $state(['legacy_resource_id' => 1, 'financial_status' => 'pending', 'gateway' => 'manual_bank_transfer', 'fulfillment_status' => 'unfulfilled']));
        $this->assertSame(OrderState::AWAITING_SHIPMENT, $state(['legacy_resource_id' => 2, 'financial_status' => 'pending', 'gateway' => 'manual_cod', 'fulfillment_status' => 'unfulfilled']));
        $this->assertSame(OrderState::AWAITING_SHIPMENT, $state(['legacy_resource_id' => 3, 'financial_status' => 'paid', 'fulfillment_status' => 'unfulfilled']));
        $this->assertSame(OrderState::SHIPPED, $state(['legacy_resource_id' => 4, 'financial_status' => 'paid', 'fulfillment_status' => 'fulfilled']));
        // Tam iade siparişi kapatır (stoğa dönmese de "kargolanacak" kalmaz); kısmi iade değiştirmez
        $this->assertSame(OrderState::RETURNED, $state(['legacy_resource_id' => 5, 'financial_status' => 'refunded', 'fulfillment_status' => 'unfulfilled']));
        $this->assertNull($state(['legacy_resource_id' => 6, 'financial_status' => 'partially_refunded', 'fulfillment_status' => 'unfulfilled']));
    }

    #[Test]
    public function the_fulfilled_event_carries_the_latest_active_package(): void
    {
        $event = PeaksiteOrderNormalizer::normalize($this->message('orders/fulfilled', ['resource' => [
            'id' => 'gid://peaksite/Order/77', 'legacy_resource_id' => 77,
            'fulfillments' => [
                ['id' => 10, 'status' => 'fulfilled', 'tracking_company' => 'Yurtiçi', 'tracking_number' => 'YK1', 'shipment_status' => 'in_transit'],
                ['id' => 11, 'status' => 'cancelled', 'tracking_company' => 'Aras', 'tracking_number' => 'AR1'],
            ],
        ]]));

        $this->assertSame('77', $event?->externalOrderId);
        $this->assertSame(['external_id' => '10', 'carrier' => 'Yurtiçi', 'tracking_number' => 'YK1', 'status' => 'in_transit'], $event?->payload['fulfillment']);
    }

    #[Test]
    public function the_signed_topic_wins_and_a_mismatched_topic_header_drops_the_message(): void
    {
        $resource = ['id' => 'gid://peaksite/Order/5', 'legacy_resource_id' => 5, 'source_name' => 'web'];

        // Eski orders/updated gövdesi "cancelled" başlığıyla tekrar gönderilmiş: alınmaz
        $this->assertNull(PeaksiteOrderNormalizer::normalize($this->message('orders/cancelled', ['topic' => 'orders/updated', 'resource' => $resource])));
        // Başlık gövdeyle aynı: gövdedeki konu geçerli
        $this->assertSame('updated', PeaksiteOrderNormalizer::normalize($this->message('orders/updated', ['topic' => 'orders/updated', 'resource' => $resource]))?->type);
    }

    // ---------------------------------------------------------------- yardımcılar

    /** @return array<string, mixed> Peaksite `WebhookPayloads::order` biçimi */
    private function order(int $id, string $sku, int $quantity, string $source = 'web', string $status = 'pending'): array
    {
        return [
            'id' => $id,
            'order_number' => $id,
            'created_at' => now()->subMinutes(10)->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
            'customer_id' => 9,
            'status' => $status,
            'financial_status' => 'paid',
            'fulfillment_status' => 'unfulfilled',
            'gateway' => 'iyzico',
            'source_name' => $source,
            'currency' => 'TRY',
            'subtotal_price' => '200.00',
            'total_shipping' => '0.00',
            'total_tax' => '33.33',
            'total_price' => '200.00',
            'line_items' => [[
                'id' => $id * 10, 'product_id' => 5, 'variant_id' => 50, 'title' => 'Seramik Kupa', 'variant_title' => 'Beyaz',
                'sku' => $sku, 'quantity' => $quantity, 'price' => '100.00', 'total_price' => number_format(100 * $quantity, 2, '.', ''),
            ]],
            'fulfillments' => [],
        ];
    }

    /** @return array<string, mixed> GraphQL `Order` düğümü */
    private function graphqlOrder(int $id, string $sku, int $quantity, string $source = 'web'): array
    {
        return [
            'id' => 'gid://peaksite/Order/'.$id, 'name' => '#'.$id, 'status' => 'paid', 'financialStatus' => 'paid',
            'fulfillmentStatus' => 'unfulfilled', 'currencyCode' => 'TRY', 'sourceName' => $source, 'paymentGateway' => 'iyzico',
            'subtotalPrice' => ['amount' => '100.00'], 'totalShipping' => ['amount' => '0.00'], 'totalTax' => ['amount' => '0.00'], 'totalPrice' => ['amount' => '100.00'],
            'cancelledAt' => null, 'createdAt' => now()->subMinutes(20)->toIso8601String(), 'updatedAt' => now()->subMinutes(5)->toIso8601String(),
            'lineItems' => [[
                'id' => 'gid://peaksite/LineItem/'.$id.'1', 'title' => 'Ürün', 'variantTitle' => null, 'sku' => $sku, 'quantity' => $quantity,
                'price' => ['amount' => '50.00'], 'totalPrice' => ['amount' => '100.00'], 'variantId' => 'gid://peaksite/ProductVariant/44',
            ]],
            'fulfillments' => [],
        ];
    }

    /** @param  array<string, mixed>  $order */
    private function deliver(ChannelConnection $connection, string $topic, array $order): TestResponse
    {
        $raw = (string) json_encode([
            'event_id' => 'evt-'.uniqid(),
            'topic' => $topic,
            'shop_domain' => self::SHOP,
            'api_version' => '2027-01',
            'resource' => ['id' => 'gid://peaksite/Order/'.$order['id'], 'legacy_resource_id' => $order['id']] + array_diff_key($order, ['id' => true]),
        ]);

        return $this->call('POST', '/webhooks/'.$connection->id, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PEAKSITE_TOPIC' => $topic,
            'HTTP_X_PEAKSITE_EVENT_ID' => 'evt-'.uniqid(),
            'HTTP_X_PEAKSITE_SHOP_DOMAIN' => self::SHOP,
            'HTTP_X_PEAKSITE_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $raw, self::SECRET, true)),
        ], content: $raw);
    }

    /** @return array<string, mixed> Peaksite `WebhookPayloads::refund` biçimi (resource) */
    private function refund(int $id, int $orderId, int $lineId, int $quantity, bool $restock, string $source = 'web', ?string $placedAt = null): array
    {
        return [
            'id' => 'gid://peaksite/Refund/'.$id,
            'legacy_resource_id' => $id,
            'order_id' => $orderId,
            'order_source_name' => $source,
            'order_created_at' => $placedAt ?? now()->subMinutes(10)->toIso8601String(),
            'amount' => '229.90',
            'shipping_amount' => '29.90',
            'note' => 'Beden uymadı',
            'created_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
            'line_items' => [['order_item_id' => $lineId, 'quantity' => $quantity, 'subtotal' => '200.00', 'restock' => $restock]],
        ];
    }

    /** @param  array<string, mixed>  $refund */
    private function deliverRefund(ChannelConnection $connection, array $refund): TestResponse
    {
        $raw = (string) json_encode([
            'event_id' => 'evt-refund-'.$refund['legacy_resource_id'],
            'topic' => 'refunds/create',
            'shop_domain' => self::SHOP,
            'api_version' => '2027-01',
            'resource' => $refund,
        ]);

        return $this->call('POST', '/webhooks/'.$connection->id, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PEAKSITE_TOPIC' => 'refunds/create',
            'HTTP_X_PEAKSITE_EVENT_ID' => 'evt-refund-'.$refund['legacy_resource_id'],
            'HTTP_X_PEAKSITE_SHOP_DOMAIN' => self::SHOP,
            'HTTP_X_PEAKSITE_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $raw, self::SECRET, true)),
        ], content: $raw);
    }

    private function processAll(Tenant $tenant): void
    {
        // `received_at` saniyelik: aynı turda gelen sipariş ile iadesinin sırası
        // belirsizdir. İade önce işlenirse ertelenir ve sipariş gelince uyandırılır
        // (WakeDeferredOrderEvents); üretimde kuyruğun yaptığı ikinci tur burada döngüdür.
        for ($round = 0; $round < 3; $round++) {
            $ids = $this->asSystem(fn (): array => InboxMessage::query()->where('status', 'pending')->orderBy('received_at')->pluck('id')->all());

            foreach ($ids as $id) {
                (new ProcessInboxMessage($tenant->id, $id))->handle();
            }
        }
    }

    /** @param  array<string, mixed>  $payload */
    private function message(string $topic, array $payload): InboxMessage
    {
        $message = new InboxMessage;
        $message->event_type = $topic;
        $message->external_event_id = 'evt-1';
        $message->payload = $payload;

        return $message;
    }

    private function adapter(ChannelConnection $connection): PeaksiteAdapter
    {
        return new PeaksiteAdapter($connection, new ChannelHttpClient($connection, app(CredentialVault::class), app(PayloadRedactor::class)));
    }

    /** @return array{0: Tenant, 1: ChannelConnection, 2: Variant, 3: string} */
    private function shop(int $stock): array
    {
        $this->asSystem(fn () => ChannelType::query()->updateOrCreate(['code' => 'peaksite'], [
            'name' => 'Peaksite', 'kind' => 'storefront', 'adapter_class' => PeaksiteAdapter::class,
            'supports_webhooks' => true, 'is_active' => true,
        ]));

        $this->owner = User::factory()->create();
        $tenant = (new CreateTenant)->run(name: 'Peaksite '.uniqid(), owner: $this->owner);

        $connection = $this->asTenant($tenant, function (): ChannelConnection {
            $connection = ChannelConnection::factory()->create([
                'channel_type_code' => 'peaksite',
                'external_account_id' => self::SHOP,
                'status' => 'active',
                'connected_at' => now()->subDays(2),
                'settings' => [PeaksiteAdapter::LOCATION_KEY => 'gid://peaksite/Location/1'],
            ]);

            app(CredentialVault::class)->store($connection, ['access_token' => 'pk-erisim']);

            return $connection;
        });

        $warehouse = $this->asTenant($tenant, fn () => $tenant->defaultWarehouse()->id);
        $variant = $this->asTenant($tenant, fn () => Variant::factory()->create());

        $this->asTenant($tenant, fn () => DB::transaction(function () use ($warehouse, $variant, $stock): void {
            (new LockInventoryRows)->run($warehouse, [$variant->id]);
            (new ApplyMovement)->run(
                warehouseId: $warehouse,
                variantId: $variant->id,
                type: MovementType::IMPORT,
                quantity: $stock,
                idempotencyKey: MovementKey::import((string) new UuidV7),
                sourceType: 'import_row',
            );
        }));

        return [$tenant, $connection, $variant, $warehouse];
    }

    private function onHand(Tenant $tenant, string $warehouse, Variant $variant): int
    {
        return (int) $this->asSystem(fn () => DB::table('inventory_levels')
            ->where('tenant_id', $tenant->id)
            ->where('warehouse_id', $warehouse)
            ->where('variant_id', $variant->id)
            ->value('on_hand'));
    }
}
