<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Domain\Catalog\Actions\ImportProductsFromChannel;
use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Actions\ConnectChannel;
use App\Domain\Channels\Adapters\Shopier\ShopierAdapter;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Registry\AdapterRegistry;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Messaging\Jobs\ProcessInboxMessage;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Routing\OrderEventRouter;
use App\Domain\Orders\Support\PollChannelOrders;
use App\Domain\Sync\Actions\OpenSyncOperation;
use App\Domain\Sync\Enums\SyncDomain;
use App\Domain\Sync\Jobs\PushInventory;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Models\SyncOperation;
use Database\Seeders\ChannelTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsLedgerIntegrity;
use Tests\TestCase;

/**
 * Shopier uçtan uca: bağlama → içe aktarma → stok → sipariş → iptal/iade.
 *
 * Sahte Shopier belgedeki süzgeçleri uygular: sipariş `dateStart`'ı VERİLME
 * tarihine bakar, `fulfillmentStatus` ve iade tarihi ayrı süzülür.
 */
final class ShopierOrderSliceTest extends TestCase
{
    use AssertsLedgerIntegrity;
    use RefreshDatabase;

    /** @var array<string, array<string, mixed>> */
    private array $products = [];

    /** @var array<string, array<string, mixed>> */
    private array $orders = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-01 09:00:00');
        $variants = static fn (int $red, int $blue): array => [
            ['variationId' => ['7'], 'variationTitle' => ['Renk'], 'selectionId' => ['31'], 'selectionTitle' => ['Kırmızı'], 'stockQuantity' => $red],
            ['variationId' => ['7'], 'variationTitle' => ['Renk'], 'selectionId' => ['32'], 'selectionTitle' => ['Mavi'], 'stockQuantity' => $blue],
        ];
        // Aynı seçim kimlikleri iki üründe: mağaza geneli.
        $this->products = [
            '101' => $this->product('101', 'Tişört', $variants(10, 5)),
            '202' => $this->product('202', 'Gömlek', $variants(20, 8)),
            '303' => $this->product('303', 'Kupa', [], 30),
        ];

        Http::fake(fn (Request $r) => $this->shopier($r));
    }

    #[Test]
    public function the_whole_chain_runs_from_connecting_to_cancelling(): void
    {
        [$tenant, $connection] = $this->connectAndImport();

        // Aynı seçimi paylaşan iki ürün birleşmedi; stoklar ayrı açıldı.
        $this->assertSame(5, $this->asTenant($tenant, fn (): int => Variant::query()->count()));
        $this->assertSame(10, $this->available($tenant, 'SHOPIER-101-31'));
        $this->assertSame(20, $this->available($tenant, 'SHOPIER-202-31'));

        // SKU'suz satır ürün + seçim kimliğiyle DOĞRU varyantı düşürür.
        $this->order('501', [$this->line('202', '31', 3), $this->line('303', null, 1)]);
        $this->poll($tenant);
        $this->poll($tenant);

        $this->assertSame(17, $this->available($tenant, 'SHOPIER-202-31'));
        $this->assertSame(10, $this->available($tenant, 'SHOPIER-101-31'));
        $this->assertSame(29, $this->available($tenant, 'SHOPIER-303'));

        $order = $this->ourOrder($tenant, '501');
        $this->assertSame('2026-12-01T09:00:00+00:00', $order->placed_at->toIso8601String());
        $this->assertSame('400.00', (string) $order->grand_total);
        $this->assertSame('awaiting_shipment', $order->state);

        // Yeni stok Shopier'e gerçek işle gider; öbür varyant yerinde kalır.
        $this->push($tenant, $connection, '202-31');
        $this->assertSame([17, 8], array_column($this->products['202']['variants'], 'stockQuantity'));

        // Kargolanmadan tamamı iade = iptal: stok bir kez geri gelir.
        $this->refund('501', 'full', '400.00');
        $this->poll($tenant);
        $this->poll($tenant);

        $this->assertSame(20, $this->available($tenant, 'SHOPIER-202-31'));
        $this->assertSame(30, $this->available($tenant, 'SHOPIER-303'));
        $this->assertSame('cancelled', $this->ourOrder($tenant, '501')->state);
        $this->assertSame(['400.00'], $this->refundAmounts($tenant));
        $this->assertLedger($tenant);
    }

    /** İade günler sonra gelir; siparişin verilme tarihi penceresinden çıkmıştır. */
    #[Test]
    public function a_late_refund_of_an_old_order_is_found(): void
    {
        [$tenant] = $this->connectAndImport();
        $this->order('501', [$this->line('303', null, 2)]);
        $this->poll($tenant);

        $this->travel(6)->days();
        $this->poll($tenant);
        $this->refund('501', 'full', '200.00');
        $this->poll($tenant);

        $this->assertSame(30, $this->available($tenant, 'SHOPIER-303'));
    }

    /** Sipariş listeye verildikten saatler sonra düşerse (geç onaylanan ödeme) kaçmaz. */
    #[Test]
    public function an_order_that_appears_hours_later_is_ingested(): void
    {
        [$tenant] = $this->connectAndImport();
        $this->travel(5)->minutes();
        $placedAt = now()->setTimezone('Europe/Istanbul')->format('Y-m-d\TH:i:sO');

        $this->travel(6)->hours();
        $this->poll($tenant);
        $this->order('501', [$this->line('303', null, 2)], ['dateCreated' => $placedAt]);
        $this->poll($tenant);

        $this->assertSame(28, $this->available($tenant, 'SHOPIER-303'));
    }

    /** Kargo Shopier'den girilirse de (tarih süzgeci bunu göstermez) öğrenilir. */
    #[Test]
    public function a_shipment_entered_on_shopier_reaches_the_order_days_later(): void
    {
        [$tenant] = $this->connectAndImport();
        $this->order('501', [$this->line('303', null, 2)]);
        $this->order('502', [$this->line('303', null, 1)]);
        $this->poll($tenant);

        // Ara tur imleci ilerletir: sipariş artık verilme tarihi penceresinde değil.
        $this->travel(4)->days();
        $this->poll($tenant);
        $this->shipOnShopier('501');
        $this->poll($tenant);
        $this->poll($tenant);

        $this->assertSame('shipped', $this->ourOrder($tenant, '501')->state);
        $this->assertSame('fulfilled', $this->ourOrder($tenant, '501')->status);
        $this->assertSame('awaiting_shipment', $this->ourOrder($tenant, '502')->state);
        $this->assertSame([['YK1', 'Yurtiçi Kargo']], $this->asTenant($tenant, fn (): array => Fulfillment::query()->get()
            ->map(static fn (Fulfillment $f): array => [$f->tracking_number, $f->carrier])->all()));
        $this->assertSame(27, $this->available($tenant, 'SHOPIER-303'));

        // Kargolanmış siparişin iadesi malın döndüğünü söylemez.
        $this->refund('501', 'full', '200.00');
        $this->poll($tenant);

        $this->assertSame(27, $this->available($tenant, 'SHOPIER-303'));
        $this->assertSame(['200.00'], $this->refundAmounts($tenant));
        $this->assertSame('refunded', $this->ourOrder($tenant, '501')->financial_status);
        $this->assertSame('shipped', $this->ourOrder($tenant, '501')->state);
    }

    /** Kısmi iadede ürün satırı yok: para yazılır, stok değişmez. */
    #[Test]
    public function partial_refunds_record_money_until_they_cover_the_order(): void
    {
        [$tenant] = $this->connectAndImport();
        $this->order('501', [$this->line('303', null, 2)]);
        $this->poll($tenant);

        $this->refund('501', 'partial', '50.00');
        $this->poll($tenant);
        $this->assertSame(28, $this->available($tenant, 'SHOPIER-303'));
        $this->assertSame('partially_refunded', $this->ourOrder($tenant, '501')->financial_status);

        // Bekleyen iade sayılmaz; tamamlanınca toplam siparişi karşılar.
        $this->refund('501', 'partial', '150.00', 'pending');
        $this->poll($tenant);
        $this->assertSame(28, $this->available($tenant, 'SHOPIER-303'));

        $this->orders['501']['refunds'][1]['status'] = 'succeeded';
        $this->poll($tenant);
        $this->assertSame(30, $this->available($tenant, 'SHOPIER-303'));
        $this->assertSame(['50.00', '150.00'], $this->refundAmounts($tenant));
    }

    /** 34Pazar'da kargolanmış görünen sipariş, tam iadede stoğa dönmez. */
    #[Test]
    public function a_refund_does_not_restock_goods_we_already_shipped(): void
    {
        [$tenant] = $this->connectAndImport();
        $this->order('501', [$this->line('303', null, 2)]);
        $this->poll($tenant);
        $this->asTenant($tenant, fn () => Order::query()->update(['state' => 'shipped']));

        $this->refund('501', 'full', '200.00');
        $this->poll($tenant);

        $this->assertSame(28, $this->available($tenant, 'SHOPIER-303'));
    }

    /** Kargo ve tam iade aynı turda görülürse mal yoldadır; stoğa dönmez. */
    #[Test]
    public function shipped_and_refunded_between_two_polls_does_not_restock(): void
    {
        [$tenant] = $this->connectAndImport();
        $this->order('501', [$this->line('303', null, 2)]);
        $this->poll($tenant);

        $this->shipOnShopier('501');
        $this->refund('501', 'full', '200.00');
        $this->poll($tenant);

        $this->assertSame(28, $this->available($tenant, 'SHOPIER-303'));
        $this->assertSame('shipped', $this->ourOrder($tenant, '501')->state);
    }

    /** Alınmayanlar: bağlantıdan önceki, ödenmemiş ve baştan iade edilmiş sipariş. */
    #[Test]
    public function orders_without_a_net_effect_are_not_ingested(): void
    {
        [$tenant] = $this->connectAndImport();

        $this->order('1', [$this->line('303', null, 1)], ['dateCreated' => '2026-12-01T11:30:00+0300']);
        $this->order('2', [$this->line('303', null, 1)], ['paymentStatus' => 'unpaid']);
        $this->order('3', [$this->line('303', null, 1)]);
        $this->refund('3', 'full', '100.00');
        $this->poll($tenant);

        $this->assertSame(30, $this->available($tenant, 'SHOPIER-303'));
        $this->assertSame(0, $this->asTenant($tenant, fn (): int => Order::query()->count()));
    }

    /** İlk kez kargolanmış hâlde görülen sipariş de stoğu düşürür ve takibini taşır. */
    #[Test]
    public function an_order_first_seen_shipped_is_ingested_once(): void
    {
        [$tenant] = $this->connectAndImport();
        $this->order('501', [$this->line('303', null, 2)]);
        $this->shipOnShopier('501');
        $this->poll($tenant);

        $this->assertSame(28, $this->available($tenant, 'SHOPIER-303'));
        $this->assertSame('shipped', $this->ourOrder($tenant, '501')->state);
        $this->assertSame(1, $this->asTenant($tenant, fn (): int => Fulfillment::query()->count()));
    }

    /** Aynı ürün iki satırda (farklı ek seçenek, sonra birebir aynı): hepsi düşer. */
    #[Test]
    public function repeated_lines_stay_separate(): void
    {
        [$tenant] = $this->connectAndImport();
        $wrapped = ['options' => [['id' => '9', 'title' => 'Hediye paketi']]];
        $this->order('501', [$this->line('303', null, 1), [...$this->line('303', null, 2), ...$wrapped], $this->line('303', null, 4)]);
        $this->poll($tenant);

        $this->assertSame(23, $this->available($tenant, 'SHOPIER-303'));
        $this->assertSame(['303', '303#2', '303+9'], $this->asTenant($tenant, fn (): array => $this->ourOrder($tenant, '501')
            ->lines()->orderBy('external_line_id')->pluck('external_line_id')->sort()->values()->all()));
    }

    /** İptal, iade kaydından ÖNCE gelir: tur yarıda kesilirse stok geri dönüşü kaybolmaz. */
    #[Test]
    public function the_cancellation_is_emitted_before_the_refund_record(): void
    {
        [$tenant, $connection] = $this->connectAndImport();
        $this->order('501', [$this->line('303', null, 1)]);
        $this->poll($tenant);
        $this->refund('501', 'full', '100.00');

        $events = $this->asTenant($tenant, function () use ($connection): array {
            $adapter = app(AdapterRegistry::class)->for($connection);

            return array_map($adapter->pollingEventIdFor(...), $adapter->fetchOrders(now(), 'refunds:1')->orders);
        });

        $this->assertSame(['501:cancelled', '501:refunded:50100'], $events);
    }

    /** Kişisel veri adapter'dan hiç çıkmaz. */
    #[Test]
    public function personal_data_never_leaves_the_adapter(): void
    {
        [$tenant, $connection] = $this->connectAndImport();
        $this->order('501', [$this->line('303', null, 1)]);

        $page = $this->asTenant($tenant, fn () => app(AdapterRegistry::class)->for($connection)->fetchOrders(now()));
        $payload = (string) json_encode($page->orders, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('Kupa', $payload);

        foreach (['Ayşe', 'musteri@ornek.test', '5550000000', 'Gizli Sokak', '11111111111', 'kapıya bırak'] as $personal) {
            $this->assertStringNotContainsString($personal, $payload);
        }
    }

    // ──────────────────────────────────────────────── sahte Shopier

    private function shopier(Request $r): mixed
    {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
        $path = substr((string) parse_url($r->url(), PHP_URL_PATH), 4);
        [$resource, $id] = [...explode('/', $path, 2), null];

        if ($path === 'shop/settings') {
            return Http::response(['name' => 'magazam']);
        }

        if ($resource === 'products' && $id !== null) {
            if ($r->method() === 'PUT') {
                foreach ($r->data()['variants'] ?? [] as $i => $row) {
                    $this->products[$id]['variants'][$i] = [...$this->products[$id]['variants'][$i], ...$row];
                }
            }

            return Http::response($this->products[$id]);
        }

        if ($resource === 'orders' && $id !== null) {
            return Http::response($this->orders[$id]);
        }

        $from = isset($query['dateStart']) ? strtotime($query['dateStart']) : 0;

        return Http::response(match ($resource) {
            'products' => array_values($this->products),
            'orders' => array_values(array_filter($this->orders, static fn (array $o): bool => strtotime($o['dateCreated']) >= $from
                && ($query['fulfillmentStatus'] ?? $o['status']) === $o['status'])),
            'refunds' => array_values(array_filter(
                array_merge(...array_map(static fn (array $o): array => array_map(
                    static fn (array $refund): array => [...$refund, 'orderId' => $o['id']], $o['refunds']), array_values($this->orders))),
                static fn (array $refund): bool => strtotime($refund['dateRefunded']) >= $from && ($query['status'] ?? $refund['status']) === $refund['status'],
            )),
        });
    }

    /**
     * @param  list<array<string, mixed>>  $variants
     * @return array<string, mixed>
     */
    private function product(string $id, string $title, array $variants, int $stock = 0): array
    {
        return [
            'id' => $id, 'title' => $title, 'description' => '', 'type' => 'physical', 'url' => "https://www.shopier.com/{$id}", 'media' => [],
            'priceData' => ['currency' => 'TRY', 'price' => '100.00', 'discount' => false], 'stockQuantity' => $stock, 'variants' => $variants,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $overrides
     */
    private function order(string $id, array $lines, array $overrides = []): void
    {
        $this->orders[$id] = [
            'id' => $id, 'status' => 'unfulfilled', 'paymentStatus' => 'paid', 'dateCreated' => now()->setTimezone('Europe/Istanbul')->format('Y-m-d\TH:i:sO'),
            'currency' => 'TRY', 'totals' => ['subtotal' => '0', 'shipping' => '0.00', 'discount' => '0', 'total' => number_format(array_sum(array_column($lines, 'total')), 2, '.', '')],
            'shippingInfo' => ['firstName' => 'Ayşe', 'email' => 'musteri@ornek.test', 'phone' => '5550000000', 'address' => 'Gizli Sokak 1', 'nationalId' => '11111111111'],
            'note' => 'kapıya bırak', 'lineItems' => $lines, 'fulfillments' => [], 'returns' => [], 'refunds' => [],
            ...$overrides,
        ];
    }

    /** @return array<string, mixed> */
    private function line(string $productId, ?string $selectionId, int $quantity): array
    {
        return [
            'productId' => $productId, 'title' => $this->products[$productId]['title'], 'type' => 'physical',
            'selection' => $selectionId === null ? [] : [['id' => $selectionId, 'title' => 'Kırmızı', 'variationTitle' => 'Renk']],
            'options' => [], 'quantity' => $quantity, 'price' => '100.00', 'total' => number_format($quantity * 100, 2, '.', ''),
        ];
    }

    private function refund(string $orderId, string $type, string $total, string $status = 'succeeded'): void
    {
        $at = now()->setTimezone('Europe/Istanbul')->format('Y-m-d\TH:i:sO');
        $this->orders[$orderId]['refunds'][] = [
            'id' => $orderId.'0'.count($this->orders[$orderId]['refunds']), 'type' => $type, 'status' => $status,
            'dateCreated' => $at, 'dateRefunded' => $at, 'total' => $total,
        ];
    }

    private function shipOnShopier(string $orderId): void
    {
        $this->orders[$orderId]['status'] = 'fulfilled';
        $this->orders[$orderId]['fulfillments'] = [[
            'type' => 'firstShipment', 'status' => 'shipped', 'company' => 'yurtici', 'trackingNumber' => 'YK1',
            'dateDispatched' => now()->setTimezone('Europe/Istanbul')->format('Y-m-d\TH:i:sO'),
        ]];
    }

    // ──────────────────────────────────────────────────── yardımcılar

    /** @return array{0: Tenant, 1: ChannelConnection} */
    private function connectAndImport(): array
    {
        $this->seed(ChannelTypeSeeder::class);
        $tenant = (new CreateTenant)->run(name: 'Shopier Dilim '.uniqid(), owner: User::factory()->create());

        $connection = $this->asTenant($tenant, fn (): ChannelConnection => app(ConnectChannel::class)->run(
            channelTypeCode: 'shopier',
            label: 'Shopier mağazam',
            storeUrl: null,
            secrets: [ShopierAdapter::TOKEN_SECRET => 'TOKEN-12345'],
            settings: [ShopierAdapter::SHOP_KEY => 'magazam'],
            accountId: 'magazam',
        ));
        $this->assertSame('active', $connection->status, (string) $connection->last_error);

        $result = $this->asTenant($tenant, fn () => app(ImportProductsFromChannel::class)->run($connection, $this->warehouse($tenant)->id));
        $this->assertSame([], $result->errors);

        return [$tenant, $connection];
    }

    private function push(Tenant $tenant, ChannelConnection $connection, string $externalId): void
    {
        // Yazma izinleri kapalı doğar; satıcı stok göndermeyi kendisi açar.
        $this->asTenant($tenant, fn () => $connection->forceFill(['stock_sync_enabled' => true])->save());

        $operation = $this->asTenant($tenant, fn (): SyncOperation => app(OpenSyncOperation::class)->run(
            Listing::query()->where('channel_connection_id', $connection->id)->where('external_id', $externalId)->firstOrFail(),
            SyncDomain::INVENTORY,
            99,
        ));

        app()->call([(new PushInventory($operation->id, $tenant->id))->withFakeQueueInteractions(), 'handle']);

        $this->assertSame('completed', $this->asTenant($tenant, fn () => $operation->fresh()->status->value));
    }

    private function poll(Tenant $tenant): void
    {
        $this->travel(10)->minutes();
        app(PollChannelOrders::class)->run();

        $ids = $this->asTenant($tenant, fn (): array => InboxMessage::query()
            ->where('status', 'pending')->orderBy('received_at')->orderBy('id')->pluck('id')->all());

        foreach ($ids as $id) {
            (new ProcessInboxMessage($tenant->id, $id))->handle(app(OrderEventRouter::class));
        }
    }

    private function ourOrder(Tenant $tenant, string $externalId): Order
    {
        return $this->asTenant($tenant, fn (): Order => Order::query()->where('external_id', $externalId)->firstOrFail());
    }

    private function available(Tenant $tenant, string $sku): int
    {
        return (int) $this->asTenant($tenant, fn () => DB::table('inventory_levels')
            ->where('tenant_id', $tenant->id)
            ->where('variant_id', Variant::query()->where('sku', $sku)->firstOrFail()->id)
            ->value('available'));
    }

    /** @return list<string> */
    private function refundAmounts(Tenant $tenant): array
    {
        return DB::table('order_refunds')->where('tenant_id', $tenant->id)->orderBy('external_refund_id')->pluck('amount')->map(strval(...))->all();
    }

    private function assertLedger(Tenant $tenant): void
    {
        foreach ($this->asTenant($tenant, fn (): array => Variant::query()->pluck('id')->all()) as $id) {
            $this->assertLedgerMatchesProjection($tenant->id, $this->warehouse($tenant)->id, $id);
        }
    }

    private function warehouse(Tenant $tenant): Warehouse
    {
        return $this->asTenant($tenant, fn (): Warehouse => Warehouse::query()->where('is_default', true)->firstOrFail());
    }
}
