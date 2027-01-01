<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Domain\Channels\Exceptions\BlockedDestinationException;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Enums\TenantRole;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\DemoAccount;
use App\Domain\Messaging\Support\OutboxRelay;
use App\Support\Logging\PayloadRedactor;
use App\Support\Observability\DispatchAlerts;
use App\Support\Privacy\SealedJson;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\ChannelTypeSeeder;
use Database\Seeders\PlanSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * S12 · `/demo` — herkese açık, salt okunur, dışarı istek atmayan demo.
 *
 * Her kural AYRI sınanır: biri kaçarsa (ör. demo kullanıcısının rolü bir
 * gün `admin` olursa) diğeri yine tutmalı.
 */
final class DemoAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ChannelTypeSeeder::class);
        (new PlanSeeder)->run();
        DemoAccount::forget();
    }

    #[Test]
    public function install_builds_a_read_only_tenant_with_sample_data_and_no_personal_data(): void
    {
        $this->artisan('demo:install')->assertSuccessful();

        $tenant = Tenant::query()->where('is_demo', true)->sole();
        $roles = DB::table('tenant_users')->where('tenant_id', $tenant->id)->pluck('role')->all();

        // 13 Kas 2026: demo kullanıcısı SAHİP — ziyaretçi bütün menüyü
        // görür; yazma rolden bağımsız kapalı (aşağıdaki testler), uyarı
        // postası demo adresine gitmez (the_demo_owner_gets_no_alert_mail).
        // Tek sahip (demo hesabı); örnek ekip üyeleri sahip değildir.
        sort($roles);
        $this->assertSame([TenantRole::ADMIN->value, TenantRole::OWNER->value, TenantRole::WAREHOUSE->value], $roles);

        $connections = DB::table('channel_connections')->where('tenant_id', $tenant->id)->get();
        $this->assertCount(3, $connections);
        // Bağlantı `inactive` kalır: yazma izinleri ekranda açık görünse de
        // hiçbir iş kanala gitmez (a_demo_connection_never_reaches_the_network).
        foreach ($connections as $c) {
            $this->assertSame('inactive', $c->status);
        }

        $this->assertSame(12, DB::table('orders')->where('tenant_id', $tenant->id)->count());

        // Modüller dolu görünür: kargo, e-fatura, soru, iade.
        $this->assertSame(2, DB::table('carrier_accounts')->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, DB::table('invoice_accounts')->where('tenant_id', $tenant->id)->count());
        $this->assertSame(3, DB::table('channel_questions')->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, DB::table('return_requests')->where('tenant_id', $tenant->id)->count());
        // Kargo takibi dışarı çıkmasın: hiçbir gönderi takip listesine girmez.
        $this->assertSame(0, DB::table('carrier_shipments')->where('tenant_id', $tenant->id)->whereNotNull('confirmed_at')->count());
        // Alıcı bilgisi şifreli saklanır; açınca boş olmalı.
        foreach (DB::table('orders')->where('tenant_id', $tenant->id)->pluck('customer_ref') as $sealed) {
            $this->assertSame([], SealedJson::open($sealed) ?? []);
        }

        // Kuyrukta bekleyen iş YOK: yalnız "gönderilemeyenler" örneği (dead).
        $this->assertSame(0, DB::table('sync_operations')->where('tenant_id', $tenant->id)->where('status', '!=', 'dead')->count());
    }

    #[Test]
    public function fresh_install_replaces_the_tenant_and_keeps_a_single_demo(): void
    {
        $this->artisan('demo:install')->assertSuccessful();
        $first = Tenant::query()->where('is_demo', true)->value('id');

        $this->artisan('demo:install')->expectsOutputToContain('Zaten var');
        $this->artisan('demo:install --fresh')->assertSuccessful();

        $this->assertSame(1, Tenant::query()->where('is_demo', true)->count());
        $this->assertNotSame($first, Tenant::query()->where('is_demo', true)->value('id'));
        $this->assertSame(1, User::query()->where('email', DemoAccount::EMAIL)->count());
    }

    #[Test]
    public function demo_link_logs_in_and_opens_the_panel_with_the_demo_banner(): void
    {
        $this->artisan('demo:install')->assertSuccessful();

        $this->get('/demo')->assertRedirect('/panel');
        $this->assertAuthenticatedAs(DemoAccount::user());

        $this->get('/panel')->assertOk()->assertInertia(fn ($page) => $page->where('demo', true));
    }

    /** Oturumu açık gerçek kullanıcı demoya atılmaz. */
    #[Test]
    public function a_signed_in_seller_is_not_switched_to_the_demo(): void
    {
        $this->artisan('demo:install')->assertSuccessful();
        $seller = User::factory()->create();
        (new CreateTenant)->run(name: 'Gerçek', owner: $seller);

        $this->actingAs($seller)->get('/demo')->assertRedirect('/panel');
        $this->assertAuthenticatedAs($seller);
    }

    #[Test]
    public function demo_link_is_404_when_not_installed_or_disabled(): void
    {
        $this->get('/demo')->assertNotFound();

        $this->artisan('demo:install')->assertSuccessful();
        config(['entegrasyon.demo.enabled' => false]);

        $this->get('/demo')->assertNotFound();
        $this->assertGuest();
    }

    /**
     * ⚠️ ROLDEN BAĞIMSIZ: demo üyesinin rolü bir gün sahip olsa bile demo
     * kiracısında yazma geçmez.
     */
    #[Test]
    public function nothing_can_be_written_in_the_demo_tenant_whatever_the_role(): void
    {
        $this->artisan('demo:install')->assertSuccessful();
        $tenant = Tenant::query()->where('is_demo', true)->sole();
        DB::table('tenant_users')->where('tenant_id', $tenant->id)->update(['role' => TenantRole::OWNER->value]);

        $this->actingAs(DemoAccount::user())
            ->post('/settings/team/invitations', ['email' => 'birisi@example.com', 'role' => TenantRole::VIEWER->value])
            ->assertForbidden();

        $this->assertSame(0, DB::table('tenant_invitations')->where('tenant_id', $tenant->id)->count());
    }

    /** Aynı istek gerçek bir kiracıda geçer — kapı yalnız demoyu tutar. */
    #[Test]
    public function the_same_write_passes_in_a_normal_tenant(): void
    {
        DB::table('plans')->delete();   // kullanıcı sınırı bu testin konusu değil
        $owner = User::factory()->create();
        $tenant = (new CreateTenant)->run(name: 'Gerçek', owner: $owner);
        Notification::fake();

        $this->actingAs($owner)
            ->post('/settings/team/invitations', ['email' => 'birisi@example.com', 'role' => TenantRole::VIEWER->value])
            ->assertRedirect();

        $this->assertSame(1, DB::table('tenant_invitations')->where('tenant_id', $tenant->id)->count());
    }

    #[Test]
    public function relaying_the_demo_outbox_opens_no_channel_operations(): void
    {
        // 13 Kas 2026 canlı demo: kurulumun stok hareketleri outbox'tan
        // işlenince her ilana bir stok gönderimi açılıyor, hepsi "Bağlantı
        // sorunu" ile ölüyordu → "Kanala gönderilemeyenler" 2 yerine 29.
        // Testte relay hiç koşmadığı için görünmüyordu.
        $this->artisan('demo:install')->assertSuccessful();
        $tenant = Tenant::query()->where('is_demo', true)->sole();
        $before = DB::table('sync_operations')->where('tenant_id', $tenant->id)->count();

        $this->asSystem(fn () => app(OutboxRelay::class)->run(1000));

        $this->assertSame($before, DB::table('sync_operations')->where('tenant_id', $tenant->id)->count());
    }

    #[Test]
    public function catalog_modules_are_filled_but_schedulers_skip_the_demo(): void
    {
        $this->artisan('demo:install')->assertSuccessful();
        $tenant = Tenant::query()->where('is_demo', true)->sole();
        $t = fn (string $table) => DB::table($table)->where('tenant_id', $tenant->id);

        $this->assertSame(3, $t('price_campaigns')->count());
        $this->assertSame(1, $t('supplier_sources')->count());
        $this->assertSame(3, $t('supplier_sync_runs')->count());
        $this->assertSame(2, $t('listings')->where('lifecycle_status', 'pending_approval')->count());
        $this->assertSame(1, $t('reconciliation_items')->where('status', 'PRICE_CONFLICT')->whereNull('resolved_at')->count());
        $this->assertGreaterThan(0, $t('order_charges')->count());

        // Vakti gelmiş gibi yap: zamanlayıcılar yine de demoya dokunmaz.
        $t('supplier_sources')->update(['next_run_at' => now()->subMinute()]);
        $t('price_campaigns')->whereNull('start_pushed_at')->update(['starts_at' => now()->subMinute()]);

        $this->artisan('suppliers:sync')->assertSuccessful();
        $this->artisan('campaigns:tick')->assertSuccessful();

        $this->assertSame(3, $t('supplier_sync_runs')->count());
        $this->assertSame(1, $t('price_campaigns')->whereNull('start_pushed_at')->count());
        $this->assertSame(0, $t('sync_operations')->where('status', '!=', 'dead')->count());
    }

    #[Test]
    public function a_demo_connection_never_reaches_the_network(): void
    {
        $this->artisan('demo:install')->assertSuccessful();
        Http::fake();

        $tenant = Tenant::query()->where('is_demo', true)->sole();
        $connection = TenantContext::runFor($tenant->id, fn () => ChannelConnection::query()->firstOrFail());

        $client = new ChannelHttpClient(
            connection: $connection,
            vault: app(CredentialVault::class),
            redactor: app(PayloadRedactor::class),
        );

        try {
            $client->get('https://api.example.com/x');
            $this->fail('Demo bağlantısı dışarı istek attı.');
        } catch (BlockedDestinationException) {
            // beklenen
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_demo_address_gets_no_mail(): void
    {
        $this->artisan('demo:install')->assertSuccessful();
        Notification::fake();

        $demo = DemoAccount::user();
        $demo->sendPasswordResetNotification('x');
        $demo->sendEmailVerificationNotification();

        Notification::assertNothingSent();
    }

    #[Test]
    public function the_demo_owner_gets_no_alert_mail(): void
    {
        $this->artisan('demo:install')->assertSuccessful();
        $tenant = Tenant::query()->where('is_demo', true)->sole();

        $method = new ReflectionMethod(DispatchAlerts::class, 'tenantOwnerEmails');

        $this->assertSame([], $method->invoke(app(DispatchAlerts::class), $tenant->id));
    }

    /** Site "Demo paneli gör" der — ama yalnız demo kuruluysa (bağlantı 404 vermesin). */
    #[Test]
    public function the_site_links_to_the_demo_only_when_it_exists(): void
    {
        $this->get('/fiyatlar')->assertOk()->assertDontSee('Demo paneli gör');

        // Önbellek "demo yok" ile ısınmışken kurulum onu temizlemeli.
        $this->artisan('demo:install')->assertSuccessful();

        $this->get('/fiyatlar')->assertSee('Demo paneli gör')->assertSee('href="'.route('demo').'"', false);
    }

    #[Test]
    public function the_demo_is_rebuilt_every_night(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'demo:install --fresh'));

        $this->assertNotNull($event, '`demo:install --fresh` zamanlanmamış — demo verisi eskir.');
        $this->assertSame('30 4 * * *', $event->expression);
    }
}
