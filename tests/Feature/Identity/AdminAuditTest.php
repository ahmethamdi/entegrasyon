<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\AdminAuditLog;
use App\Domain\Identity\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Yönetim · denetim kaydı: iki defter, olay süzgeci; plan atama ve plan
 * oluşturma yönetim defterine düşer.
 */
final class AdminAuditTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'denetim-yonetim@34devs.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        config(['entegrasyon.super_admin_emails' => self::ADMIN]);
    }

    #[Test]
    public function sellers_cannot_open_it(): void
    {
        $this->actingAs(User::factory()->create())->get('/yonetim/denetim')->assertForbidden();
    }

    #[Test]
    public function admin_money_actions_are_recorded_and_listed(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN]);
        $tenant = (new CreateTenant)->run(name: 'Denetlenen', owner: User::factory()->create());

        $this->actingAsSuperAdmin($admin)->post("/yonetim/tenants/{$tenant->id}/plan", ['plan_code' => 'starter'])->assertSessionHasNoErrors();
        $this->actingAsSuperAdmin($admin)->post('/yonetim/plans', ['name' => 'Özel', 'price_monthly' => 250, 'currency' => 'TRY'])->assertSessionHasNoErrors();

        $assigned = AdminAuditLog::query()->where('action', AdminAuditLog::PLAN_ASSIGNED)->sole();
        $this->assertSame(self::ADMIN, $assigned->email);
        $this->assertSame($tenant->id, $assigned->meta['tenant_id']);
        $this->assertSame('starter', $assigned->meta['plan']);
        $this->assertSame(1, AdminAuditLog::query()->where('action', AdminAuditLog::PLAN_CREATED)->count());

        $this->actingAsSuperAdmin($admin)->get('/yonetim/denetim?action=tenant.plan_assigned')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Admin/Audit')
            ->where('book', 'admin')
            ->where('actions', fn ($a): bool => ($a['tenant.plan_assigned'] ?? 0) === 1)
            ->where('entries.total', 1)
            ->where('entries.data.0.who', self::ADMIN)
            ->where('entries.data.0.detail', fn (string $d): bool => str_contains($d, 'Denetlenen')));

        // Firma defteri: kiracının kendi kaydı (plan atandı, firma açıldı …).
        $this->actingAsSuperAdmin($admin)->get('/yonetim/denetim?book=tenant&q=denetlenen')->assertOk()->assertInertia(fn ($p) => $p
            ->where('book', 'tenant')
            ->where('entries.total', fn (int $n): bool => $n >= 1)
            ->where('entries.data.0.tenant', 'Denetlenen'));
    }
}
