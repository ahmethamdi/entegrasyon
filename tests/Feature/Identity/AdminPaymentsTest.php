<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Domain\Billing\Support\StripeChargeHistory;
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
 * Yönetim · ödemeler: abonelik özeti, Stripe tahsilatları yalnız 34Pazar
 * müşterileri için, işlenmemiş bildirimler. Stripe'a gerçek istek atılmaz.
 */
final class AdminPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'odeme-yonetim@34devs.test';

    /** @var array<string, string>|null */
    private ?array $askedCustomers = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        config(['entegrasyon.super_admin_emails' => self::ADMIN, 'entegrasyon.stripe.secret' => 'sk_test_x']);

        $test = $this;
        $this->app->instance(StripeChargeHistory::class, new class($test) extends StripeChargeHistory
        {
            public function __construct(private AdminPaymentsTest $test) {}

            public function forCustomers(array $customers): array
            {
                $this->test->recordCustomers($customers);

                return [
                    'charges' => [[
                        'id' => 'ch_1', 'tenantId' => reset($customers), 'customer' => array_key_first($customers),
                        'amount' => 1499.0, 'refunded' => 0.0, 'currency' => 'TRY', 'status' => 'succeeded', 'paid' => true,
                        'failureMessage' => null, 'description' => null, 'receiptUrl' => null, 'createdAt' => now()->toIso8601String(),
                    ]],
                    'error' => null,
                    'fetchedAt' => now()->toIso8601String(),
                ];
            }
        });
    }

    /** @param  array<string, string>  $customers */
    public function recordCustomers(array $customers): void
    {
        $this->askedCustomers = $customers;
    }

    #[Test]
    public function sellers_cannot_open_it(): void
    {
        $this->actingAs(User::factory()->create())->get('/yonetim/odemeler')->assertForbidden();
    }

    #[Test]
    public function it_summarises_subscriptions_and_reads_stripe_only_for_our_customers(): void
    {
        $paying = $this->tenant('Ödeyen', 'cus_paying');
        $shop = $this->tenant('Shopify Satıcı');
        $demo = $this->tenant('Demo', 'cus_demo', demo: true);

        $this->subscription($paying, 'stripe', 'pro', 'active');
        $this->subscription($shop, 'shopify', 'starter', 'active');
        $this->subscription($shop, 'shopify', 'starter', 'cancelled', cancelledAt: now()->subDays(3));
        $this->subscription($demo, 'stripe', 'business', 'active');

        DB::table('billing_webhook_events')->insert([
            'id' => (string) Str::uuid7(), 'provider' => 'stripe', 'event_id' => 'evt_1', 'type' => 'invoice.paid',
            'received_at' => now()->subHour(), 'processed_at' => null, 'attempts' => 2,
        ]);

        $this->actingAsSuperAdmin(User::factory()->create(['email' => self::ADMIN]))
            ->get('/yonetim/odemeler')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Admin/Payments')
            ->where('summary.active', 2)
            ->where('summary.cancelled30', 1)
            ->where('summary.mrrStripe', ['TRY' => 1499])
            ->where('webhooks.unprocessed', 1)
            ->where('stripe.customers', 1)
            ->where('stripe.charges.0.tenant', 'Ödeyen')
            ->where('stripe.charges.0.amount', 1499));

        // Demo müşterisi Stripe'a sorulmaz.
        $this->assertSame(['cus_paying' => $paying->id], $this->askedCustomers);
    }

    private function tenant(string $name, ?string $customer = null, bool $demo = false): Tenant
    {
        $tenant = (new CreateTenant)->run(name: $name, owner: User::factory()->create());
        $this->asSystem(fn () => DB::table('tenants')->where('id', $tenant->id)->update([
            'billing_customer_ref' => $customer,
            'is_demo' => $demo,
        ]));
        // Kiracı açılışının kendi aboneliği varsa sayıyı bozmasın.
        DB::table('subscriptions')->where('tenant_id', $tenant->id)->delete();

        return $tenant;
    }

    private function subscription(Tenant $tenant, string $provider, string $plan, string $status, mixed $cancelledAt = null): void
    {
        DB::table('subscriptions')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant->id,
            'plan_code' => $plan,
            'status' => $status,
            'provider' => $provider,
            'started_at' => now()->subMonth(),
            'current_period_end' => now()->addDays(10),
            'cancelled_at' => $cancelledAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
