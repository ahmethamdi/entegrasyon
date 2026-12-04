<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Yönetim · siparişler ve faturalar: bütün kiracılar, demo varsayılan
 * hariç, iptal ciroya girmez, para birimleri toplanmaz.
 */
final class AdminOrdersTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'siparis-yonetim@34devs.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        config(['entegrasyon.super_admin_emails' => self::ADMIN]);

        $this->asSystem(fn () => ChannelType::query()->firstOrCreate(
            ['code' => 'woocommerce'],
            [
                'name' => 'WooCommerce',
                'kind' => 'storefront',
                'adapter_class' => 'App\\Domain\\Channels\\Adapters\\WooCommerceAdapter',
                'is_active' => true,
            ],
        ));
    }

    #[Test]
    public function sellers_cannot_open_it(): void
    {
        $this->actingAs(User::factory()->create())->get('/yonetim/siparisler')->assertForbidden();
    }

    #[Test]
    public function summary_excludes_demo_and_cancelled_and_keeps_currencies_apart(): void
    {
        [$seller, $conn] = $this->tenant('Gerçek Satıcı');
        [$demo, $demoConn] = $this->tenant('Örnek Mağaza', demo: true);

        $this->order($seller, $conn, 100.50, 'TRY', 'awaiting_shipment', now()->subDays(2));
        $this->order($seller, $conn, 40, 'EUR', 'shipped', now()->subDays(10));
        $this->order($seller, $conn, 999, 'TRY', 'cancelled', now()->subDay());
        // 30 günden eski: özete girmez, toplamda görünür.
        $this->order($seller, $conn, 500, 'TRY', 'delivered', now()->subDays(60));
        $this->order($demo, $demoConn, 7777, 'TRY', 'shipped', now()->subDay());

        $admin = User::factory()->create(['email' => self::ADMIN]);

        $this->actingAsSuperAdmin($admin)->get('/yonetim/siparisler')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Admin/Orders')
            ->where('withDemo', false)
            ->where('summary.orders30', 2)
            ->where('summary.orders7', 1)
            ->where('summary.cancelled30', 1)
            ->where('summary.revenue30', ['TRY' => 100.5, 'EUR' => 40])
            ->where('summary.sellingTenants30', 1)
            ->has('rows', 1)
            ->where('rows.0.name', 'Gerçek Satıcı')
            ->where('rows.0.total', 4)
            ->where('rows.0.last30', 2)
            ->where('rows.0.awaiting', 1)
            ->has('recent', 4));

        $this->actingAsSuperAdmin($admin)->get('/yonetim/siparisler?demo=1')->assertOk()->assertInertia(fn ($p) => $p
            ->where('summary.orders30', 3)
            ->where('summary.revenue30.TRY', 7877.5)
            ->has('rows', 2)
            ->where('rows.1.name', 'Örnek Mağaza'));
    }

    #[Test]
    public function failed_and_stuck_invoices_are_listed(): void
    {
        [$seller, $conn] = $this->tenant('Faturalı');

        $ok = $this->order($seller, $conn, 10, 'TRY', 'shipped', now());
        $bad = $this->order($seller, $conn, 20, 'TRY', 'shipped', now());
        $stuck = $this->order($seller, $conn, 30, 'TRY', 'shipped', now());
        $fresh = $this->order($seller, $conn, 40, 'TRY', 'shipped', now());

        $this->invoice($seller, $ok, 'issued');
        $this->invoice($seller, $bad, 'failed', 'VKN geçersiz');
        $this->invoice($seller, $stuck, 'pending', updatedAt: now()->subHours(2));
        // Yeni sıraya girmiş fatura takılı sayılmaz.
        $this->invoice($seller, $fresh, 'pending');

        $this->actingAsSuperAdmin(User::factory()->create(['email' => self::ADMIN]))
            ->get('/yonetim/siparisler')->assertOk()->assertInertia(fn ($p) => $p
            ->where('summary.invoicesIssued30', 1)
            ->where('summary.invoicesFailed', 1)
            ->where('summary.invoicesStuck', 1)
            ->has('failedInvoices', 2)
            ->where('failedInvoices', fn ($rows): bool => collect($rows)->contains(fn ($r) => $r['status'] === 'failed' && $r['error'] === 'VKN geçersiz'))
            ->where('rows.0.invoicesIssued', 1)
            ->where('rows.0.invoicesFailed', 1)
            ->where('recent', fn ($rows): bool => collect($rows)->firstWhere('id', $ok)['invoice'] === 'issued'));
    }

    // ───────────────────────────────────────────────────────── yardımcılar

    /** @return array{0: Tenant, 1: string} */
    private function tenant(string $name, bool $demo = false): array
    {
        $tenant = (new CreateTenant)->run(name: $name, owner: User::factory()->create());
        if ($demo) {
            $this->asSystem(fn () => DB::table('tenants')->where('id', $tenant->id)->update(['is_demo' => true]));
        }

        $connection = $this->asTenant($tenant, fn () => ChannelConnection::factory()->create()->id);

        return [$tenant, $connection];
    }

    private function order(Tenant $tenant, string $connection, float $total, string $currency, string $state, mixed $placedAt): string
    {
        $id = (string) Str::uuid7();
        DB::table('orders')->insert([
            'id' => $id,
            'tenant_id' => $tenant->id,
            'channel_connection_id' => $connection,
            'external_id' => (string) random_int(10000, 99999),
            'status' => $state,
            'state' => $state,
            'currency' => $currency,
            'subtotal' => $total,
            'shipping_total' => 0,
            'tax_total' => 0,
            'grand_total' => $total,
            'placed_at' => $placedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function invoice(Tenant $tenant, string $order, string $status, ?string $error = null, mixed $updatedAt = null): void
    {
        DB::table('invoices')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant->id,
            'order_id' => $order,
            'provider' => 'parasut',
            'status' => $status,
            'kind' => 'sale',
            'ref' => 'sale',
            'attempts' => $status === 'failed' ? 3 : 1,
            'upload_attempts' => 0,
            'error' => $error,
            'issued_at' => $status === 'issued' ? now() : null,
            'created_at' => now(),
            'updated_at' => $updatedAt ?? now(),
        ]);
    }
}
