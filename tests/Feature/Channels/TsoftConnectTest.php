<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Actions\ConnectChannel;
use App\Domain\Channels\Adapters\Tsoft\TsoftAdapter;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\ChannelConnectForm;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** T-Soft bağlantısı — çift → 24 saatlik anahtar → sağlık (IkasConnectTest'in kardeşi). */
final class TsoftConnectTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://magazam.tsoft.biz/api/v3/admin/2026-01/';

    #[Test]
    public function connecting_exchanges_the_client_pair_then_checks_health(): void
    {
        Http::fake([
            self::API.'auth/client-tokens' => Http::response(['data' => ['type' => 'client-tokens', 'id' => '1', 'attributes' => ['accessToken' => 'TOKEN-1', 'expiresIn' => 86400]]], 201),
            '*' => Http::response(['data' => []]),
        ]);

        $tenant = $this->makeTenant();
        $connection = $this->asTenant($tenant, fn (): ChannelConnection => $this->connect());

        $this->assertSame('active', $connection->status);

        $secrets = $this->asTenant($tenant, fn (): array => app(CredentialVault::class)->read($connection));
        $this->assertSame('TOKEN-1', $secrets['access_token']);
        $this->assertSame('CSECRET-123', $secrets['client_secret']);
        // Sır `settings`'e (şifresiz, panele giden kolon) yazılmaz.
        $this->assertStringNotContainsString('CSECRET-123', (string) json_encode($connection->settings));

        Http::assertSent(static fn (Request $r): bool => str_starts_with($r->url(), self::API.'config/shop') && $r->hasHeader('Authorization', 'Bearer TOKEN-1'));
    }

    /** Anahtar reddedilirse bağlantı `pending` kalır, kimliksiz istek atılmaz. */
    #[Test]
    public function a_rejected_key_leaves_the_connection_pending(): void
    {
        Http::fake(['*' => Http::response(['errors' => [['status' => '403', 'title' => 'Forbidden']]], 403)]);

        $connection = $this->asTenant($this->makeTenant(), fn (): ChannelConnection => $this->connect());

        $this->assertSame('pending', $connection->status);
        $this->assertNotNull($connection->last_error);
        $this->assertStringNotContainsString('CSECRET-123', (string) $connection->last_error);
        Http::assertNotSent(static fn (Request $r): bool => ! str_ends_with($r->url(), 'auth/client-tokens'));
    }

    /** Sağlık kontrolünün istediği her alan formda sorulur. */
    #[Test]
    public function the_form_asks_for_everything_the_connection_needs(): void
    {
        $this->assertTrue(ChannelConnectForm::exchangesToken('tsoft'));
        $this->assertSame(TsoftAdapter::DOMAIN_KEY, ChannelConnectForm::accountField('tsoft'));
        $this->assertSame(['client_id', 'client_secret'], array_column(ChannelConnectForm::secretFields('tsoft'), 'name'));
    }

    private function connect(): ChannelConnection
    {
        return app(ConnectChannel::class)->run(
            channelTypeCode: 'tsoft',
            label: 'T-Soft mağazam',
            storeUrl: null,
            secrets: ['client_id' => 'CID-12345', 'client_secret' => 'CSECRET-123'],
            settings: [TsoftAdapter::DOMAIN_KEY => 'magazam.tsoft.biz'],
            accountId: 'magazam.tsoft.biz',
        );
    }

    private function makeTenant(): Tenant
    {
        $this->asSystem(fn () => ChannelType::query()->updateOrCreate(['code' => 'tsoft'], [
            'name' => 'T-Soft', 'kind' => 'storefront', 'adapter_class' => TsoftAdapter::class, 'supports_webhooks' => false, 'is_active' => true,
        ]));

        return (new CreateTenant)->run(name: 'T-Soft Bağlan '.uniqid(), owner: User::factory()->create());
    }
}
