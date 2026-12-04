<?php

declare(strict_types=1);

namespace App\Support\Observability;

use App\Support\Backup\BackupConfig;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

/**
 * Yönetim · sistem sağlığı ekranının verisi. HER RAKAM CANLI ÖLÇÜMDÜR:
 * veritabanı, Redis kuyrukları, Horizon, günlük dosyası ve disk.
 *
 * Alarm mantığı burada YENİDEN YAZILMAZ: "şu an sorun var mı" sorusunu
 * `OpsWatch::findings()` cevaplar (5 dakikada bir 34Devs'e giden alarmın
 * aynısı). Bu sınıf onun yanına ham sayıları koyar.
 *
 * Bir kaynak çökerse (Redis yok, Horizon yok, günlük okunamıyor) o bölüm
 * `error` ile döner, diğerleri yine ölçülür; tek kırık kaynak ekranı
 * düşürmemeli.
 */
final class SystemHealth
{
    /** `ops:watch` her turda bu anahtara zaman yazar; zamanlayıcının nabzı. */
    public const WATCH_LAST_RUN_KEY = 'ops:watch:last_run';

    /** `backup:offsite` ve `backup:verify` son sonucu buraya yazar. */
    public const BACKUP_LAST_KEY = 'backup:last:';

    public function __construct(
        private readonly OpsWatch $watch,
        private readonly BackupConfig $backup,
    ) {}

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        return [
            'alerts' => $this->section(fn () => array_map(
                fn (array $f): array => ['title' => $f['title'], 'body' => $f['body']],
                $this->watch->findings(),
            )),
            'scheduler' => $this->section(fn () => $this->scheduler()),
            'queues' => $this->section(fn () => $this->queues()),
            'failedJobs' => $this->section(fn () => $this->failedJobs()),
            'sync' => $this->section(fn () => $this->sync()),
            'channels' => $this->section(fn () => $this->channels()),
            'backup' => $this->section(fn () => $this->backup()),
            'logErrors' => $this->section(fn () => $this->logErrors()),
            'disk' => $this->section(fn () => $this->disk()),
            'measuredAt' => now()->toIso8601String(),
        ];
    }

    /** @return array{ok: bool, data?: mixed, error?: string} */
    private function section(callable $read): array
    {
        try {
            return ['ok' => true, 'data' => $read()];
        } catch (Throwable $e) {
            report($e);

            return ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
    }

    /** @return array<string, mixed> */
    private function scheduler(): array
    {
        // Redis önbelleği sayıyı serileştirmeden yazar ve METİN olarak geri
        // verir ("1796389803"); is_int tek başına canlıda hep yanlış dönüyordu.
        $raw = Cache::get(self::WATCH_LAST_RUN_KEY);
        $last = is_numeric($raw) ? (int) $raw : null;

        return [
            'lastWatchAt' => is_int($last) ? Carbon::createFromTimestamp($last)->toIso8601String() : null,
            // ops:watch 5 dakikada bir koşar; 15 dakikadır koşmadıysa
            // zamanlayıcı ya da onun konteyneri durmuştur.
            'alive' => is_int($last) && $last >= now()->subMinutes(15)->getTimestamp(),
            'heartbeatConfigured' => trim((string) config('entegrasyon.heartbeat.url')) !== '',
        ];
    }

    /** @return array<string, mixed> */
    private function queues(): array
    {
        $names = [];
        foreach ((array) config('horizon.defaults', []) as $supervisor) {
            foreach ((array) ($supervisor['queue'] ?? []) as $queue) {
                $names[] = (string) $queue;
            }
        }
        $names = array_values(array_unique($names));

        $sizes = [];
        foreach ($names as $name) {
            $sizes[] = ['name' => $name, 'size' => Queue::connection('redis')->size($name)];
        }

        $masters = app(MasterSupervisorRepository::class)->all();

        return [
            'horizon' => $masters === [] ? 'inactive' : (collect($masters)->contains(fn ($m) => ($m->status ?? '') === 'paused') ? 'paused' : 'running'),
            'sizes' => $sizes,
        ];
    }

    /** @return array<string, mixed> */
    private function failedJobs(): array
    {
        return [
            'total' => DB::table('failed_jobs')->count(),
            'last24h' => DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count(),
            'recent' => DB::table('failed_jobs')->orderByDesc('failed_at')->limit(10)->get(['queue', 'payload', 'exception', 'failed_at'])
                ->map(fn ($j): array => [
                    'queue' => $j->queue,
                    'job' => (string) (json_decode((string) $j->payload, true)['displayName'] ?? '?'),
                    // İlk satır yeterli; yığın izi ekranı boğar, ayrıntı günlükte.
                    'error' => mb_substr(strtok((string) $j->exception, "\n") ?: '', 0, 240),
                    'at' => Carbon::parse($j->failed_at)->toIso8601String(),
                ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function sync(): array
    {
        return TenantContext::runAsSystem(function (): array {
            $since = now()->subDay();

            $byStatus = fn (string $table, string $column) => DB::table($table)
                ->where($column, '>=', $since)
                ->selectRaw('status, COUNT(*) AS total')
                ->groupBy('status')
                ->pluck('total', 'status')
                ->map(fn ($n): int => (int) $n)
                ->all();

            return [
                'operations24h' => $byStatus('sync_operations', 'updated_at'),
                // Hâlâ bekleyen (tamamlanmamış) işlem — yaşından bağımsız.
                'operationsOpen' => DB::table('sync_operations')->whereIn('status', ['pending', 'retrying'])->count(),
                'outboxUnconsumed' => DB::table('outbox_events')->whereNull('consumed_at')->where('available_at', '<=', now()->subMinutes(5))->count(),
                'inbox24h' => $byStatus('inbox_messages', 'received_at'),
                'apiCalls24h' => (int) DB::table('api_calls')->where('called_at', '>=', $since)->count(),
                'apiErrors24h' => (int) DB::table('api_calls')->where('called_at', '>=', $since)
                    ->where(fn ($q) => $q->where('status_code', '>=', 400)->orWhere(fn ($q) => $q->whereNull('status_code')->whereNotNull('error_class')))
                    ->count(),
                'rateLimited24h' => (int) DB::table('api_calls')->where('called_at', '>=', $since)->where('status_code', 429)->count(),
            ];
        });
    }

    /** @return array<string, mixed> */
    private function channels(): array
    {
        return TenantContext::runAsSystem(function (): array {
            // Sütunlar tablo adıyla: aşağıda `tenants` ile birleşir ve onda da
            // `status` var (belirsiz sütun hatası, 4 Ara yerel denemede yakalandı).
            $base = DB::table('channel_connections')
                ->whereNotNull('channel_connections.connected_at')
                ->whereIn('channel_connections.status', ['active', 'pending']);

            $unhealthy = (clone $base)
                ->where('channel_connections.health_status', '!=', 'healthy')
                ->join('tenants as t', 't.id', '=', 'channel_connections.tenant_id')
                ->leftJoin('channel_types as ct', 'ct.code', '=', 'channel_connections.channel_type_code')
                ->orderBy('t.name')
                ->limit(50)
                ->get([
                    't.id as tenant_id', 't.name as tenant', 'ct.name as channel', 'channel_connections.channel_type_code',
                    'channel_connections.label', 'channel_connections.health_status', 'channel_connections.last_error',
                ])
                ->map(fn ($c): array => [
                    'tenantId' => $c->tenant_id,
                    'tenant' => $c->tenant,
                    'channel' => $c->channel ?? $c->channel_type_code,
                    'label' => $c->label,
                    'health' => $c->health_status,
                    'lastError' => $c->last_error === null ? null : mb_substr((string) $c->last_error, 0, 240),
                ])->all();

            return [
                'connected' => (clone $base)->count(),
                'unhealthy' => $unhealthy,
            ];
        });
    }

    /** @return array<string, mixed> */
    private function backup(): array
    {
        // Kimlik dosyası yalnız zamanlayıcı konteynerine bağlanır; web
        // sürecinden görünmez. Burada yalnız S3 ayarları denetlenir.
        $missing = array_values(array_filter($this->backup->missing(), fn (string $m): bool => str_starts_with($m, 'BACKUP_S3_')));

        $last = fn (string $kind): ?array => is_array($v = Cache::get(self::BACKUP_LAST_KEY.$kind)) ? $v : null;

        return [
            'offsiteConfigured' => $missing === [],
            'missing' => $missing,
            'lastOffsite' => $last('offsite'),
            'lastVerify' => $last('verify'),
        ];
    }

    /** @return array<string, mixed> */
    private function logErrors(): array
    {
        // Desen ayarlanabilir: testler gerçek günlüğe dokunmadan kendi dosyasını okur.
        $files = glob((string) (config('entegrasyon.ops.log_glob') ?: storage_path('logs/laravel*.log'))) ?: [];
        rsort($files);

        $count = 0;
        $recent = [];
        $since = now()->subDay();

        // En yeni iki dosya (günlük kanalda bugün + dün) son 24 saati kapsar.
        foreach (array_slice($files, 0, 2) as $file) {
            $handle = @fopen($file, 'r');
            if ($handle === false) {
                continue;
            }

            while (($line = fgets($handle)) !== false) {
                if (! preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY): (.*)$/', $line, $m)) {
                    continue;
                }

                $at = Carbon::parse($m[1]);
                if ($at->lt($since)) {
                    continue;
                }

                $count++;
                // Bağlam JSON'u (kullanıcı kimliği, yığın izi) gösterilmez.
                $message = trim((string) preg_replace('/\s\{.*$/', '', $m[3]));
                $recent[] = ['at' => $at->toIso8601String(), 'level' => $m[2], 'message' => mb_substr($message, 0, 240)];
            }

            fclose($handle);
        }

        usort($recent, fn (array $a, array $b): int => strcmp($b['at'], $a['at']));

        return ['count24h' => $count, 'recent' => array_slice($recent, 0, 15)];
    }

    /** @return array{freeGb: float, totalGb: float, usedPct: int} */
    private function disk(): array
    {
        $free = (float) disk_free_space(storage_path());
        $total = (float) disk_total_space(storage_path());

        return [
            'freeGb' => round($free / 1_073_741_824, 1),
            'totalGb' => round($total / 1_073_741_824, 1),
            'usedPct' => $total > 0 ? (int) round((1 - $free / $total) * 100) : 0,
        ];
    }
}
