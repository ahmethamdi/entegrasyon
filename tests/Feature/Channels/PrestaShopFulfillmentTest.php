<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Contracts\AdapterResult;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Sync\Enums\ErrorClass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsPrestaShopConnection;
use Tests\TestCase;

/** PrestaShop kargo bildirimi: takip numarası + "kargoda" durumu, e-posta yok. */
final class PrestaShopFulfillmentTest extends TestCase
{
    use BuildsPrestaShopConnection;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPrestaShop();
        $this->shop->order(501, 37, []);
        $this->shop->tables['order_carriers'] = [
            70 => ['id' => 70, 'id_order' => '501', 'id_carrier' => '3', 'weight' => '1.5', 'shipping_cost_tax_incl' => '20.000000', 'tracking_number' => ''],
            71 => ['id' => 71, 'id_order' => '999', 'id_carrier' => '3', 'weight' => '1.5', 'shipping_cost_tax_incl' => '20.000000', 'tracking_number' => 'BASKA'],
        ];
    }

    #[Test]
    public function the_tracking_number_is_written_and_the_order_marked_shipped_once(): void
    {
        $this->assertTrue($this->push()->successful);

        $this->assertSame('YK123', $this->shop->tables['order_carriers'][70]['tracking_number']);
        $this->assertSame('BASKA', $this->shop->tables['order_carriers'][71]['tracking_number']);
        $this->assertSame('34', $this->shop->tables['orders'][501]['current_state']);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'sendemail'));

        // Yeniden denenen iş ikinci durum kaydı açmaz.
        $writes = count($this->shop->writes);
        $this->assertTrue($this->push()->data['already_shipped'] ?? false);
        $this->assertCount($writes, $this->shop->writes);
    }

    /** 1.7'de PUT: kargo kaydının öteki alanları kaybolmaz. */
    #[Test]
    public function on_1_7_the_carrier_record_keeps_its_other_fields(): void
    {
        $this->shop->version = '1.7.8.9';

        $this->assertTrue($this->push()->successful);

        $record = $this->shop->tables['order_carriers'][70];
        $this->assertSame(['501', '3', '1.5', '20.000000', 'YK123'],
            [$record['id_order'], $record['id_carrier'], $record['weight'], $record['shipping_cost_tax_incl'], $record['tracking_number']]);
    }

    /** İptal edilmiş siparişe kargo yazılmaz; teslim edilen geriye alınmaz. */
    #[Test]
    public function a_cancelled_order_is_refused_and_a_delivered_one_is_not_moved_back(): void
    {
        $this->shop->tables['orders'][501]['current_state'] = '31';
        $result = $this->push();
        $this->assertSame(ErrorClass::VALIDATION, $result->errorClass);
        $this->assertSame([], $this->shop->writes);

        $this->shop->tables['orders'][501]['current_state'] = '35';
        $this->assertTrue($this->push()->successful);
        $this->assertSame('35', $this->shop->tables['orders'][501]['current_state']);
        $this->assertSame('YK123', $this->shop->tables['order_carriers'][70]['tracking_number']);
    }

    #[Test]
    public function missing_records_are_explained(): void
    {
        $this->assertSame(ErrorClass::VALIDATION, $this->push(tracking: ' ')->errorClass);
        $this->assertSame(ErrorClass::NOT_FOUND, $this->push(orderId: '404')->errorClass);

        unset($this->shop->tables['order_carriers'][70]);
        $this->assertStringContainsString('kargo kaydı yok', (string) $this->push()->errorMessage);
        $this->assertSame([], $this->shop->writes);
    }

    #[Test]
    public function active_carriers_are_listed(): void
    {
        $this->shop->tables['carriers'] = [
            1 => ['id' => 1, 'name' => '0', 'active' => '1', 'deleted' => '0'],
            2 => ['id' => 2, 'name' => 'Yurtiçi', 'active' => '1', 'deleted' => '0'],
            3 => ['id' => 3, 'name' => 'Eski', 'active' => '1', 'deleted' => '1'],
        ];

        $this->assertSame(['2' => 'Yurtiçi'], $this->adapter()->fetchCarriers());
    }

    private function push(string $tracking = 'YK123', string $orderId = '501'): AdapterResult
    {
        $order = new Order;
        $order->external_id = $orderId;
        $fulfillment = new Fulfillment;
        $fulfillment->tracking_number = $tracking;
        $fulfillment->setRelation('order', $order);

        return $this->adapter()->pushFulfillment($fulfillment);
    }
}
