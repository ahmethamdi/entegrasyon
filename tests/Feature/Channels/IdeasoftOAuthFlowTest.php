<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Adapters\Ideasoft\IdeasoftAdapter;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\ChannelConnectForm;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** IdeaSoft bağlama akışı — gerçek rotalar, sahte kanal. */
final class IdeasoftOAuthFlowTest extends TestCase
{
    use RefreshDatabase;

    /** Form → bağlantı + kasa → IdeaSoft onay sayfası. */
    #[Test]
    public function the_connect_form_sends_the_seller_to_the_approval_page(): void
    {
        Http::fake();
        $this->channelType(active: true);
        $user = User::factory()->create();
        $tenant = (new CreateTenant)->run(name: 'IdeaSoft', owner: $user);

        $response = $this->actingAs($user)->post(route('channels.store'), [
            'channel_type_code' => 'ideasoft', 'label' => 'Mağazam',
            'client_id' => 'CID-12345', 'client_secret' => 'CSECRET-123',
            IdeasoftAdapter::DOMAIN_KEY => 'Magazam.MyIdeasoft.com',
        ]);

        $response->assertRedirect();
        $target = (string) $response->headers->get('Location');
        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://magazam.myideasoft.com/panel/auth?', $target);
        $this->assertSame('CID-12345', $query['client_id']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame(route('channels.ideasoft.callback'), $query['redirect_uri']);
        $this->assertSame(session('ideasoft.oauth.state'), $query['state']);
        $this->assertStringNotContainsString('CSECRET', $target);

        $connection = $this->asTenant($tenant, fn () => ChannelConnection::query()->firstOrFail());
        $this->assertStringNotContainsString('CSECRET', (string) json_encode($connection->settings));
        // Yetkilendirme bitmeden kanala istek yok.
        Http::assertNothingSent();
    }

    /** Alan adı istek adresine girer; adres biçimi reddedilir ve sır oturuma düşmez. */
    #[Test]
    public function a_domain_with_a_path_is_rejected_and_the_secret_is_not_flashed(): void
    {
        $this->channelType(active: true);
        $user = User::factory()->create();
        (new CreateTenant)->run(name: 'IdeaSoft', owner: $user);

        $this->actingAs($user)->from(route('channels.create'))->post(route('channels.store'), [
            'channel_type_code' => 'ideasoft', 'label' => 'Mağazam',
            'client_id' => 'CID-12345', 'client_secret' => 'CSECRET-123',
            IdeasoftAdapter::DOMAIN_KEY => 'kotu.com/yol?x=',
        ])->assertSessionHasErrors(IdeasoftAdapter::DOMAIN_KEY);

        $this->assertArrayNotHasKey('client_secret', (array) session('_old_input'));
    }

    /** Satıcının panele yapıştıracağı dönüş adresi adımlarda görünür. */
    #[Test]
    public function the_form_shows_our_callback_address(): void
    {
        $steps = ChannelConnectForm::present('ideasoft')['steps'];

        $this->assertNotEmpty(array_filter($steps, static fn (string $s): bool => str_contains($s, route('channels.ideasoft.callback'))));
        $this->assertStringNotContainsString(':callback', implode(' ', $steps));
    }

    #[Test]
    public function the_code_is_exchanged_and_stored_in_the_vault(): void
    {
        [$user, $connection] = $this->seller();
        Http::fake([
            '*/oauth/v2/token' => Http::response(['access_token' => 'TOKEN-12345', 'expires_in' => 86400, 'token_type' => 'bearer', 'refresh_token' => 'REFRESH-12345']),
            '*' => Http::response([]),
        ]);

        $this->returnFromIdeasoft($user, $connection, ['code' => 'KOD', 'state' => 'S-1'])->assertRedirect(route('channels.index'));

        $secrets = $this->secrets($connection);
        $this->assertSame('TOKEN-12345', $secrets['access_token']);
        $this->assertSame('REFRESH-12345', $secrets['refresh_token']);
        $this->assertSame('CSECRET-123', $secrets['client_secret']);
        $this->assertSame('active', $this->asSystem(fn () => $connection->fresh()->status));
        $this->assertNull(session('ideasoft.oauth.state'));

        Http::assertSent(static fn (Request $r): bool => $r->url() === 'https://magazam.myideasoft.com/oauth/v2/token'
            && $r['grant_type'] === 'authorization_code' && $r['code'] === 'KOD'
            && $r['redirect_uri'] === route('channels.ideasoft.callback') && $r['client_secret'] === 'CSECRET-123');

        // Ne günlük ne denetim izi sır taşır.
        $logged = json_encode([DB::table('api_calls')->get(), DB::table('audit_logs')->get()]);
        $this->assertStringNotContainsString('CSECRET-123', (string) $logged);
        $this->assertStringNotContainsString('TOKEN-12345', (string) $logged);
    }

    /** P0-10: yanlış, boş ya da oturumsuz `state` takas yaptırmaz. */
    #[Test]
    public function a_bad_state_never_exchanges_the_code(): void
    {
        [$user, $connection] = $this->seller();
        Http::fake(['*' => Http::response(['access_token' => 'SALDIRGAN', 'refresh_token' => 'SALDIRGAN', 'expires_in' => 1])]);

        // Yönlendirme de sınanır: 403 alan istek denetleyiciye hiç ulaşmaz.
        foreach ([['SAHTE', 'S-1'], ['', 'S-1'], ['', '']] as [$given, $expected]) {
            $this->returnFromIdeasoft($user, $connection, ['code' => 'KOD', 'state' => $given], sessionState: $expected)
                ->assertRedirect(route('channels.index'));
        }

        Http::assertNothingSent();
        $this->assertArrayNotHasKey('access_token', $this->secrets($connection));
    }

    /** `state` tek kullanımlıktır. */
    #[Test]
    public function the_state_cannot_be_replayed(): void
    {
        [$user, $connection] = $this->seller();
        Http::fake(['*' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->returnFromIdeasoft($user, $connection, ['code' => 'KOD', 'state' => 'S-1']);
        $this->actingAs($user)->get(route('channels.ideasoft.callback', ['code' => 'KOD', 'state' => 'S-1']));

        Http::assertSentCount(1);
    }

    /** Yenileme anahtarı gelmezse hiçbir şey yazılmaz: bağlantı 24 saat sonra ölürdü. */
    #[Test]
    public function a_response_without_a_refresh_token_stores_nothing(): void
    {
        [$user, $connection] = $this->seller();
        Http::fake(['*' => Http::response(['access_token' => 'TOKEN-12345', 'expires_in' => 86400])]);

        $this->returnFromIdeasoft($user, $connection, ['code' => 'KOD', 'state' => 'S-1'])->assertRedirect(route('channels.index'));
        Http::assertSentCount(1);

        $this->assertArrayNotHasKey('access_token', $this->secrets($connection));
    }

    /** Başka kiracının bağlantısı ne başlatılır ne tamamlanır. */
    #[Test]
    public function another_tenants_connection_is_not_reachable(): void
    {
        [, $foreign] = $this->seller();
        $user = User::factory()->create();
        (new CreateTenant)->run(name: 'Öteki', owner: $user);
        Http::fake(['*' => Http::response(['access_token' => 'T', 'refresh_token' => 'R', 'expires_in' => 1])]);

        $this->actingAs($user)->post(route('channels.ideasoft.authorize', $foreign->id))
            ->assertRedirect(route('channels.index'))
            // Kasa da kiracıya kapalıdır; kapının kendisi bu iletiyle ayırt edilir.
            ->assertSessionHas('success', __('Bağlantı bulunamadı.'));
        $this->assertNull(session('ideasoft.oauth.state'));

        $this->returnFromIdeasoft($user, $foreign, ['code' => 'KOD', 'state' => 'S-1']);
        Http::assertNothingSent();
    }

    /** @param array<string, string> $query */
    private function returnFromIdeasoft(User $user, ChannelConnection $connection, array $query, string $sessionState = 'S-1'): TestResponse
    {
        return $this->actingAs($user)
            ->withSession(['ideasoft.oauth.state' => $sessionState, 'ideasoft.oauth.connection' => $connection->id])
            ->get(route('channels.ideasoft.callback', $query));
    }

    /** @return array<string, mixed> */
    private function secrets(ChannelConnection $connection): array
    {
        return TenantContext::runAsSystem(fn (): array => app(CredentialVault::class)->read($connection->fresh()));
    }

    /** @return array{0: User, 1: ChannelConnection} */
    private function seller(): array
    {
        $this->channelType(active: false);
        $user = User::factory()->create();
        $tenant = (new CreateTenant)->run(name: 'IdeaSoft '.uniqid(), owner: $user);

        return [$user, $this->asTenant($tenant, function (): ChannelConnection {
            $connection = ChannelConnection::factory()->create([
                'channel_type_code' => 'ideasoft', 'external_account_id' => 'magazam.myideasoft.com', 'status' => 'pending', 'settings' => [],
            ]);
            app(CredentialVault::class)->store($connection, ['client_id' => 'CID-12345', 'client_secret' => 'CSECRET-123']);

            return $connection;
        })];
    }

    private function channelType(bool $active): void
    {
        $this->asSystem(fn () => ChannelType::query()->updateOrCreate(['code' => 'ideasoft'], [
            'name' => 'IdeaSoft', 'kind' => 'storefront', 'adapter_class' => IdeasoftAdapter::class,
            'rate_limit_profile' => ['requests_per_second' => 50, 'burst_capacity' => 50], 'supports_webhooks' => false, 'is_active' => $active,
        ]));
    }
}
