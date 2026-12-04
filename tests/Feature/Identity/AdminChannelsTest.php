<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Models\ListingSyncState;
use App\Domain\Sync\Models\SyncAttempt;
use App\Domain\Sync\Models\SyncOperation;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Yönetim · kanal hataları: bütün kiracıların bağlantıları tek ekranda,
 * sorunlu olanlar ayrılır; ayrıntı sayfası son hataları gösterir.
 */
final class AdminChannelsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'kanal-yonetim@34devs.test';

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
        $seller = User::factory()->create();
        $this->actingAs($seller)->get('/yonetim/kanallar')->assertForbidden();
        $this->actingAs($seller)->get('/yonetim/kanallar/'.fake()->uuid())->assertForbidden();
    }

    #[Test]
    public function problem_connections_are_listed_across_tenants_with_counts(): void
    {
        [$broken, $brokenListing] = $this->tenantWithListing('Bozuk Mağaza');
        [$fine] = $this->tenantWithListing('Sağlam Mağaza');

        $connectionId = $brokenListing->channel_connection_id;
        $this->asTenant($broken, function () use ($broken, $brokenListing, $connectionId): void {
            ChannelConnection::query()->whereKey($connectionId)->update(['health_status' => 'unhealthy', 'last_error' => '401 Unauthorized']);
            $op = $this->deadOperation($broken, $brokenListing, 'AUTHENTICATION');
            SyncAttempt::query()->create([
                'tenant_id' => $broken->id,
                'sync_operation_id' => $op->id,
                'attempt_number' => 1,
                'outcome' => 'permanent',
                'error_class' => 'AUTHENTICATION',
                'error_message' => 'Anahtar reddedildi',
                'started_at' => now(),
                'finished_at' => now(),
            ]);
            ListingSyncState::query()->create([
                'tenant_id' => $broken->id,
                'listing_id' => $brokenListing->id,
                'domain' => 'PRICE',
                'status' => 'error_permanent',
                'last_error' => 'Anahtar reddedildi',
                'error_count' => 1,
            ]);
        });

        $this->apiCall($broken, $connectionId, 401, now()->subHour());
        $this->apiCall($broken, $connectionId, 200, now()->subHour());
        // 24 saatten eski hata sayılmaz.
        $this->apiCall($broken, $connectionId, 500, now()->subDays(2));

        $this->actingAsSuperAdmin($this->admin())->get('/yonetim/kanallar')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Admin/Channels')
            ->where('filter', 'problem')
            ->where('counts.all', 2)
            ->where('counts.problem', 1)
            ->has('connections', 1)
            ->where('connections.0.tenant', $broken->name)
            ->where('connections.0.health', 'unhealthy')
            ->where('connections.0.dead', 1)
            ->where('connections.0.deadByClass.AUTHENTICATION', 1)
            ->where('connections.0.syncErrors', 1)
            ->where('connections.0.apiCalls24h', 2)
            ->where('connections.0.apiErrors24h', 1)
            ->where('connections.0.lastError', '401 Unauthorized'));

        $this->actingAsSuperAdmin($this->admin())->get('/yonetim/kanallar?filter=all&q=sağlam')->assertOk()->assertInertia(fn ($p) => $p
            ->where('counts.all', 1)
            ->where('counts.problem', 0)
            ->where('connections.0.tenant', $fine->name)
            ->where('connections.0.problem', false));
    }

    #[Test]
    public function a_dead_operation_fixed_by_a_later_success_is_not_counted(): void
    {
        [$tenant, $listing] = $this->tenantWithListing('Toparlanan');

        $this->asTenant($tenant, function () use ($tenant, $listing): void {
            $this->deadOperation($tenant, $listing, 'SERVER_ERROR');
            $this->operation($tenant, $listing, 'completed', null);
        });

        $this->actingAsSuperAdmin($this->admin())->get('/yonetim/kanallar?filter=all')->assertOk()->assertInertia(fn ($p) => $p
            ->where('connections.0.dead', 0)
            ->where('connections.0.problem', false));
    }

    #[Test]
    public function the_detail_page_shows_attempts_and_api_errors_without_query_strings(): void
    {
        [$tenant, $listing] = $this->tenantWithListing('Ayrıntı');
        $connectionId = $listing->channel_connection_id;

        $this->asTenant($tenant, function () use ($tenant, $listing): void {
            $op = $this->deadOperation($tenant, $listing, 'VALIDATION');
            SyncAttempt::query()->create([
                'tenant_id' => $tenant->id,
                'sync_operation_id' => $op->id,
                'attempt_number' => 1,
                'outcome' => 'permanent',
                'error_class' => 'VALIDATION',
                'error_message' => 'Barkod eksik',
                'started_at' => now(),
                'finished_at' => now(),
            ]);
        });
        $this->apiCall($tenant, $connectionId, 422, now(), '/wp-json/wc/v3/products?consumer_key=gizli');

        $this->actingAsSuperAdmin($this->admin())->get('/yonetim/kanallar/'.$connectionId)->assertOk()->assertInertia(fn ($p) => $p
            ->component('Admin/ChannelShow')
            ->where('connection.tenant', $tenant->name)
            ->where('listings', 1)
            ->where('attempts.0.errorClass', 'VALIDATION')
            ->where('attempts.0.message', 'Barkod eksik')
            ->where('apiErrors.0.status', 422)
            ->where('apiErrors.0.endpoint', '/wp-json/wc/v3/products'));

        $this->actingAsSuperAdmin($this->admin())->get('/yonetim/kanallar/'.fake()->uuid())->assertNotFound();
    }

    // ───────────────────────────────────────────────────────── yardımcılar

    private function admin(): User
    {
        return User::query()->where('email', self::ADMIN)->first()
            ?? User::factory()->create(['email' => self::ADMIN]);
    }

    /** @return array{0: Tenant, 1: Listing} */
    private function tenantWithListing(string $name): array
    {
        $tenant = (new CreateTenant)->run(name: $name, owner: User::factory()->create());

        $listing = $this->asTenant($tenant, function () {
            $product = Product::factory()->create();

            return Listing::factory()->create([
                'channel_connection_id' => ChannelConnection::factory()->create()->id,
                'variant_id' => Variant::factory()->create(['product_id' => $product->id])->id,
                'lifecycle_status' => 'live',
                'external_id' => '4242',
            ]);
        });

        return [$tenant, $listing];
    }

    private function deadOperation(Tenant $tenant, Listing $listing, string $errorClass): SyncOperation
    {
        return $this->operation($tenant, $listing, 'dead', $errorClass);
    }

    private function operation(Tenant $tenant, Listing $listing, string $status, ?string $errorClass): SyncOperation
    {
        return SyncOperation::query()->create([
            'tenant_id' => $tenant->id,
            'channel_connection_id' => $listing->channel_connection_id,
            'operation_type' => 'PRICE_PUSH',
            'intent' => 'NORMAL_SYNC',
            'entity_type' => 'listing',
            'entity_id' => $listing->id,
            'entity_version' => 1,
            'idempotency_key' => 'price:'.$listing->id.':'.uniqid(),
            'status' => $status,
            'attempt_count' => 1,
            'last_error_class' => $errorClass,
        ]);
    }

    private function apiCall(Tenant $tenant, string $connectionId, int $status, mixed $at, string $endpoint = '/wp-json/wc/v3/products'): void
    {
        DB::table('api_calls')->insert([
            'tenant_id' => $tenant->id,
            'channel_connection_id' => $connectionId,
            'method' => 'PUT',
            'endpoint' => $endpoint,
            'status_code' => $status,
            'error_class' => $status >= 400 ? 'SERVER_ERROR' : null,
            'called_at' => $at,
            'expires_at' => now()->addDays(90),
        ]);
    }
}
