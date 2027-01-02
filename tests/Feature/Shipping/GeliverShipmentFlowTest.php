<?php

declare(strict_types=1);

namespace Tests\Feature\Shipping;

use App\Domain\Channels\Registry\AdapterRegistry;
use App\Domain\Channels\Support\ChannelRateLimiter;
use App\Domain\Channels\Support\CircuitBreaker;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Jobs\PushFulfillment;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Shipping\Actions\HandOverCarrierShipment;
use App\Domain\Shipping\Jobs\CreateCarrierShipment;
use App\Domain\Shipping\Jobs\TrackCarrierShipment;
use App\Domain\Shipping\Models\CarrierAccount;
use App\Domain\Shipping\Models\CarrierShipment;
use App\Domain\Shipping\Support\Carriers;
use App\Domain\Sync\Support\ChannelErrorText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Invoicing\InvoicingFixtures;
use Tests\TestCase;

/**
 * Geliver (doğrulama bekliyor, varsayılan gizli) — ayarlardan bağla →
 * siparişten gönderi aç → taşıyan firma ve takip numarası kanala.
 *
 * ⚠️ MOCK_TESTED: cevaplar docs.geliver.io örneklerinden; gerçek hesap yok.
 */
final class GeliverShipmentFlowTest extends TestCase
{
    use FakesRestCarriers;
    use InvoicingFixtures;
    use RefreshDatabase;

    private const RECIPIENT = 'Ayşe Yılmaz';

    private const ID = '1cd609f5-b4a2-45a4-8354-203aa5ee7900';

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection()->flushdb();
        $this->carrierHosts = ['geliver.io'];
        config(['shipping.unverified_enabled' => ['geliver']]);
    }

    #[Test]
    public function it_is_hidden_until_enabled_for_a_pilot(): void
    {
        config(['shipping.unverified_enabled' => []]);
        [, $user] = $this->shopifyOrder();

        $this->assertNotContains('geliver', Carriers::offered());
        $this->actingAs($user)->post('/settings/shipping', $this->form())->assertSessionHasErrors('provider');
        $this->assertSame([], $this->restCalls);
    }

    #[Test]
    public function connecting_needs_only_the_key_and_the_box_and_hides_the_key(): void
    {
        [$tenant, $user] = $this->shopifyOrder();
        $this->restReply('/organizations/me', $this->me(null), $this->me('adres-1'));

        $this->actingAs($user)->post('/settings/shipping', ['provider' => 'geliver', 'environment' => 'live', 'password' => 'glv-gizli', 'service_code' => 'PTT_KAPIDA_ODEME'])
            ->assertSessionHasErrors(['service_code', 'package_length', 'package_width', 'package_height', 'package_weight'])
            ->assertSessionDoesntHaveErrors('username');
        $this->assertSame([], $this->restCalls);

        // Gönderici adresi yok: satıcı neyi düzelteceğini okur, hesap kaydedilmez.
        $this->actingAs($user)->post('/settings/shipping', $this->form())->assertSessionHasErrors('carrier_geliver');
        $this->assertStringContainsString('gönderici adresi', session('errors')->first('carrier_geliver'));
        $this->assertSame(0, $this->asTenant($tenant, fn () => CarrierAccount::query()->count()));

        $this->actingAs($user)->post('/settings/shipping', $this->form())->assertSessionHasNoErrors();
        $account = $this->asTenant($tenant, fn () => CarrierAccount::query()->sole());
        $this->assertSame('glv-gizli', $account->password());
        $this->assertSame('20.5', $account->credential('package_width'), 'Sayı alanı da kaydedilir.');

        $response = $this->actingAs($user)->get('/settings/shipping')->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('carriers.2.code', 'geliver')
            ->where('carriers.2.unverified', true)
            ->where('carriers.2.account.username', null)
            ->where('carriers.2.fields.1.options.ARAS_STANDART', 'Aras Kargo')
            ->where('carriers.2.account.details.0.value', 'Aras Kargo'));
        $this->assertStringNotContainsString('glv-gizli', (string) $response->getContent());
    }

    #[Test]
    public function the_channel_is_told_the_carrier_that_really_moves_the_parcel(): void
    {
        Queue::fake();
        [$tenant, $user, $order] = $this->shopifyOrder();
        $this->account($tenant);

        $this->actingAs($user)->post("/orders/{$order->id}/carrier-shipment", ['carrier' => 'geliver'])->assertSessionHasNoErrors();
        $shipment = $this->shipment($tenant);

        $this->channelResponder = fn () => Http::response(['data' => ['order' => $this->shopifyShippingOrder()]]);
        $this->restReply('/labels/', Http::response('%PDF-1.4 etiket', 200));
        $this->restReply('/shipments', ['result' => true, 'data' => []]);
        $this->restReply('/transactions', ['result' => true, 'data' => ['shipment' => ['id' => self::ID, 'providerServiceCode' => 'ARAS_STANDART', 'labelURL' => 'https://api.geliver.io/labels/'.self::ID.'.pdf']]]);
        $this->runCreate($tenant, $shipment);

        $shipment = $this->shipment($tenant);
        $this->assertSame([CarrierShipment::STATUS_CREATED, null, 'Aras Kargo'], [$shipment->status, $shipment->tracking_number, $shipment->carrierName()]);
        $sent = $this->restCallsTo('/transactions')[0]['json']['shipment'];
        $this->assertSame($shipment->cargo_key, $sent['order']['orderNumber']);
        $this->assertSame((int) round((float) $order->grand_total), $sent['order']['totalAmount']);
        $this->assertGreaterThan(0, $sent['order']['totalAmount']);
        $this->actingAs($user)->get("/orders/{$order->id}/carrier-shipment/label.pdf")->assertOk();
        $this->assertRecipientNotStoredInPlainText();

        // Numara şubede oluşur: numarasız "kargolandı" gitmez, sonra BİR KEZ gider.
        $detail = fn (string $code, ?string $no): array => ['result' => true, 'data' => ['id' => self::ID, 'trackingNumber' => $no, 'trackingStatus' => ['trackingStatusCode' => $code]]];
        $this->restReply('/shipments/'.self::ID, $detail('PRE_TRANSIT', null), $detail('TRANSIT', null), $detail('TRANSIT', '5566'), $detail('DELIVERED', '5566'));
        $this->runTrack($tenant, $shipment);
        $this->runTrack($tenant, $shipment);
        Queue::assertNotPushed(PushFulfillment::class);
        $this->runTrack($tenant, $shipment);
        $this->runTrack($tenant, $shipment);

        Queue::assertPushed(PushFulfillment::class, 1);
        $fulfillment = $this->asTenant($tenant, fn () => Fulfillment::query()->sole());
        $this->assertSame(['Aras Kargo', '5566'], [$fulfillment->carrier, $fulfillment->tracking_number], 'Kanala "Geliver" değil taşıyan firma gider.');
        $this->assertSame(CarrierShipment::STATUS_DELIVERED, $this->shipment($tenant)->status);
    }

    // ─────────────────────────────────────────────────── yardımcılar

    /** @return array<string, mixed> */
    private function form(): array
    {
        return [
            'provider' => 'geliver', 'environment' => 'live', 'password' => 'glv-gizli', 'service_code' => 'ARAS_STANDART',
            'package_length' => 30, 'package_width' => 20.5, 'package_height' => 15, 'package_weight' => 2, 'sender_address_id' => '',
        ];
    }

    private function me(?string $sender): array
    {
        return ['result' => true, 'data' => ['organizationID' => '20000000-0000-0000-0000-000000000001', 'defaultSenderAddressID' => $sender]];
    }

    /** @return array{0: Tenant, 1: User, 2: Order} */
    private function shopifyOrder(): array
    {
        [$tenant, $user, $order] = $this->trendyolOrder('shopify');
        $this->asTenant($tenant, fn () => Order::query()->whereKey($order->id)->update(['state' => 'awaiting_shipment']));

        return [$tenant, $user, $order->fresh()];
    }

    private function account(Tenant $tenant): CarrierAccount
    {
        return $this->asTenant($tenant, fn (): CarrierAccount => CarrierAccount::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'geliver',
            'environment' => CarrierAccount::ENV_LIVE,
            'credentials' => [
                'username' => '', 'password' => 'glv-gizli', 'service_code' => 'ARAS_STANDART',
                'package_length' => '30', 'package_width' => '20', 'package_height' => '15', 'package_weight' => '2',
            ],
            'status' => CarrierAccount::STATUS_CONNECTED,
            'verified_at' => now(),
        ]));
    }

    private function shipment(Tenant $tenant): CarrierShipment
    {
        return $this->asTenant($tenant, fn (): CarrierShipment => CarrierShipment::query()->sole());
    }

    private function runCreate(Tenant $tenant, CarrierShipment $shipment): void
    {
        Redis::connection()->flushdb();
        $job = (new CreateCarrierShipment($shipment->id, $tenant->id))->withFakeQueueInteractions();
        $job->handle(app(AdapterRegistry::class), app(Carriers::class), app(ChannelErrorText::class), app(CircuitBreaker::class), app(ChannelRateLimiter::class));
    }

    private function runTrack(Tenant $tenant, CarrierShipment $shipment): void
    {
        $this->travel(30)->minutes();
        (new TrackCarrierShipment($shipment->id, $tenant->id))->handle(app(Carriers::class), app(HandOverCarrierShipment::class));
    }

    private function shopifyShippingOrder(): array
    {
        return [
            'cancelledAt' => null,
            'email' => 'ayse@example.com',
            'phone' => null,
            'shippingAddress' => [
                'name' => self::RECIPIENT, 'company' => null, 'address1' => 'Caferağa Mah. Moda Cad. No:12', 'address2' => 'D:3',
                'city' => 'Kadıköy', 'province' => 'İstanbul', 'phone' => '+90 532 111 22 33', 'countryCodeV2' => 'TR',
            ],
        ];
    }

    private function assertRecipientNotStoredInPlainText(): void
    {
        foreach (['carrier_shipments', 'orders', 'order_events', 'fulfillments', 'sync_operations'] as $table) {
            $dump = json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString(self::RECIPIENT, (string) $dump, "{$table} alıcının adını düz metin saklıyor.");
            $this->assertStringNotContainsString('Moda Cad', (string) $dump, "{$table} alıcının adresini düz metin saklıyor.");
        }
    }
}
