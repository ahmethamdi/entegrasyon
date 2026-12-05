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
use App\Http\Controllers\PeaksiteInstallController;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Peaksite'tan BAŞLAYAN kurulum — "Peaksite Pazaryeri" uygulaması
 * 34Pazar'a yönlenir; mağaza bağlanır, hesap ortaklık indirimi alır.
 */
final class PeaksiteInstallFlowTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'peaksite-istemci-sirri';

    private const SHOP = 'lavanta.peaksite.io';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.peaksite.client_id', 'pk-istemci');
        config()->set('services.peaksite.client_secret', self::SECRET);
        config()->set('services.peaksite.webhook_secret', 'webhook-sirri');
        config()->set('services.peaksite.domains', ['peaksite.io']);
        config()->set('services.peaksite.discount_percent', 20);

        $this->peaksiteType(active: true);
    }

    // ═════════════════════════════════════════════════════ açılış

    #[Test]
    public function a_signed_launch_goes_straight_to_oauth(): void
    {
        $response = $this->get($this->signedUrl('/peaksite', $this->launchQuery()));

        $target = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://'.self::SHOP.'/admin/oauth/authorize?', $target);

        parse_str((string) parse_url($target, PHP_URL_QUERY), $params);
        $this->assertSame(route('peaksite.install.callback'), $params['redirect_uri']);
        $this->assertSame('pk-istemci', $params['client_id']);
        $this->assertSame(session('peaksite.install.state'), $params['state']);
    }

    /** `id_token` imzadan SONRA eklenir — imzaya katılmaz ama açılışı bozmaz. */
    #[Test]
    public function the_id_token_is_not_part_of_the_signature(): void
    {
        $url = $this->signedUrl('/peaksite', $this->launchQuery()).'&id_token=eyJ.sahte.jwt';

        $this->get($url)->assertRedirect();
        $this->assertNotNull(session('peaksite.install.state'));
    }

    #[Test]
    public function an_unsigned_stale_or_foreign_launch_is_refused(): void
    {
        $this->get('/peaksite?shop='.self::SHOP)->assertStatus(400);
        $this->get($this->signedUrl('/peaksite', $this->launchQuery(), secret: 'baska-sir'))->assertStatus(400);
        $this->get($this->signedUrl('/peaksite', $this->launchQuery(timestamp: time() - 600)))->assertStatus(400);
        $this->get($this->signedUrl('/peaksite', $this->launchQuery(shop: 'lavanta.peaksite.io.saldirgan.example')))->assertStatus(400);

        $this->assertNull(session('peaksite.install.state'));
    }

    #[Test]
    public function launch_is_unavailable_while_peaksite_is_closed_or_unconfigured(): void
    {
        $this->peaksiteType(active: false);
        $this->get($this->signedUrl('/peaksite', $this->launchQuery()))->assertStatus(503);

        $this->peaksiteType(active: true);
        config()->set('services.peaksite.client_secret', null);
        $this->get('/peaksite?shop='.self::SHOP)->assertStatus(503);
    }

    // ═════════════════════════════════════════════════════ dönüş + kayıt

    #[Test]
    public function a_new_merchant_lands_on_a_prefilled_register_page_with_the_discount(): void
    {
        $this->fakePeaksite();

        $this->launch();
        $this->returnFromPeaksite()->assertRedirect(route('register'));

        $page = $this->get('/register')->assertOk()->viewData('page');

        $this->assertSame(
            ['shop' => self::SHOP, 'name' => 'Lavanta Atölye', 'email' => 'iletisim@lavanta.example', 'discountPercent' => 20],
            $page['props']['peaksiteInstall'],
        );
        $this->assertStringNotContainsString('pk-erisim-1', json_encode($page));
    }

    /**
     * Dönüşteki `shop` VİTRİN adresidir (özel alan adı olabilir). Anahtar
     * isteği ona değil, açılışta doğrulanan `{slug}.peaksite.io`'ya gider.
     */
    #[Test]
    public function the_token_request_goes_to_the_launch_shop_not_the_storefront_host(): void
    {
        $this->fakePeaksite();

        $this->launch();
        $this->returnFromPeaksite(callbackShop: 'www.lavanta-marka.example')->assertRedirect(route('register'));

        Http::assertSent(fn (Request $r) => $r->url() === 'https://'.self::SHOP.'/admin/oauth/access_token'
            && $r['client_secret'] === self::SECRET && $r['code'] === 'kod-1');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'lavanta-marka.example'));
    }

    #[Test]
    public function registering_completes_the_connection_and_records_the_referral(): void
    {
        $this->fakePeaksite();

        $this->launch();
        $this->returnFromPeaksite();

        $this->post('/register', $this->shieldedForm('register', $this->registration('iletisim@lavanta.example')))
            ->assertRedirect(route('peaksite.install.finish'));

        $user = User::query()->where('email', 'iletisim@lavanta.example')->firstOrFail();
        // Peaksite e-postayı doğrulamaz → doğrulanmış SAYILMAZ.
        $this->assertFalse($user->hasVerifiedEmail());
        $user->markEmailAsVerified();

        $this->actingAs($user)->get(route('peaksite.install.finish'))
            ->assertRedirect(route('channels.index'))
            ->assertSessionHas('success', fn (string $m) => str_contains($m, '%20'));

        $connection = $this->connectionOf($user);
        $this->assertSame('active', $connection->status);
        $this->assertSame('Lavanta Atölye', $connection->label);
        $this->assertSame('gid://peaksite/Location/7', $connection->settings[PeaksiteAdapter::LOCATION_KEY]);
        $this->assertSame('www.lavanta-marka.example', $connection->settings[PeaksiteAdapter::STOREFRONT_HOST_KEY]);
        $this->assertSame('pk-erisim-1', $this->secretsOf($connection)['access_token']);
        $this->assertTrue($connection->settings['webhooks']['registered']);

        Http::assertSent(fn (Request $r) => str_contains((string) ($r->data()['query'] ?? ''), 'WebhookCreate')
            && $r['variables']['topic'] === 'app/uninstalled'
            && $r['variables']['sub']['callbackUrl'] === route('webhooks.receive', ['connectionId' => $connection->id])
            && $r->header('X-Peaksite-Access-Token')[0] === 'pk-erisim-1');

        $tenant = $this->tenantOf($user);
        $this->assertSame('peaksite', $tenant->referral_partner);
        $this->assertNotNull($tenant->referred_at);
        $this->assertNull(session(PeaksiteInstallController::SESSION_PENDING));
    }

    #[Test]
    public function a_signed_in_merchant_is_connected_directly(): void
    {
        $this->fakePeaksite();
        [$user] = $this->tenantUser();

        $this->actingAs($user);
        $this->launch();
        $this->returnFromPeaksite()->assertRedirect(route('peaksite.install.finish'));
        $this->get(route('peaksite.install.finish'))->assertRedirect(route('channels.index'));

        $this->assertSame('active', $this->connectionOf($user)->status);
        $this->assertSame('peaksite', $this->tenantOf($user)->referral_partner);
    }

    /** Bağlı mağaza uygulamayı her açtığında OAuth onayına GÖNDERİLMEZ. */
    #[Test]
    public function an_already_connected_shop_skips_oauth(): void
    {
        $this->fakePeaksite();
        [$user] = $this->tenantUser();

        $this->actingAs($user);
        $this->launch();
        $this->returnFromPeaksite();
        $this->get(route('peaksite.install.finish'));

        $this->get($this->signedUrl('/peaksite', $this->launchQuery()))->assertRedirect(route('channels.index'));

        // Oturumsuz tarayıcı: giriş sayfası.
        auth()->logout();
        session()->flush();
        $this->get($this->signedUrl('/peaksite', $this->launchQuery()))->assertRedirect(route('login'));
    }

    #[Test]
    public function a_denied_or_forged_callback_is_refused(): void
    {
        $this->fakePeaksite();

        $this->launch();
        $this->get('/peaksite/auth/callback?error=access_denied&state='.session('peaksite.install.state'))
            ->assertRedirect(route('login'));

        $this->launch();
        $this->returnFromPeaksite(state: 'sahte')->assertRedirect(route('login'));

        $this->launch();
        $this->returnFromPeaksite(secret: 'baska-sir')->assertRedirect(route('login'));

        $this->launch();
        $this->returnFromPeaksite(timestamp: time() - 600)->assertRedirect(route('login'));

        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/admin/oauth/access_token'));
        $this->assertNull(session(PeaksiteInstallController::SESSION_PENDING));
    }

    /** Callback, açılış olmadan (oturumda mağaza yokken) kabul edilmez. */
    #[Test]
    public function a_callback_without_a_launch_is_refused(): void
    {
        $this->fakePeaksite();

        $query = ['code' => 'kod-1', 'shop' => self::SHOP, 'state' => 'x', 'timestamp' => (string) time()];
        $this->get($this->signedUrl('/peaksite/auth/callback', $query))->assertRedirect(route('login'));

        Http::assertNothingSent();
    }

    #[Test]
    public function a_shop_owned_by_another_tenant_is_not_taken_over(): void
    {
        $this->fakePeaksite();

        [, $owner] = $this->tenantUser();
        $this->asTenant($owner, fn () => ChannelConnection::factory()->create([
            'channel_type_code' => 'peaksite',
            'external_account_id' => self::SHOP,
            'status' => 'inactive',
        ]));

        [$intruder] = $this->tenantUser();
        $this->actingAs($intruder);
        $this->launch();
        $this->returnFromPeaksite();

        $this->get(route('peaksite.install.finish'))->assertRedirect(route('channels.index'));

        $this->assertNull($this->connectionOf($intruder, orFail: false));
        $this->assertNull($this->tenantOf($intruder)->referral_partner, 'Kurulum tamamlanmadan indirim işaretlenmez.');
    }

    // ═════════════════════════════════════════════════════ yardımcılar

    private function launch(): void
    {
        $this->get($this->signedUrl('/peaksite', $this->launchQuery()))->assertRedirect();
    }

    private function returnFromPeaksite(
        string $state = '',
        string $secret = self::SECRET,
        string $callbackShop = 'www.lavanta-marka.example',
        ?int $timestamp = null,
    ): TestResponse {
        $query = [
            'code' => 'kod-1',
            'shop' => $callbackShop,
            'state' => $state !== '' ? $state : (string) session('peaksite.install.state'),
            'timestamp' => (string) ($timestamp ?? time()),
        ];

        return $this->get($this->signedUrl('/peaksite/auth/callback', $query, $secret));
    }

    /** @return array<string, string> */
    private function launchQuery(string $shop = self::SHOP, ?int $timestamp = null): array
    {
        return ['shop' => $shop, 'timestamp' => (string) ($timestamp ?? time())];
    }

    /**
     * Peaksite'ın imzası (`OAuthService::sign`): ada göre sıralı, RFC 3986
     * sorgu dizesi, istemci sırrıyla HMAC-SHA256 (hex).
     *
     * @param  array<string, string>  $query
     */
    private function signedUrl(string $path, array $query, string $secret = self::SECRET): string
    {
        ksort($query);
        $query['hmac'] = hash_hmac('sha256', http_build_query($query, '', '&', PHP_QUERY_RFC3986), $secret);

        return $path.'?'.http_build_query($query);
    }

    /** @return array<string, string> */
    private function registration(string $email): array
    {
        return [
            'name' => 'Nur Yılmaz',
            'email' => $email,
            'company' => 'Lavanta Atölye',
            'password' => 'Guclu-Parola-2026!',
            'password_confirmation' => 'Guclu-Parola-2026!',
        ];
    }

    private function fakePeaksite(): void
    {
        Http::fake([
            self::SHOP.'/admin/oauth/access_token' => Http::response(['access_token' => 'pk-erisim-1', 'scope' => 'read_products,write_inventory']),
            self::SHOP.'/admin/api/2027-01/graphql' => function (Request $r) {
                $q = (string) $r['query'];

                return Http::response(['data' => match (true) {
                    str_contains($q, 'shop { name email }') => ['shop' => ['name' => 'Lavanta Atölye', 'email' => 'Iletisim@Lavanta.example']],
                    str_contains($q, 'ShopHealth') => ['shop' => [
                        'id' => 'gid://peaksite/Shop/3', 'name' => 'Lavanta Atölye',
                        'url' => 'https://www.lavanta-marka.example', 'peaksiteDomain' => self::SHOP,
                    ]],
                    str_contains($q, 'Locations') => ['locations' => ['edges' => [
                        ['node' => ['id' => 'gid://peaksite/Location/6', 'name' => 'Eski depo', 'isActive' => false, 'isDefault' => false]],
                        ['node' => ['id' => 'gid://peaksite/Location/7', 'name' => 'Ana depo', 'isActive' => true, 'isDefault' => true]],
                        ['node' => ['id' => 'gid://peaksite/Location/8', 'name' => 'Mağaza', 'isActive' => true, 'isDefault' => false]],
                    ]]],
                    str_contains($q, 'WebhookCreate') => ['webhookSubscriptionCreate' => [
                        'webhookSubscription' => ['id' => 'gid://peaksite/WebhookSubscription/1'],
                        'userErrors' => [],
                    ]],
                    default => [],
                }]);
            },
        ]);
    }

    private function peaksiteType(bool $active): void
    {
        $this->asSystem(fn () => ChannelType::query()->updateOrCreate(['code' => 'peaksite'], [
            'name' => 'Peaksite',
            'kind' => 'storefront',
            'adapter_class' => PeaksiteAdapter::class,
            'supports_webhooks' => true,
            'is_active' => $active,
        ]));
    }

    /** @return array{0: User, 1: Tenant} */
    private function tenantUser(): array
    {
        $user = User::factory()->create();
        $tenant = (new CreateTenant)->run(name: 'Kiracı '.uniqid(), owner: $user);

        return [$user, $tenant];
    }

    private function tenantOf(User $user): Tenant
    {
        return TenantContext::runAsSystem(fn () => $user->tenants()->firstOrFail()->fresh());
    }

    private function connectionOf(User $user, bool $orFail = true): ?ChannelConnection
    {
        $tenantId = $this->tenantOf($user)->id;

        return TenantContext::runAsSystem(function () use ($tenantId, $orFail) {
            $query = ChannelConnection::query()->where('tenant_id', $tenantId)->where('external_account_id', self::SHOP);

            return $orFail ? $query->firstOrFail() : $query->first();
        });
    }

    /** @return array<string, mixed> */
    private function secretsOf(ChannelConnection $connection): array
    {
        return TenantContext::runAsSystem(fn () => app(CredentialVault::class)->read($connection));
    }
}
