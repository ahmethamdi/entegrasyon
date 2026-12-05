<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Adapters\Peaksite\PeaksiteAdapter;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Messaging\Jobs\ProcessInboxMessage;
use App\Domain\Messaging\Models\InboxMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Peaksite webhook'ları — uygulamanın WEBHOOK SIRRIYLA imzalı, gönderen
 * mağaza `X-Peaksite-Shop-Domain` (vitrin adresi) ile doğrulanır;
 * `app/uninstalled` bağlantıyı kapatır.
 */
final class PeaksiteWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'pk-webhook-sirri';

    private const SHOP = 'lavanta.peaksite.io';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.peaksite.webhook_secret', self::WEBHOOK_SECRET);
        config()->set('services.peaksite.client_secret', 'istemci-sirri-farkli');
        Queue::fake();
    }

    #[Test]
    public function a_signed_webhook_from_the_own_shop_is_accepted(): void
    {
        [, $connection] = $this->connected();

        $this->send($connection, self::SHOP)->assertStatus(202);
        // Özel alan adı (son sağlık kontrolünde okunan vitrin adresi) da kabul.
        $this->send($connection, 'WWW.Lavanta-Marka.example')->assertStatus(202);

        $this->assertSame(2, $this->asSystem(fn (): int => InboxMessage::query()->count()));
    }

    #[Test]
    public function another_shop_or_a_missing_shop_header_is_rejected(): void
    {
        [, $connection] = $this->connected();

        $this->send($connection, 'baska.peaksite.io')->assertStatus(401);
        $this->send($connection, null)->assertStatus(401);

        $this->assertSame(0, $this->asSystem(fn (): int => InboxMessage::query()->count()));
    }

    /** İstemci sırrıyla imzalanmış gövde GEÇMEZ — Peaksite webhook'ları ayrı sırla imzalar. */
    #[Test]
    public function only_the_webhook_secret_signs(): void
    {
        [, $connection] = $this->connected();

        $this->send($connection, self::SHOP, secret: 'istemci-sirri-farkli')->assertStatus(401);
        $this->send($connection, self::SHOP, signature: 'bozuk')->assertStatus(401);

        config()->set('services.peaksite.webhook_secret', null);
        $this->send($connection, self::SHOP)->assertStatus(401);
    }

    /** Sır döndürülürken eski sırla imzalanan `-Previous` başlığı da kabul edilir. */
    #[Test]
    public function the_previous_signature_header_covers_a_secret_rotation(): void
    {
        [, $connection] = $this->connected();

        $this->send($connection, self::SHOP, secret: 'peaksite-yeni-sir', previousSecret: self::WEBHOOK_SECRET)
            ->assertStatus(202);
    }

    #[Test]
    public function app_uninstalled_closes_the_connection(): void
    {
        [$tenant, $connection] = $this->connected();

        $this->send($connection, self::SHOP, topic: 'app/uninstalled', body: ['shop_domain' => self::SHOP])->assertStatus(202);

        $message = $this->asSystem(fn () => InboxMessage::query()->firstOrFail());
        (new ProcessInboxMessage($tenant->id, $message->id))->handle();

        $row = $this->asSystem(fn () => ChannelConnection::query()->findOrFail($connection->id));
        $this->assertSame('inactive', $row->status);
        $this->assertSame('Uygulama Peaksite mağazasından kaldırıldı.', $row->last_error);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function send(
        ChannelConnection $connection,
        ?string $shopDomain,
        string $topic = 'orders/create',
        array $body = ['event_id' => 'e', 'resource' => []],
        string $secret = self::WEBHOOK_SECRET,
        ?string $signature = null,
        ?string $previousSecret = null,
    ): TestResponse {
        $raw = (string) json_encode($body);

        $server = array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PEAKSITE_TOPIC' => $topic,
            'HTTP_X_PEAKSITE_EVENT_ID' => 'evt-'.uniqid(),
            'HTTP_X_PEAKSITE_HMAC_SHA256' => $signature ?? base64_encode(hash_hmac('sha256', $raw, $secret, true)),
            'HTTP_X_PEAKSITE_HMAC_SHA256_PREVIOUS' => $previousSecret !== null ? base64_encode(hash_hmac('sha256', $raw, $previousSecret, true)) : null,
            'HTTP_X_PEAKSITE_SHOP_DOMAIN' => $shopDomain,
        ], static fn ($v): bool => $v !== null);

        return $this->call('POST', '/webhooks/'.$connection->id, server: $server, content: $raw);
    }

    /** @return array{0: Tenant, 1: ChannelConnection} */
    private function connected(): array
    {
        $this->asSystem(fn () => ChannelType::query()->updateOrCreate(['code' => 'peaksite'], [
            'name' => 'Peaksite', 'kind' => 'storefront', 'adapter_class' => PeaksiteAdapter::class,
            'supports_webhooks' => true, 'is_active' => true,
        ]));

        $tenant = (new CreateTenant)->run(name: 'Lavanta '.uniqid(), owner: User::factory()->create());

        $connection = $this->asTenant($tenant, function (): ChannelConnection {
            $connection = ChannelConnection::factory()->create([
                'channel_type_code' => 'peaksite',
                'external_account_id' => self::SHOP,
                'status' => 'active',
                'settings' => [
                    PeaksiteAdapter::LOCATION_KEY => 'gid://peaksite/Location/7',
                    PeaksiteAdapter::STOREFRONT_HOST_KEY => 'www.lavanta-marka.example',
                ],
            ]);

            app(CredentialVault::class)->store($connection, ['access_token' => 'pk-erisim']);

            return $connection;
        });

        return [$tenant, $connection];
    }
}
