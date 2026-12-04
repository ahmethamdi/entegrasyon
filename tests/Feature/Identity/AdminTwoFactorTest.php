<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\AdminAuditLog;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\Totp;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Yönetim girişi uçtan uca: `/yonetim/giris` → kurulum → kod → panel.
 */
final class AdminTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'yonetici@34devs.test';

    private const PASSWORD = 'Dogru-Parola-2026';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        config(['entegrasyon.super_admin_emails' => self::ADMIN]);
    }

    #[Test]
    public function guests_are_sent_to_the_admin_login_not_the_seller_login(): void
    {
        $this->get('/yonetim')->assertRedirect('/yonetim/giris');
        $this->get('/yonetim/giris')->assertOk()->assertInertia(fn ($p) => $p->component('Admin/Auth/Login'));
    }

    #[Test]
    public function old_admin_urls_redirect_permanently(): void
    {
        $this->get('/admin')->assertRedirect('/yonetim')->assertStatus(301);
        $this->get('/admin/tenants')->assertRedirect('/yonetim/tenants');
    }

    #[Test]
    public function a_seller_with_the_right_password_is_not_logged_in(): void
    {
        $seller = User::factory()->create(['email' => 'satici@x.test', 'password' => self::PASSWORD]);
        (new CreateTenant)->run(name: 'Mağaza', owner: $seller);

        $this->post('/yonetim/giris', ['email' => 'satici@x.test', 'password' => self::PASSWORD])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => AdminAuditLog::LOGIN_REJECTED, 'email' => 'satici@x.test']);
    }

    #[Test]
    public function a_wrong_password_is_logged_and_rate_limited(): void
    {
        $this->admin();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/yonetim/giris', ['email' => self::ADMIN, 'password' => 'yanlis'])->assertSessionHasErrors('email');
        }

        // Altıncı deneme doğru parolayla bile reddedilir.
        $this->post('/yonetim/giris', ['email' => self::ADMIN, 'password' => self::PASSWORD])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame(5, AdminAuditLog::query()->where('action', AdminAuditLog::LOGIN_FAILED)->count());
    }

    #[Test]
    public function first_login_requires_setup_and_returns_recovery_codes(): void
    {
        $admin = $this->admin();

        $this->post('/yonetim/giris', ['email' => self::ADMIN, 'password' => self::PASSWORD])->assertRedirect('/yonetim/kurulum');

        // Kurulum bitmeden panel açılmaz.
        $this->get('/yonetim')->assertRedirect('/yonetim/kurulum');

        $this->get('/yonetim/kurulum')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Admin/Auth/Setup')
            ->where('qrSvg', fn ($svg): bool => str_contains((string) $svg, '<svg')));

        $secret = (string) session('yonetim.pending_secret');
        $this->post('/yonetim/kurulum', ['code' => '000000'])->assertSessionHasErrors('code');

        $this->post('/yonetim/kurulum', ['code' => Totp::code($secret, Totp::stepAt(time()))])
            ->assertRedirect('/yonetim/kurtarma-kodlari');

        $admin->refresh();
        $this->assertNotNull($admin->two_factor_confirmed_at);
        $this->assertSame($secret, $admin->two_factor_secret);
        // Veritabanında sır düz metin DEĞİL.
        $this->assertStringNotContainsString($secret, (string) $admin->getRawOriginal('two_factor_secret'));
        $this->assertCount(8, $admin->two_factor_recovery_codes);

        $this->get('/yonetim/kurtarma-kodlari')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Admin/Auth/RecoveryCodes')
            ->has('codes', 8));

        $this->get('/yonetim')->assertOk();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => AdminAuditLog::TWO_FACTOR_ENABLED, 'user_id' => $admin->id]);
    }

    #[Test]
    public function an_enabled_admin_must_enter_a_code_and_cannot_reuse_it(): void
    {
        $secret = Totp::generateSecret();
        $admin = $this->admin($secret);

        $this->post('/yonetim/giris', ['email' => self::ADMIN, 'password' => self::PASSWORD])->assertRedirect('/yonetim/dogrula');
        $this->get('/yonetim/tenants')->assertRedirect('/yonetim/dogrula');

        $code = Totp::code($secret, Totp::stepAt(time()));
        $this->post('/yonetim/dogrula', ['code' => '111111'])->assertSessionHasErrors('code');
        // Kod doğrulanınca girişten önce istenen sayfaya döner.
        $this->post('/yonetim/dogrula', ['code' => $code])->assertRedirect('/yonetim/tenants');
        $this->get('/yonetim/tenants')->assertOk();

        // Aynı kod ikinci oturumda kabul edilmez (tekrar kullanım).
        $this->post('/yonetim/cikis')->assertRedirect('/yonetim/giris');
        $this->post('/yonetim/giris', ['email' => self::ADMIN, 'password' => self::PASSWORD]);
        $this->post('/yonetim/dogrula', ['code' => $code])->assertSessionHasErrors('code');

        $this->assertDatabaseHas('admin_audit_logs', ['action' => AdminAuditLog::TWO_FACTOR_PASSED, 'user_id' => $admin->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => AdminAuditLog::LOGOUT, 'user_id' => $admin->id]);
    }

    #[Test]
    public function reuse_is_blocked_even_when_the_cache_returns_text(): void
    {
        // Redis önbelleği sayıyı metin döndürür; testler `array` önbellekle
        // koştuğu için canlıdaki durum burada elle kurulur.
        $secret = Totp::generateSecret();
        $admin = $this->admin($secret);
        $step = Totp::stepAt(time());
        Cache::put('yonetim:totp-step:'.$admin->id, (string) $step, now()->addMinutes(5));

        $this->post('/yonetim/giris', ['email' => self::ADMIN, 'password' => self::PASSWORD]);
        $this->post('/yonetim/dogrula', ['code' => Totp::code($secret, $step)])->assertSessionHasErrors('code');
    }

    #[Test]
    public function a_recovery_code_works_exactly_once(): void
    {
        $admin = $this->admin(Totp::generateSecret());
        $admin->forceFill(['two_factor_recovery_codes' => []])->save();

        // Kurtarma kodunu gerçek kurulum yolundan almak yerine özetini yaz.
        $code = 'ABCDE-12345';
        $admin->forceFill(['two_factor_recovery_codes' => [hash_hmac('sha256', 'ABCDE12345', (string) config('app.key'))]])->save();

        $this->post('/yonetim/giris', ['email' => self::ADMIN, 'password' => self::PASSWORD]);
        $this->post('/yonetim/dogrula', ['recovery_code' => 'abcde 12345'])->assertRedirect('/yonetim');
        $this->assertSame([], $admin->refresh()->two_factor_recovery_codes);

        $this->post('/yonetim/cikis');
        $this->post('/yonetim/giris', ['email' => self::ADMIN, 'password' => self::PASSWORD]);
        $this->post('/yonetim/dogrula', ['recovery_code' => $code])->assertSessionHasErrors('recovery_code');
    }

    #[Test]
    public function the_verification_expires(): void
    {
        $secret = Totp::generateSecret();
        $this->admin($secret);

        $this->post('/yonetim/giris', ['email' => self::ADMIN, 'password' => self::PASSWORD]);
        $this->post('/yonetim/dogrula', ['code' => Totp::code($secret, Totp::stepAt(time()))]);
        $this->get('/yonetim')->assertOk();

        Carbon::setTestNow(now()->addHours(13));
        $this->get('/yonetim')->assertRedirect('/yonetim/dogrula');
        Carbon::setTestNow();
    }

    #[Test]
    public function the_seller_login_does_not_open_admin_screens(): void
    {
        $admin = $this->admin(Totp::generateSecret());
        (new CreateTenant)->run(name: 'Yönetici mağazası', owner: $admin);

        // Satıcı girişinden gelen yönetici de koda takılır.
        $this->post('/login', ['email' => self::ADMIN, 'password' => self::PASSWORD]);
        $this->get('/yonetim')->assertRedirect('/yonetim/dogrula');
    }

    private function admin(?string $secret = null): User
    {
        $user = User::factory()->create(['email' => self::ADMIN, 'password' => self::PASSWORD]);

        if ($secret !== null) {
            $user->forceFill([
                'two_factor_secret' => $secret,
                'two_factor_confirmed_at' => now(),
                'two_factor_recovery_codes' => [],
            ])->save();
        }

        return $user;
    }
}
