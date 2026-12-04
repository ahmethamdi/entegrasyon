<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\AdminAuditLog;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Notifications\VerifyEmailNotification;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Yönetim · kullanıcılar ekranı: süzgeçler, arama, üyelikler ve doğrulama
 * postasının yeniden gönderimi.
 */
final class AdminUsersTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'kullanici-yonetim@34devs.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        config(['entegrasyon.super_admin_emails' => self::ADMIN]);
    }

    #[Test]
    public function sellers_cannot_open_it(): void
    {
        $this->actingAs(User::factory()->create())->get('/yonetim/users')->assertForbidden();
    }

    #[Test]
    public function filters_count_and_list_the_right_accounts(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN, 'last_login_at' => now()]);

        $active = User::factory()->create(['email' => 'aktif@x.test', 'last_login_at' => now()->subDay()]);
        (new CreateTenant)->run(name: 'Aktif Mağaza', owner: $active);

        User::factory()->unverified()->create(['email' => 'dogrulamamis@x.test', 'last_login_at' => null]);
        User::factory()->create(['email' => 'eski@x.test', 'last_login_at' => now()->subDays(45)]);

        // Toplam 4: yönetici, aktif, doğrulamamış, eski.
        $this->actingAsSuperAdmin($admin)->get('/yonetim/users')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Admin/Users')
            ->where('counts.all', 4)
            ->where('counts.unverified', 1)
            ->where('counts.never', 1)
            ->where('counts.inactive', 1)
            ->where('counts.no_tenant', 3)
            ->where('users.data', fn ($rows): bool => collect($rows)->contains(fn ($u) => $u['email'] === 'aktif@x.test'
                && $u['tenants'][0]['name'] === 'Aktif Mağaza'
                && $u['tenants'][0]['role'] === 'owner')));

        $this->actingAsSuperAdmin($admin)->get('/yonetim/users?filter=inactive')->assertInertia(fn ($p) => $p
            ->has('users.data', 1)
            ->where('users.data.0.email', 'eski@x.test'));

        $this->actingAsSuperAdmin($admin)->get('/yonetim/users?filter=unverified')->assertInertia(fn ($p) => $p
            ->has('users.data', 1)
            ->where('users.data.0.verified', false));
    }

    #[Test]
    public function search_narrows_the_list_and_the_counts(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN]);
        User::factory()->create(['email' => 'konfor@hali.test', 'name' => 'Konfor Halı']);
        User::factory()->create(['email' => 'baska@x.test']);

        $this->actingAsSuperAdmin($admin)->get('/yonetim/users?q=KONFOR')->assertInertia(fn ($p) => $p
            ->where('counts.all', 1)
            ->has('users.data', 1)
            ->where('users.data.0.email', 'konfor@hali.test'));
    }

    #[Test]
    public function an_unknown_filter_falls_back_to_all(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN]);

        $this->actingAsSuperAdmin($admin)->get('/yonetim/users?filter=drop-table')->assertOk()->assertInertia(fn ($p) => $p
            ->where('filter', 'all'));
    }

    #[Test]
    public function the_verification_mail_is_resent_once_per_ten_minutes_and_logged(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['email' => self::ADMIN]);
        $user = User::factory()->unverified()->create(['email' => 'bekleyen@x.test']);

        $this->actingAsSuperAdmin($admin)->post("/yonetim/users/{$user->id}/verification")->assertSessionHas('success');
        $this->actingAsSuperAdmin($admin)->post("/yonetim/users/{$user->id}/verification")->assertSessionHasErrors('verification');

        Notification::assertSentToTimes($user, VerifyEmailNotification::class, 1);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'user.verification_resent', 'user_id' => $admin->id]);
    }

    #[Test]
    public function a_verified_account_gets_no_mail(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['email' => self::ADMIN]);
        $user = User::factory()->create(['email' => 'tamam@x.test']);

        $this->actingAsSuperAdmin($admin)->post("/yonetim/users/{$user->id}/verification")->assertSessionHasErrors('verification');

        Notification::assertNothingSent();
        $this->assertSame(0, AdminAuditLog::query()->count());
    }

    #[Test]
    public function sellers_cannot_trigger_the_mail(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();

        $this->actingAs(User::factory()->create())->post("/yonetim/users/{$user->id}/verification")->assertForbidden();
        Notification::assertNothingSent();
    }
}
