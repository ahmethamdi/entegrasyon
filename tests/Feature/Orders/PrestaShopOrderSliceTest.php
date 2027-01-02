<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Domain\Channels\Adapters\PrestaShop\PrestaShopAdapter;
use App\Domain\Inventory\Enums\MovementType;
use App\Domain\Messaging\Jobs\ProcessInboxMessage;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Routing\OrderEventRouter;
use App\Domain\Orders\Support\PollChannelOrders;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\AssertsLedgerIntegrity;
use Tests\Concerns\BuildsPrestaShopConnection;
use Tests\Support\Channels\FakePrestaShop;
use Tests\TestCase;

/** PrestaShop siparişi gerçek zincirden geçer: yoklama → inbox → stok. */
final class PrestaShopOrderSliceTest extends TestCase
{
    use AssertsLedgerIntegrity;
    use BuildsPrestaShopConnection;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-02 09:00:00');
        $this->setUpPrestaShop();
    }

    #[Test]
    public function an_order_reduces_stock_once_and_its_cancellation_returns_it(): void
    {
        $cup = $this->variant('KUPA');
        $this->move($cup, MovementType::IMPORT, 10);
        $this->shop->order(501, 37, [FakePrestaShop::row(9001, 20, 0, 'KUPA', 3)]);

        $this->poll();
        $this->assertSame(7, $this->available($cup));

        $order = $this->order(501);
        $this->assertSame(['XKBKNABJK', 'Ödeme alındı', 'awaiting_shipment', 'TRY', '250.00'],
            [$order->external_number, $order->status, $order->state, $order->currency, (string) $order->grand_total]);
        // 11:30 İstanbul = 08:30 UTC.
        $this->assertSame('2027-01-02T08:30:00+00:00', $order->placed_at->toIso8601String());
        $this->assertSame('180.00', (string) $order->lines->first()->line_total);

        // Aynı durum ve sonraki durumlar stoğu yeniden düşürmez.
        $this->poll();
        $this->moveTo(501, '34');
        $this->poll();
        $this->assertSame(7, $this->available($cup));
        $this->assertSame('shipped', $this->order(501)->state);

        $this->moveTo(501, '31');
        $this->poll();
        $this->poll();
        $this->assertSame(10, $this->available($cup));
        $this->assertSame('cancelled', $this->order(501)->state);

        $this->assertLedgerMatchesProjection($this->tenant->id, $this->warehouseId(), $cup->id);
    }

    /** İade da, ödeme hatası da yalnız ALINMIŞ siparişte stok döndürür. */
    #[Test]
    public function a_return_or_payment_error_restocks_only_a_known_order(): void
    {
        $cup = $this->variant('KUPA');
        $this->move($cup, MovementType::IMPORT, 10);

        $row = [FakePrestaShop::row(9001, 20, 0, 'KUPA', 3)];
        foreach ([31, 32, 33] as $index => $state) {
            $this->shop->order(600 + $index, $state, $row);
        }
        $this->poll();
        $this->assertSame(10, $this->available($cup));
        $this->assertSame(0, $this->asTenant($this->tenant, fn (): int => InboxMessage::query()->count()));

        $this->shop->order(501, 37, $row);
        $this->shop->order(502, 38, $row);
        $this->poll();
        $this->assertSame(4, $this->available($cup));
        $this->assertSame('awaiting_payment', $this->order(502)->state);

        $this->moveTo(501, '33');
        $this->moveTo(502, '32');
        $this->poll();
        $this->assertSame(10, $this->available($cup));
    }

    /** İptalin ardından iade (ya da hatadan sonra iptal) stoğu İKİNCİ kez eklemez. */
    #[Test]
    public function consecutive_cancel_and_refund_states_restock_only_once(): void
    {
        $cup = $this->variant('KUPA');
        $this->move($cup, MovementType::IMPORT, 10);
        $this->shop->order(501, 37, [FakePrestaShop::row(9001, 20, 0, 'KUPA', 3)]);
        $this->shop->order(502, 37, [FakePrestaShop::row(9002, 20, 0, 'KUPA', 2)]);
        $this->poll();
        $this->assertSame(5, $this->available($cup));

        foreach ([['31', '32'], ['33', '31']] as [$first, $second]) {
            $this->moveTo(501, $first);
            $this->moveTo(502, $second);
            $this->poll();
            $this->assertSame(10, $this->available($cup));
        }
    }

    /**
     * Mağazanın kendi eklediği durum `updated` sayılır: kimliği kurulumdaki
     * "iptal" numarası (6) olsa da, adı "vazgeçti" olsa da. Satıcı kimliği
     * ayarda yazdıysa iptaldir.
     */
    #[Test]
    public function an_unknown_state_never_touches_stock_unless_the_merchant_mapped_it(): void
    {
        $cup = $this->variant('KUPA');
        $this->move($cup, MovementType::IMPORT, 10);
        $this->shop->order(501, 37, [FakePrestaShop::row(9001, 20, 0, 'KUPA', 3)]);
        $this->poll();

        foreach (['6', '41'] as $state) {
            $this->moveTo(501, $state);
            $this->poll();
            $this->assertSame(7, $this->available($cup), $state);
            $this->assertSame('awaiting_shipment', $this->order(501)->state);
        }

        $this->asTenant($this->tenant, function (): void {
            $connection = $this->connection->fresh();
            $connection->update(['settings' => [...$connection->settings, PrestaShopAdapter::CANCEL_STATES_KEY => '15, 41']]);
        });
        $this->shop->order(502, 37, [FakePrestaShop::row(9002, 20, 0, 'KUPA', 2)]);
        $this->poll();
        $this->assertSame(5, $this->available($cup));

        $this->moveTo(502, '41');
        $this->poll();
        $this->assertSame(7, $this->available($cup));
    }

    /** Müşteri ve adres bilgisi inbox'a girmez. */
    #[Test]
    public function personal_data_never_reaches_the_inbox(): void
    {
        $this->shop->order(501, 37, [FakePrestaShop::row(9001, 20, 0, 'KUPA', 3)]);
        $this->poll();

        $payload = $this->asTenant($this->tenant, fn () => InboxMessage::query()->firstOrFail()->payload);
        $this->assertSame([], array_intersect(['id_customer', 'id_address_delivery', 'note', 'associations'], array_keys($payload)));
        $this->assertStringNotContainsString('Ali Veli', (string) json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Referans tekil değildir: satır önce bağlı kimlikle eşlenir. Ürün 34
     * ile kombinasyon 34 de karışmaz.
     */
    #[Test]
    public function a_bound_line_hits_its_own_variant_despite_a_shared_reference(): void
    {
        $wrong = $this->variant('IKIZ');
        $right = $this->variant('PRE-V34');
        $product = $this->variant('URUN-34');
        foreach ([$wrong, $right, $product] as $variant) {
            $this->move($variant, MovementType::IMPORT, 10);
        }
        $this->listing($right, '12-34');
        $this->listing($product, '34');

        $this->shop->order(501, 37, [FakePrestaShop::row(9001, 12, 34, 'IKIZ', 2), FakePrestaShop::row(9002, 34, 0, '', 1)]);
        $this->poll();

        $this->assertSame([10, 8, 9], [$this->available($wrong), $this->available($right), $this->available($product)]);
    }

    /** Eşleşmeyen satır siparişi düşürmez, başka varyanta da bağlanmaz. */
    #[Test]
    public function an_unmatched_line_keeps_the_order_and_touches_no_stock(): void
    {
        $cup = $this->variant('KUPA');
        $this->move($cup, MovementType::IMPORT, 10);
        $this->shop->order(501, 37, [FakePrestaShop::row(9001, 77, 0, '', 3)]);
        $this->poll();

        $this->assertNull($this->order(501)->lines->first()->variant_id);
        $this->assertSame(10, $this->available($cup));
    }

    /** Kuponlu siparişte satırın neti bilinmez; uydurulmaz. */
    #[Test]
    public function an_order_discount_is_not_presented_as_a_line_net(): void
    {
        $this->shop->order(501, 37, [FakePrestaShop::row(9001, 20, 0, 'KUPA', 2)]);
        $this->shop->order(502, 37, [FakePrestaShop::row(9002, 20, 0, 'KUPA', 2)], extra: ['total_discounts_tax_incl' => '30.000000', 'id_currency' => '2']);
        $this->poll();

        $plain = $this->order(501)->lines->first();
        $this->assertSame(['120.00', '20.00'], [(string) $plain->net_line_total, (string) $plain->vat_amount]);
        $this->assertNull($this->order(502)->lines->first()->net_line_total);
        $this->assertSame('EUR', $this->order(502)->currency);
    }

    /** Sorgu mağaza saatindedir; iki sayfa da gezilir. */
    #[Test]
    public function the_window_is_sent_in_store_time_and_pages_are_walked(): void
    {
        foreach (range(1, 51) as $id) {
            $this->shop->order($id, 37, [FakePrestaShop::row($id, 20, 0, 'KUPA', 1)]);
        }

        $since = CarbonImmutable::parse('2027-01-02 08:00:00', 'UTC');
        $first = $this->adapter()->fetchOrders($since);
        $second = $this->adapter()->fetchOrders($since, $first->nextCursor);

        $this->assertSame([50, true, 1, false], [$first->count(), $first->hasMore, $second->count(), $second->hasMore]);
        Http::assertSent(function (Request $r): bool {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

            return str_contains($r->url(), '/api/orders?')
                && ($query['date'] ?? null) === '1'
                && str_starts_with($query['filter']['date_upd'] ?? '', '[2027-01-02 11:00:00,');
        });
    }

    /** Saat geri alındığında pencere bir saat genişler; yoksa sipariş kaçardı. */
    #[Test]
    public function the_window_widens_when_the_clock_goes_back(): void
    {
        $berlin = new DateTimeZone('Europe/Berlin');
        $since = CarbonImmutable::parse('2026-10-25 00:50:00', 'UTC');   // 02:50 yaz saati

        $this->assertSame('2026-10-25 01:50:00', PrestaShopAdapter::storeTime($since, $berlin, new DateTimeImmutable('2026-10-25 01:10:00 UTC')));
        $this->assertSame('2026-10-25 02:50:00', PrestaShopAdapter::storeTime($since, $berlin, new DateTimeImmutable('2026-10-25 00:55:00 UTC')));
    }

    /** Saat dilimi okunamazsa tur hata verir (imleç ilerlemez), UTC varsayılmaz. */
    #[Test]
    public function an_unreadable_timezone_stops_the_poll(): void
    {
        $this->shop->tables['configurations'] = array_filter($this->shop->tables['configurations'], static fn (array $c): bool => $c['name'] !== 'PS_TIMEZONE');

        $this->expectException(RuntimeException::class);
        $this->adapter()->fetchOrders(CarbonImmutable::now());
    }

    /** Çok mağazada yalnız bağlanan mağazanın siparişi ve ayarları. */
    #[Test]
    public function only_the_connected_shop_is_polled_with_its_own_settings(): void
    {
        $this->asTenant($this->tenant, fn () => $this->connection->update(['settings' => [...$this->connection->settings, PrestaShopAdapter::SHOP_ID_KEY => '2']]));
        $this->shop->config('PS_TIMEZONE', 'America/New_York', shop: 2);
        $this->shop->config('PS_TIMEZONE', 'Asia/Tokyo', shop: 3);
        $this->shop->order(501, 37, []);
        $this->shop->order(502, 37, [], extra: ['id_shop' => '2']);

        $page = $this->adapter()->fetchOrders(CarbonImmutable::parse('2027-01-01', 'UTC'));

        $this->assertSame([502], array_column($page->orders, 'id'));
        $this->assertSame('America/New_York', $page->orders[0]['_timezone']);
    }

    private function poll(): void
    {
        app(PollChannelOrders::class)->run();

        $ids = $this->asTenant($this->tenant, fn (): array => InboxMessage::query()
            ->where('status', 'pending')->orderBy('received_at')->orderBy('id')->pluck('id')->all());

        foreach ($ids as $id) {
            (new ProcessInboxMessage($this->tenant->id, $id))->handle(app(OrderEventRouter::class));
        }
    }

    /** Durum değişince PrestaShop `date_upd`'yi de ilerletir (mağaza saati). */
    private function moveTo(int $orderId, string $state): void
    {
        $this->shop->tables['orders'][$orderId]['current_state'] = $state;
        $this->shop->tables['orders'][$orderId]['date_upd'] = now('Europe/Istanbul')->format('Y-m-d H:i:s');
    }

    private function order(int $externalId): Order
    {
        return $this->asTenant($this->tenant, fn (): Order => Order::query()->with('lines')->where('external_id', (string) $externalId)->firstOrFail());
    }
}
