<?php

declare(strict_types=1);

namespace Tests\Feature\Observability;

use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\User;
use App\Support\Observability\SystemHealth;
use Database\Seeders\ChannelTypeSeeder;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Yönetim · sistem sağlığı ekranı: rakamlar gerçek kaynaktan gelir.
 */
final class SystemHealthScreenTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'saglik@34devs.test';

    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        config(['entegrasyon.super_admin_emails' => self::ADMIN]);

        // Gerçek günlüğe dokunmamak için testin kendi klasörü.
        $dir = storage_path('framework/testing/health-logs');
        File::ensureDirectoryExists($dir);
        $this->logFile = $dir.'/laravel-9999-12-31.log';
        config(['entegrasyon.ops.log_glob' => $dir.'/laravel*.log']);
    }

    protected function tearDown(): void
    {
        File::delete($this->logFile);
        parent::tearDown();
    }

    #[Test]
    public function sellers_cannot_open_it(): void
    {
        $this->actingAs(User::factory()->create())->get('/yonetim/sistem')->assertForbidden();
    }

    #[Test]
    public function it_shows_failed_jobs_log_errors_and_backup_state(): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => 'test-uuid-1', 'connection' => 'redis', 'queue' => 'orders:high',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\PollOrders']),
            'exception' => "RuntimeException: Trendyol 503\n#0 yığın izi", 'failed_at' => now(),
        ]);

        $now = now()->format('Y-m-d H:i:s');
        $old = now()->subDays(2)->format('Y-m-d H:i:s');
        File::put($this->logFile, implode("\n", [
            "[{$old}] production.ERROR: eski hata {\"userId\":\"x\"}",
            "[{$now}] production.ERROR: yeni hata görünmeli {\"userId\":\"gizli\"}",
            "[{$now}] production.INFO: bilgi sayılmaz",
        ])."\n");

        config(['entegrasyon.backup.s3.bucket' => '', 'entegrasyon.backup.s3.key' => '']);
        Cache::forever(SystemHealth::WATCH_LAST_RUN_KEY, now()->subMinutes(3)->getTimestamp());

        $admin = User::factory()->create(['email' => self::ADMIN]);

        $this->actingAsSuperAdmin($admin)->get('/yonetim/sistem')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Admin/Health')
            ->where('health.failedJobs.ok', true)
            ->where('health.failedJobs.data.last24h', 1)
            ->where('health.failedJobs.data.recent.0.job', 'App\\Jobs\\PollOrders')
            ->where('health.failedJobs.data.recent.0.error', 'RuntimeException: Trendyol 503')
            ->where('health.logErrors.data.count24h', 1)
            ->where('health.logErrors.data.recent.0.message', 'yeni hata görünmeli')
            ->where('health.backup.data.offsiteConfigured', false)
            ->where('health.backup.data.missing', fn ($m): bool => in_array('BACKUP_S3_BUCKET', collect($m)->all(), true))
            ->where('health.scheduler.data.alive', true)
            ->has('health.disk.data.usedPct'));
    }

    #[Test]
    public function unhealthy_channel_connections_are_listed_with_their_tenant(): void
    {
        $this->seed(ChannelTypeSeeder::class);
        $owner = User::factory()->create();
        $tenant = (new CreateTenant)->run(name: 'Sağlık Mağazası', owner: $owner);
        $this->asTenant($tenant, function (): void {
            ChannelConnection::factory()->create(['channel_type_code' => 'woocommerce', 'label' => 'Bozuk', 'health_status' => 'unhealthy', 'last_error' => '401 yetkisiz']);
            ChannelConnection::factory()->create(['channel_type_code' => 'woocommerce', 'label' => 'Sağlam']);
        });
        $admin = User::factory()->create(['email' => self::ADMIN]);

        $this->actingAsSuperAdmin($admin)->get('/yonetim/sistem')->assertOk()->assertInertia(fn ($p) => $p
            ->where('health.channels.ok', true)
            ->where('health.channels.data.connected', 2)
            ->has('health.channels.data.unhealthy', 1)
            ->where('health.channels.data.unhealthy.0.tenant', 'Sağlık Mağazası')
            ->where('health.channels.data.unhealthy.0.lastError', '401 yetkisiz')
            ->where('health.sync.ok', true));
    }

    #[Test]
    public function a_pulse_stored_as_text_by_redis_still_counts(): void
    {
        // Redis önbelleği sayıyı metin olarak döndürür; testler `array`
        // önbellekle koştuğu için bu durum ayrıca kurulur.
        Cache::forever(SystemHealth::WATCH_LAST_RUN_KEY, (string) now()->subMinutes(2)->getTimestamp());
        $admin = User::factory()->create(['email' => self::ADMIN]);

        $this->actingAsSuperAdmin($admin)->get('/yonetim/sistem')->assertOk()->assertInertia(fn ($p) => $p
            ->where('health.scheduler.data.alive', true)
            ->whereNot('health.scheduler.data.lastWatchAt', null));
    }

    #[Test]
    public function a_silent_scheduler_is_reported(): void
    {
        Cache::forever(SystemHealth::WATCH_LAST_RUN_KEY, now()->subMinutes(40)->getTimestamp());
        $admin = User::factory()->create(['email' => self::ADMIN]);

        $this->actingAsSuperAdmin($admin)->get('/yonetim/sistem')->assertOk()->assertInertia(fn ($p) => $p
            ->where('health.scheduler.data.alive', false));
    }

    #[Test]
    public function the_ops_watch_run_records_the_scheduler_pulse(): void
    {
        Cache::forget(SystemHealth::WATCH_LAST_RUN_KEY);

        $this->artisan('ops:watch')->assertSuccessful();

        $this->assertIsInt(Cache::get(SystemHealth::WATCH_LAST_RUN_KEY));
    }
}
