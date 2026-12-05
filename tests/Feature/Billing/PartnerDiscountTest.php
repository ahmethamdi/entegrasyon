<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Support\PartnerDiscount;
use App\Domain\Billing\Support\StripePaymentGateway;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Actions\RecordTenantReferral;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * Ortaklık indirimi — Peaksite'tan gelen hesap ücretli planlarda %20 (ayar)
 * daha az öder. Stripe'a giden tutar ile panelde görünen AYNI hesaptır.
 */
final class PartnerDiscountTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{method: string, url: string, params: array<string, mixed>}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['entegrasyon.stripe.secret' => 'sk_test_x', 'services.peaksite.discount_percent' => 20]);

        $sent = &$this->sent;
        ApiRequestor::setHttpClient(new class($sent) implements ClientInterface
        {
            /** @param list<array<string, mixed>> $sent */
            public function __construct(private array &$sent) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $this->sent[] = ['method' => $method, 'url' => $absUrl, 'params' => $params];

                $body = match (true) {
                    str_contains($absUrl, '/products/search') => ['object' => 'search_result', 'data' => [['id' => 'prod_1', 'object' => 'product']], 'has_more' => false],
                    str_contains($absUrl, '/checkout/sessions') => ['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_1'],
                    str_contains($absUrl, '/subscriptions/sub_1') && $method === 'get' => ['id' => 'sub_1', 'object' => 'subscription', 'items' => ['object' => 'list', 'data' => [['id' => 'si_1', 'object' => 'subscription_item']]]],
                    default => ['id' => 'x', 'object' => 'unknown'],
                };

                return [json_encode($body), 200, []];
            }
        });
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    #[Test]
    public function a_peaksite_tenant_pays_the_discounted_price_at_checkout(): void
    {
        $tenant = $this->tenant(referred: true);

        (new StripePaymentGateway)->startCheckout($this->plan(), $tenant->id, 'cus_1', 'https://ok', 'https://iptal');

        $session = $this->posted('/v1/checkout/sessions');
        $this->assertSame(40000, $session['params']['line_items'][0]['price_data']['unit_amount'], '500 TL − %20 = 400 TL');
    }

    #[Test]
    public function a_plan_change_keeps_the_discount(): void
    {
        $tenant = $this->tenant(referred: true);

        (new StripePaymentGateway)->changePlan('sub_1', $this->plan(), $tenant->id);

        $update = $this->posted('/v1/subscriptions/sub_1');
        $this->assertSame(40000, $update['params']['items'][0]['price_data']['unit_amount']);
    }

    #[Test]
    public function a_regular_tenant_pays_the_list_price(): void
    {
        $tenant = $this->tenant(referred: false);

        (new StripePaymentGateway)->startCheckout($this->plan(), $tenant->id, 'cus_1', 'https://ok', 'https://iptal');

        $this->assertSame(50000, $this->posted('/v1/checkout/sessions')['params']['line_items'][0]['price_data']['unit_amount']);
    }

    #[Test]
    public function the_percentage_is_configurable_and_capped(): void
    {
        $this->assertSame(20, PartnerDiscount::percentFor('peaksite'));
        $this->assertSame(0, PartnerDiscount::percentFor('bilinmeyen-ortak'));
        $this->assertSame(0, PartnerDiscount::percentFor(null));
        $this->assertSame(0, PartnerDiscount::percentForTenant('uuid-degil'));

        config(['services.peaksite.discount_percent' => 0]);
        $this->assertSame(0, PartnerDiscount::percentFor('peaksite'));

        config(['services.peaksite.discount_percent' => 150]);
        $this->assertSame(90, PartnerDiscount::percentFor('peaksite'));

        $this->assertSame(39920, PartnerDiscount::applyToMinor(49900, 20));
        $this->assertSame(0, PartnerDiscount::applyToMinor(0, 20));
    }

    /** İlk ortak kalır; aynı ortaktan tekrar kurulum bir şey değiştirmez. */
    #[Test]
    public function the_first_referral_wins(): void
    {
        $tenant = $this->tenant(referred: false);
        $record = app(RecordTenantReferral::class);

        $this->assertTrue($record->run($tenant, 'peaksite'));
        $this->assertFalse($record->run($tenant->fresh(), 'peaksite'));
        $this->assertFalse($record->run($tenant->fresh(), 'baska'));

        $this->assertSame('peaksite', $tenant->fresh()->referral_partner);
    }

    #[Test]
    public function the_billing_screen_shows_the_same_discounted_price(): void
    {
        $this->plan(public: true);
        $owner = User::factory()->create();
        $tenant = (new CreateTenant)->run(name: 'Lavanta', owner: $owner);
        app(RecordTenantReferral::class)->run($tenant, 'peaksite');

        $page = $this->actingAs($owner)->get('/billing')->assertOk()->viewData('page');

        $plan = collect($page['props']['plans'])->firstWhere('code', 'pro');
        $this->assertSame('400.00', $plan['price']);
        $this->assertSame('500.00', (string) $plan['listPrice']);
        $this->assertSame(['percent' => 20, 'partner' => 'Peaksite'], $page['props']['partnerDiscount']);
    }

    private function plan(bool $public = false): Plan
    {
        return Plan::query()->updateOrCreate(['code' => 'pro'], [
            'name' => 'Pro', 'price_monthly' => 500, 'currency' => 'TRY', 'limits' => [], 'is_public' => $public,
        ]);
    }

    private function tenant(bool $referred): Tenant
    {
        $tenant = (new CreateTenant)->run(name: 'Kiracı '.uniqid(), owner: User::factory()->create());

        if ($referred) {
            app(RecordTenantReferral::class)->run($tenant, 'peaksite');
        }

        return $tenant;
    }

    private function posted(string $pathEnd): ?array
    {
        return collect($this->sent)->first(fn (array $r): bool => $r['method'] === 'post' && str_ends_with((string) parse_url($r['url'], PHP_URL_PATH), $pathEnd));
    }
}
