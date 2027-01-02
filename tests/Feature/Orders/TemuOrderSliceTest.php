<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Contracts\AdapterResult;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Actions\ApplyMovement;
use App\Domain\Inventory\Enums\MovementType;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Messaging\Jobs\ProcessInboxMessage;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Routing\OrderEventRouter;
use App\Domain\Orders\Support\PollChannelOrders;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Models\Listing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsLedgerIntegrity;
use Tests\Concerns\FakesTemu;
use Tests\TestCase;

/**
 * Temu siparişi stoğu düşürür; iptal ve satıcıya ulaşan iade geri ekler.
 * Zincir gerçek sınıflarla yürür, yalnız HTTP sahtedir.
 */
final class TemuOrderSliceTest extends TestCase
{
    use AssertsLedgerIntegrity;
    use FakesTemu;
    use RefreshDatabase;

    private const PO = 'PO-211-21905452099192792';

    private const LINE = '211-21905473070712792';

    private const LINE_2 = '211-21905473070712793';

    private Tenant $tenant;

    private ChannelConnection $connection;

    private Variant $shirt;

    private Variant $mug;

    /** @var list<array<string, mixed>> */
    private array $orders = [];

    /** @var list<array<string, mixed>> */
    private array $returns = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeTemu();
        $this->tenant = (new CreateTenant)->run(name: 'Temu sipariş '.uniqid(), owner: User::factory()->create());
        $this->connection = $this->temuConnection($this->tenant);
        $this->shirt = $this->variant('TS-1');
        $this->mug = $this->variant('KUPA-1');

        $this->temu['bg.order.list.v2.get'] = function (array $b): array {
            $rows = array_values(array_filter($this->orders, static fn (array $o): bool => $o['parentOrderMap']['updateTime'] >= $b['updateAtStart'] && $o['parentOrderMap']['updateTime'] <= $b['updateAtEnd']));

            return ['totalItemNum' => count($rows), 'pageItems' => array_slice($rows, ($b['pageNumber'] - 1) * $b['pageSize'], $b['pageSize'])];
        };
        $this->temu['bg.order.amount.query'] = $this->amounts();
        $this->temu['bg.aftersales.parentaftersales.list.get'] = fn (): array => ['total' => count($this->returns), 'data' => $this->returns];
    }

    #[Test]
    public function an_order_reduces_stock_once_and_keeps_its_amounts(): void
    {
        $this->orders = [$this->order([$this->line(self::LINE, 'TS-1', 2), $this->line(self::LINE_2, 'KUPA-1', 1)])];

        $this->poll();
        $this->poll();

        $this->assertSame([8, 9], [$this->available($this->shirt), $this->available($this->mug)]);
        $order = $this->orderRow();
        $this->assertSame('TRY', $order->currency);
        $this->assertSame(['449.70', '29.90', '459.60'], [(string) $order->subtotal, (string) $order->shipping_total, (string) $order->grand_total]);
        $line = $order->lines->firstWhere('external_line_id', self::LINE);
        $this->assertSame(['149.90', '299.80'], [(string) $line->unit_price, (string) $line->line_total]);
        $this->assertSame('Unshipped', $order->status);
        $this->assertCount(1, $this->temuCalls('bg.order.amount.query'), 'Bilinen sipariş için tutar yeniden sorulmaz.');
        $this->assertLedger();
    }

    /** Ürün kodu boş olsa da satır skuId ile listing'e bağlanır. */
    #[Test]
    public function a_line_without_a_code_is_matched_by_sku_id(): void
    {
        $this->asTenant($this->tenant, fn () => Listing::factory()->create([
            'channel_connection_id' => $this->connection->id, 'variant_id' => $this->mug->id,
            'external_id' => '17592352673534', 'external_parent_id' => '601099548666279', 'lifecycle_status' => 'live',
        ]));
        $line = $this->line(self::LINE, '', 3);
        $this->orders = [$this->order([[...$line, 'skuId' => 17592352673534]])];

        $this->poll();

        $this->assertSame(7, $this->available($this->mug));
    }

    /** Kesinleşmemiş sipariş ve Temu deposundan çıkan satır stoğa dokunmaz. */
    #[Test]
    public function pending_orders_and_cooperative_warehouse_lines_are_not_taken(): void
    {
        $this->orders = [$this->order([$this->line(self::LINE, 'TS-1', 2)], status: 1)];
        $this->poll();
        $this->assertSame(10, $this->available($this->shirt));

        $this->orders = [$this->order([
            $this->line(self::LINE, 'TS-1', 2),
            [...$this->line(self::LINE_2, 'KUPA-1', 4), 'fulfillmentType' => 'fulfillByCooperativeWarehouse'],
        ])];
        $this->poll();

        $this->assertSame([8, 10], [$this->available($this->shirt), $this->available($this->mug)]);
        $this->assertCount(1, $this->orderRow()->lines);
    }

    /** Kısmi iptaller kümülatif gelir; her turda yalnız ARTIŞ eklenir. */
    #[Test]
    public function partial_cancellations_add_only_the_difference(): void
    {
        $this->orders = [$this->order([$this->line(self::LINE, 'TS-1', 5)])];
        $this->poll();
        $this->assertSame(5, $this->available($this->shirt));

        $this->orders = [$this->order([$this->line(self::LINE, 'TS-1', 5, cancelled: 1)])];
        $this->poll();
        $this->assertSame(6, $this->available($this->shirt));

        $this->orders = [$this->order([$this->line(self::LINE, 'TS-1', 5, cancelled: 3)])];
        $this->poll();
        $this->poll();
        $this->assertSame(8, $this->available($this->shirt));

        $this->orders = [$this->order([$this->line(self::LINE, 'TS-1', 5, cancelled: 3, status: 3)], status: 3)];
        $this->poll();
        $this->assertSame(10, $this->available($this->shirt));
        $this->assertSame('Canceled', $this->orderRow()->status);
        $this->assertLedger();
    }

    /** İlk görüldüğünde kısmen iptal edilmiş: net adet düşer, sonraki iptal doğru eklenir. */
    #[Test]
    public function an_order_first_seen_partly_cancelled_counts_the_rest(): void
    {
        $this->orders = [$this->order([$this->line(self::LINE, 'TS-1', 5, cancelled: 2)])];
        $this->poll();
        $this->assertSame(7, $this->available($this->shirt));

        $this->orders = [$this->order([$this->line(self::LINE, 'TS-1', 5, cancelled: 3)])];
        $this->poll();
        $this->assertSame(8, $this->available($this->shirt));
        $this->assertLedger();
    }

    #[Test]
    public function an_order_first_seen_cancelled_changes_nothing(): void
    {
        $this->orders = [$this->order([$this->line(self::LINE, 'TS-1', 5)], status: 3)];
        $this->poll();

        $this->assertSame(10, $this->available($this->shirt));
        $this->assertSame(0, $this->asTenant($this->tenant, fn (): int => InboxMessage::query()->count()));
    }

    /** @return iterable<string, array{0: int, 1: int, 2: int}> */
    public static function returnCases(): iterable
    {
        yield 'paket satıcıya ulaştı' => [2, 3, 9];
        yield 'yalnız para iadesi' => [1, 3, 8];
        yield 'paket yolda' => [2, 2, 8];
        yield 'para iadesi tamamlandı, paket kanıtı yok' => [2, 5, 8];
    }

    #[Test]
    #[DataProvider('returnCases')]
    public function only_a_return_that_arrived_goes_back_to_stock(int $type, int $status, int $expected): void
    {
        $this->orders = [$this->order([$this->line(self::LINE, 'TS-1', 2)])];
        $this->poll();

        $this->returns = [['parentAfterSalesSn' => 'PO-211-AS-1', 'parentOrderSn' => self::PO, 'afterSalesType' => $type, 'parentAfterSalesStatus' => $status, 'updateAt' => now()->getTimestamp()]];
        $this->temu['temu.aftersales.parentaftersales.detail.get'] = ['afterSalesList' => [['afterSalesSn' => 'AS-1', 'orderSn' => self::LINE, 'applyAfterSalesGoodsNumber' => 1]]];
        $this->poll();
        $this->poll();

        $this->assertSame($expected, $this->available($this->shirt));
        $this->assertLessThanOrEqual(1, count($this->temuCalls('temu.aftersales.parentaftersales.detail.get')));
        $this->assertLedger();
    }

    /** Hiç alınmamış siparişin iadesi yok sayılır. */
    #[Test]
    public function a_return_of_an_unknown_order_is_ignored(): void
    {
        $this->returns = [['parentAfterSalesSn' => 'AS-1', 'parentOrderSn' => 'PO-BASKA', 'afterSalesType' => 2, 'parentAfterSalesStatus' => 3, 'updateAt' => now()->getTimestamp()]];
        $this->poll();

        $this->assertSame([], $this->temuCalls('temu.aftersales.parentaftersales.detail.get'));
        $this->assertSame(0, $this->asTenant($this->tenant, fn (): int => InboxMessage::query()->count()));
    }

    /**
     * Tutar hazır değilken öteki siparişler alınır; bekleyen sipariş imleç
     * ilerlemiş olsa da yeniden görülür ve en geç yarım saat sonra alınır.
     */
    #[Test]
    public function an_order_without_amounts_waits_but_is_never_lost(): void
    {
        $late = self::PO;
        $this->temu['bg.order.amount.query'] = fn (array $b): array => $b['parentOrderSn'] === $late ? $this->temuError(140020008, 'calculating') : $this->amounts();
        $this->orders = [
            $this->order([$this->line(self::LINE, 'TS-1', 2)]),
            $this->order([$this->line('L-9', 'KUPA-1', 1)], po: 'PO-2'),
        ];

        $this->poll();
        $this->assertSame([10, 9], [$this->available($this->shirt), $this->available($this->mug)]);

        $this->travel(20)->minutes();
        $this->poll();
        $this->assertSame(10, $this->available($this->shirt));

        $this->travel(15)->minutes();
        $this->poll();
        $this->assertSame(8, $this->available($this->shirt));
        $order = $this->orderRow();
        $this->assertSame(['0.00', 'TRY'], [(string) $order->grand_total, $order->currency]);
    }

    /**
     * Tur sürerken güncellenen sipariş pencereden çıkar, arkasındakiler öne
     * kayar: baştan sona okunsaydı sayfa sınırındaki sipariş kaybolurdu.
     */
    #[Test]
    public function an_order_shifting_between_pages_is_not_lost(): void
    {
        foreach (range(1, 250) as $i) {
            $this->orders[] = $this->order([$this->line("L-{$i}", 'YOK-'.$i, 1)], po: "PO-{$i}");
        }

        $list = $this->temu['bg.order.list.v2.get'];
        $this->temu['bg.order.list.v2.get'] = function (array $b) use ($list): array {
            $answer = $list($b);

            // İlk sayfa okunduktan sonra baştaki sipariş pencereden çıkar.
            if (count($this->temuCalls('bg.order.list.v2.get')) === 1) {
                array_shift($this->orders);
            }

            return $answer;
        };

        app(PollChannelOrders::class)->run();

        $created = $this->asTenant($this->tenant, fn (): int => InboxMessage::query()->where('external_event_id', 'like', '%:created')->count());
        $this->assertSame(250, $created);
        $ends = array_unique(array_column($this->temuCalls('bg.order.list.v2.get'), 'updateAtEnd'));
        $this->assertCount(1, $ends, 'Pencerenin bitişi tur boyunca sabit kalır.');
    }

    // ─── kargo ──────────────────────────────────────────────────────────

    #[Test]
    public function shipping_reports_open_lines_with_carrier_and_default_warehouse(): void
    {
        $order = $this->takenOrder([$this->line(self::LINE, 'TS-1', 3, cancelled: 1), $this->line(self::LINE_2, 'KUPA-1', 1, status: 3)]);

        $result = $this->ship($order, 'yurtiçi kargo', '270324232756');

        $this->assertTrue($result->successful, (string) $result->errorMessage);
        $this->assertSame('270324232756', $result->data['external_id']);
        $call = $this->temuCalls('bg.logistics.shipment.v2.confirm')[0];
        $this->assertSame(0, $call['sendType']);
        $this->assertSame([[
            'carrierId' => 699272611,
            'trackingNumber' => '270324232756',
            'selfShippingWarehouseId' => 'WH-2',
            'orderSendInfoList' => [[
                'parentOrderSn' => self::PO, 'orderSn' => self::LINE, 'goodsId' => 601099548666279, 'skuId' => 999, 'quantity' => 2,
            ]],
        ]], $call['sendRequestList']);
        $this->assertSame(203, $this->temuCalls('bg.logistics.companies.get')[0]['regionId']);
    }

    /** Benzer firma adı ya da belirsiz depo TAHMİN edilmez. */
    #[Test]
    public function an_unknown_carrier_or_warehouse_sends_nothing(): void
    {
        $order = $this->takenOrder([$this->line(self::LINE, 'TS-1', 1)]);

        $carrier = $this->ship($order, 'Yurtiçi', '1');
        $this->assertSame(ErrorClass::VALIDATION, $carrier->errorClass);

        $this->temu['bg.logistics.warehouse.list.get'] = ['warehouseList' => [
            ['warehouseId' => 'WH-0', 'defaultWarehouse' => true, 'warehouseManagementType' => 0],
            ['warehouseId' => 'WH-1', 'defaultWarehouse' => false, 'warehouseManagementType' => 1],
            ['warehouseId' => 'WH-2', 'defaultWarehouse' => false, 'warehouseManagementType' => 2],
        ]];
        $this->assertSame(ErrorClass::VALIDATION, $this->ship($order, 'Yurtiçi Kargo', '1')->errorClass);
        $this->assertSame([], $this->temuCalls('bg.logistics.shipment.v2.confirm'));
    }

    #[Test]
    public function an_order_already_shipped_on_temu_is_not_reported_again(): void
    {
        $order = $this->takenOrder([$this->line(self::LINE, 'TS-1', 1)]);

        $this->temu['bg.logistics.shipment.v2.confirm'] = $this->temuError(120012004, 'already shipped');
        $this->assertTrue($this->ship($order, 'Yurtiçi Kargo', '1')->data['already_fulfilled']);

        $this->temu['bg.order.detail.v2.get'] = $this->order([$this->line(self::LINE, 'TS-1', 1)], status: 4);
        $this->assertTrue($this->ship($order, 'Yurtiçi Kargo', '1')->data['already_fulfilled']);

        // Kısmen kargolanmış sipariş tek paket gibi bildirilmez.
        $this->temu['bg.order.detail.v2.get'] = $this->order([$this->line(self::LINE, 'TS-1', 1)], status: 41);
        $this->assertSame(ErrorClass::VALIDATION, $this->ship($order, 'Yurtiçi Kargo', '1')->errorClass);
        $this->assertCount(1, $this->temuCalls('bg.logistics.shipment.v2.confirm'));
    }

    // ─── yardımcılar ────────────────────────────────────────────────────

    /** @param list<array<string, mixed>> $lines */
    private function takenOrder(array $lines): Order
    {
        $this->orders = [$this->order($lines)];
        $this->poll();
        $this->temu['bg.order.detail.v2.get'] = $this->orders[0];
        $this->temu['bg.logistics.companies.get'] = [
            ['logisticsServiceProviderId' => 1, 'logisticsServiceProviderName' => 'Yurtiçi Kargo Express', 'logisticsBrandName' => 'X'],
            ['logisticsServiceProviderId' => 699272611, 'logisticsServiceProviderName' => 'Yurtiçi Kargo', 'logisticsBrandName' => 'YK'],
        ];
        $this->temu['bg.logistics.warehouse.list.get'] = ['warehouseList' => [
            ['warehouseId' => 'WH-1', 'defaultWarehouse' => false, 'warehouseManagementType' => 1],
            ['warehouseId' => 'WH-2', 'defaultWarehouse' => true, 'warehouseManagementType' => 1],
        ]];
        $this->temu['bg.logistics.shipment.v2.confirm'] = ['warningMessage' => []];

        return $this->orderRow();
    }

    private function ship(Order $order, string $carrier, string $tracking): AdapterResult
    {
        $fulfillment = new Fulfillment(['carrier' => $carrier, 'tracking_number' => $tracking]);
        $fulfillment->setRelation('order', $order);

        return $this->temuAdapter($this->connection)->pushFulfillment($fulfillment);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function order(array $lines, int $status = 2, string $po = self::PO): array
    {
        return [
            'parentOrderMap' => [
                'parentOrderSn' => $po, 'parentOrderStatus' => $status, 'regionId' => 203, 'siteId' => 174,
                'parentOrderTime' => now()->subHour()->getTimestamp(), 'updateTime' => now()->getTimestamp(),
            ],
            'orderList' => $lines,
        ];
    }

    /** @return array<string, mixed> */
    private function line(string $orderSn, string $code, int $quantity, int $cancelled = 0, int $status = 2): array
    {
        return [
            'orderSn' => $orderSn, 'skuId' => 999, 'goodsId' => 601099548666279, 'orderStatus' => $status,
            'originalOrderQuantity' => $quantity, 'canceledQuantityBeforeShipment' => $cancelled, 'quantity' => $quantity - $cancelled,
            'goodsName' => 'Ürün', 'spec' => 'Kırmızı', 'fulfillmentType' => 'fulfillBySeller',
            'productList' => [['productSkuId' => 1, 'extCode' => $code, 'soldFactor' => 1]],
        ];
    }

    /** @return array<string, mixed> */
    private function amounts(): array
    {
        $m = static fn (int $v): array => ['currency' => 'TRY', 'amount' => $v];

        return [
            'parentOrderMap' => ['retailPriceTotalTaxIncl' => $m(44970), 'shipAmountTotalTaxIncl' => $m(2990), 'customerPaid' => $m(45960)],
            'orderList' => [
                ['orderSn' => self::LINE, 'unitRetailPriceVatIncl' => $m(14990), 'retailPriceTotalTaxIncl' => $m(29980)],
                ['orderSn' => self::LINE_2, 'unitRetailPriceVatIncl' => $m(14990), 'retailPriceTotalTaxIncl' => $m(14990)],
            ],
        ];
    }

    private function poll(): void
    {
        app(PollChannelOrders::class)->run();

        $ids = $this->asTenant($this->tenant, fn (): array => InboxMessage::query()->where('status', 'pending')->orderBy('received_at')->orderBy('id')->pluck('id')->all());

        foreach ($ids as $id) {
            (new ProcessInboxMessage($this->tenant->id, $id))->handle(app(OrderEventRouter::class));
        }
    }

    private function orderRow(): Order
    {
        return $this->asTenant($this->tenant, fn () => Order::query()->with('lines')->where('external_id', self::PO)->firstOrFail());
    }

    private function available(Variant $variant): int
    {
        return (int) $this->asTenant($this->tenant, fn () => DB::table('inventory_levels')->where('tenant_id', $this->tenant->id)->where('variant_id', $variant->id)->value('available'));
    }

    private function warehouse(): Warehouse
    {
        return $this->asTenant($this->tenant, fn () => Warehouse::query()->where('is_default', true)->firstOrFail());
    }

    private function assertLedger(): void
    {
        foreach ([$this->shirt, $this->mug] as $variant) {
            $this->assertLedgerMatchesProjection($this->tenant->id, $this->warehouse()->id, $variant->id);
        }
    }

    /** 10 adet açılış stoğuyla. */
    private function variant(string $sku): Variant
    {
        return $this->asTenant($this->tenant, function () use ($sku): Variant {
            $variant = Variant::factory()->create(['product_id' => Product::factory()->create()->id, 'sku' => $sku]);

            app(ApplyMovement::class)->run(
                warehouseId: Warehouse::query()->where('is_default', true)->firstOrFail()->id,
                variantId: $variant->id,
                type: MovementType::IMPORT,
                quantity: 10,
                idempotencyKey: 'import:'.$variant->id,
                sourceType: 'test',
            );

            return $variant;
        });
    }
}
