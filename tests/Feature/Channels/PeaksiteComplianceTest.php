<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Adapters\Peaksite\PeaksiteAdapter;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Peaksite KVKK webhook'ları — `/webhooks/peaksite/compliance`. İmza
 * uygulamanın webhook sırrıyla; mağaza başlıktaki adresten (kalıcı ya da
 * vitrin) bulunur; sipariş kaydı kalır, kişisel alanlar silinir.
 */
final class PeaksiteComplianceTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'pk-webhook-sirri';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.peaksite.webhook_secret', self::SECRET);
    }

    #[Test]
    public function an_unsigned_or_wrongly_signed_request_is_rejected(): void
    {
        $this->send('customers/redact', 'lavanta.peaksite.io', [], secret: 'baska')->assertStatus(401);
        $this->call('POST', '/webhooks/peaksite/compliance', content: '{}')->assertStatus(401);
    }

    #[Test]
    public function a_signed_body_replayed_with_another_shop_or_topic_header_is_rejected(): void
    {
        [$tenant, $connection] = $this->connected();
        $this->orders($tenant, $connection, ['1043']);

        // Gövde başka mağazaya imzalı; başlık bizim mağazayı gösteriyor
        $raw = (string) json_encode(['event_id' => 'e1', 'topic' => 'customers/data_request', 'shop_domain' => 'baska.peaksite.io', 'resource' => []]);
        $sign = base64_encode(hash_hmac('sha256', $raw, self::SECRET, true));

        $this->call('POST', '/webhooks/peaksite/compliance', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PEAKSITE_TOPIC' => 'shop/redact',
            'HTTP_X_PEAKSITE_SHOP_DOMAIN' => 'lavanta.peaksite.io',
            'HTTP_X_PEAKSITE_HMAC_SHA256' => $sign,
        ], content: $raw)->assertStatus(401);

        $this->assertSame(1, $this->asSystem(fn (): int => DB::table('orders')->whereNotNull('customer_ref')->count()));
        $this->assertSame('active', $this->asSystem(fn () => ChannelConnection::query()->findOrFail($connection->id)->status));
    }

    #[Test]
    public function customers_redact_clears_only_the_listed_orders_found_by_the_storefront_host(): void
    {
        [$tenant, $connection] = $this->connected();
        $this->orders($tenant, $connection, ['1043', '1044']);

        $this->send('customers/redact', 'www.lavanta-marka.example', ['orders_to_redact' => [1043]])->assertStatus(200);

        $refs = $this->asSystem(fn () => DB::table('orders')->orderBy('external_id')->pluck('customer_ref', 'external_id')->all());
        $this->assertNull($refs['1043']);
        $this->assertNotNull($refs['1044']);
    }

    #[Test]
    public function shop_redact_clears_every_order_and_revokes_access(): void
    {
        [$tenant, $connection] = $this->connected();
        $this->orders($tenant, $connection, ['1043', '1044']);

        $this->send('shop/redact', 'lavanta.peaksite.io', ['shop_id' => 7])->assertStatus(200);

        $this->assertSame(0, $this->asSystem(fn (): int => DB::table('orders')->whereNotNull('customer_ref')->count()));
        $this->assertNotSame('active', $this->asSystem(fn () => ChannelConnection::query()->findOrFail($connection->id)->status));
    }

    #[Test]
    public function an_unknown_shop_is_acknowledged_without_touching_anything(): void
    {
        [$tenant, $connection] = $this->connected();
        $this->orders($tenant, $connection, ['1043']);

        $this->send('shop/redact', 'baska.peaksite.io', [])->assertStatus(200);

        $this->assertSame(1, $this->asSystem(fn (): int => DB::table('orders')->whereNotNull('customer_ref')->count()));
    }

    /** @param  array<string, mixed>  $resource */
    private function send(string $topic, string $shop, array $resource, string $secret = self::SECRET): TestResponse
    {
        $raw = (string) json_encode(['event_id' => 'e1', 'topic' => $topic, 'shop_domain' => $shop, 'resource' => $resource]);

        return $this->call('POST', '/webhooks/peaksite/compliance', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PEAKSITE_TOPIC' => $topic,
            'HTTP_X_PEAKSITE_SHOP_DOMAIN' => $shop,
            'HTTP_X_PEAKSITE_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $raw, $secret, true)),
        ], content: $raw);
    }

    /** @param  list<string>  $externalIds */
    private function orders(Tenant $tenant, ChannelConnection $connection, array $externalIds): void
    {
        $this->asTenant($tenant, function () use ($connection, $externalIds): void {
            foreach ($externalIds as $id) {
                Order::query()->create([
                    'channel_connection_id' => $connection->id,
                    'external_id' => $id,
                    'status' => 'paid',
                    'currency' => 'TRY',
                    'grand_total' => '100.00',
                    'customer_ref' => ['external_customer_id' => '9'],
                ]);
            }
        });
    }

    /** @return array{0: Tenant, 1: ChannelConnection} */
    private function connected(): array
    {
        $this->asSystem(fn () => ChannelType::query()->updateOrCreate(['code' => 'peaksite'], [
            'name' => 'Peaksite', 'kind' => 'storefront', 'adapter_class' => PeaksiteAdapter::class,
            'supports_webhooks' => true, 'is_active' => true,
        ]));

        $tenant = (new CreateTenant)->run(name: 'KVKK '.uniqid(), owner: User::factory()->create());

        $connection = $this->asTenant($tenant, fn (): ChannelConnection => ChannelConnection::factory()->create([
            'channel_type_code' => 'peaksite',
            'external_account_id' => 'lavanta.peaksite.io',
            'status' => 'active',
            'settings' => [PeaksiteAdapter::STOREFRONT_HOST_KEY => 'www.lavanta-marka.example'],
        ]));

        return [$tenant, $connection];
    }
}
