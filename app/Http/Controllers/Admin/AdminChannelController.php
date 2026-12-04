<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Sync\Models\SyncOperation;
use App\Http\Controllers\Controller;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Yönetim · kanal hataları — müşteri bazında.
 *
 * Satıcının "Başarısız işlemler" ekranı yalnız kendi kiracısını görür;
 * bu ekran bütün bağlantıları tek tabloda toplar ki destek, satıcı
 * şikâyet etmeden önce hangi mağazanın kanalının takıldığını görsün.
 *
 * Ekran SALT OKUR. Yeniden deneme satıcının ekranında kalır
 * (SyncFailureController · RequestResync); yönetimden kanala yazma yok.
 *
 * "Sorunlu" sayılan bağlantı: sağlık durumu `healthy` değil, çözülmemiş
 * ölü işlemi var, hatalı senkron satırı var ya da son 24 saatte API
 * hatası almış. Kopmuş (`connected_at` boş) ya da kapatılmış bağlantılar
 * "Tümü" süzgecinde görünür ama sorunlu sayılmaz.
 */
final class AdminChannelController extends Controller
{
    private const ERROR_STATES = ['error_transient', 'error_permanent'];

    public function index(Request $request): InertiaResponse
    {
        $search = trim((string) $request->query('q', ''));
        $filter = $request->query('filter') === 'all' ? 'all' : 'problem';

        $data = TenantContext::runAsSystem(function () use ($search): array {
            $since = now()->subDay();

            $query = DB::table('channel_connections as c')
                ->join('tenants as t', 't.id', '=', 'c.tenant_id')
                ->leftJoin('channel_types as ct', 'ct.code', '=', 'c.channel_type_code');

            if ($search !== '') {
                $like = '%'.mb_strtolower($search).'%';
                $query->where(fn ($q) => $q
                    ->whereRaw('LOWER(t.name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(c.label) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(c.external_account_id) LIKE ?', [$like]));
            }

            $connections = $query->orderBy('t.name')->orderBy('c.label')->get([
                'c.id', 'c.tenant_id', 't.name as tenant', 't.is_demo', 'c.channel_type_code', 'ct.name as channel',
                'c.label', 'c.external_account_id', 'c.status', 'c.health_status', 'c.last_healthy_at',
                'c.last_error', 'c.connected_at',
            ]);

            $ids = $connections->pluck('id')->all();

            $dead = SyncOperation::query()->unresolvedDead()
                ->whereIn('sync_operations.channel_connection_id', $ids)
                ->selectRaw('sync_operations.channel_connection_id AS cid, COALESCE(sync_operations.last_error_class, \'?\') AS cls, COUNT(*) AS total')
                ->groupBy('cid', 'cls')
                ->toBase()
                ->get()
                ->groupBy('cid');

            $open = DB::table('sync_operations')
                ->whereIn('channel_connection_id', $ids)
                ->whereIn('status', ['pending', 'retrying'])
                ->selectRaw('channel_connection_id AS cid, COUNT(*) AS total')
                ->groupBy('cid')
                ->pluck('total', 'cid');

            $syncErrors = DB::table('listing_sync_states as s')
                ->join('listings as l', 'l.id', '=', 's.listing_id')
                ->whereIn('l.channel_connection_id', $ids)
                ->whereIn('s.status', self::ERROR_STATES)
                ->selectRaw('l.channel_connection_id AS cid, COUNT(*) AS total')
                ->groupBy('cid')
                ->pluck('total', 'cid');

            $api = DB::table('api_calls')
                ->whereIn('channel_connection_id', $ids)
                ->where('called_at', '>=', $since)
                ->selectRaw('channel_connection_id AS cid, COUNT(*) AS total')
                ->selectRaw('SUM(CASE WHEN status_code >= 400 OR (status_code IS NULL AND error_class IS NOT NULL) THEN 1 ELSE 0 END) AS errors')
                ->selectRaw('SUM(CASE WHEN status_code = 429 THEN 1 ELSE 0 END) AS limited')
                ->groupBy('cid')
                ->get()
                ->keyBy('cid');

            return compact('connections', 'dead', 'open', 'syncErrors', 'api');
        });

        $rows = $data['connections']->map(function ($c) use ($data): array {
            $deadByClass = collect($data['dead']->get($c->id, []))
                ->mapWithKeys(fn ($d): array => [$d->cls => (int) $d->total])
                ->sortDesc()
                ->all();
            $api = $data['api']->get($c->id);

            $row = [
                'id' => $c->id,
                'tenantId' => $c->tenant_id,
                'tenant' => $c->tenant,
                'demo' => (bool) $c->is_demo,
                'channel' => $c->channel ?? $c->channel_type_code,
                'label' => $c->label,
                'account' => $c->external_account_id,
                'status' => $c->status,
                'connected' => $c->connected_at !== null,
                'health' => $c->health_status,
                'lastHealthyAt' => $this->iso($c->last_healthy_at),
                'lastError' => $c->last_error === null ? null : mb_substr((string) $c->last_error, 0, 240),
                'dead' => array_sum($deadByClass),
                'deadByClass' => $deadByClass,
                'open' => (int) ($data['open'][$c->id] ?? 0),
                'syncErrors' => (int) ($data['syncErrors'][$c->id] ?? 0),
                'apiCalls24h' => (int) ($api->total ?? 0),
                'apiErrors24h' => (int) ($api->errors ?? 0),
                'rateLimited24h' => (int) ($api->limited ?? 0),
            ];
            $row['problem'] = $this->isProblem($row);

            return $row;
        });

        $counts = ['problem' => $rows->where('problem', true)->count(), 'all' => $rows->count()];

        $visible = $filter === 'problem' ? $rows->where('problem', true) : $rows;

        return Inertia::render('Admin/Channels', [
            'search' => $search,
            'filter' => $filter,
            'counts' => $counts,
            // Sorunlu olanlar en üstte, sonra en çok ölü işlemi olan.
            'connections' => $visible
                ->sortBy([['problem', 'desc'], ['dead', 'desc'], ['syncErrors', 'desc'], ['tenant', 'asc']])
                ->values()
                ->all(),
        ]);
    }

    /** Tek bağlantının son hataları: ölü işlemler, başarısız denemeler, API hataları. */
    public function show(string $connection): InertiaResponse
    {
        $props = TenantContext::runAsSystem(function () use ($connection): array {
            $c = DB::table('channel_connections as c')
                ->join('tenants as t', 't.id', '=', 'c.tenant_id')
                ->leftJoin('channel_types as ct', 'ct.code', '=', 'c.channel_type_code')
                ->where('c.id', $connection)
                ->first([
                    'c.id', 'c.tenant_id', 't.name as tenant', 't.is_demo', 'c.channel_type_code', 'ct.name as channel',
                    'c.label', 'c.external_account_id', 'c.status', 'c.health_status', 'c.last_healthy_at',
                    'c.last_error', 'c.connected_at', 'c.created_at',
                ]);

            if ($c === null) {
                throw new NotFoundHttpException;
            }

            $attempts = DB::table('sync_attempts as a')
                ->join('sync_operations as o', 'o.id', '=', 'a.sync_operation_id')
                ->where('o.channel_connection_id', $c->id)
                ->where('a.outcome', '!=', 'success')
                ->orderByDesc('a.started_at')
                ->limit(30)
                ->get(['o.operation_type', 'o.status as op_status', 'a.attempt_number', 'a.outcome', 'a.error_class', 'a.error_message', 'a.started_at'])
                ->map(fn ($a): array => [
                    'operation' => $a->operation_type,
                    'operationStatus' => $a->op_status,
                    'attempt' => (int) $a->attempt_number,
                    'outcome' => $a->outcome,
                    'errorClass' => $a->error_class,
                    'message' => $a->error_message === null ? null : mb_substr((string) $a->error_message, 0, 400),
                    'at' => $this->iso($a->started_at),
                ])->all();

            $apiErrors = DB::table('api_calls')
                ->where('channel_connection_id', $c->id)
                ->where(fn ($q) => $q->where('status_code', '>=', 400)->orWhere(fn ($q) => $q->whereNull('status_code')->whereNotNull('error_class')))
                ->orderByDesc('called_at')
                ->limit(30)
                ->get(['method', 'endpoint', 'status_code', 'error_class', 'duration_ms', 'called_at'])
                ->map(fn ($r): array => [
                    'method' => $r->method,
                    // Sorgu dizesinde anahtar olabilir; yalnız yol gösterilir.
                    'endpoint' => mb_substr((string) strtok((string) $r->endpoint, '?'), 0, 200),
                    'status' => $r->status_code === null ? null : (int) $r->status_code,
                    'errorClass' => $r->error_class,
                    'durationMs' => $r->duration_ms === null ? null : (int) $r->duration_ms,
                    'at' => $this->iso($r->called_at),
                ])->all();

            $syncByStatus = DB::table('listing_sync_states as s')
                ->join('listings as l', 'l.id', '=', 's.listing_id')
                ->where('l.channel_connection_id', $c->id)
                ->selectRaw('s.status, COUNT(*) AS total')
                ->groupBy('s.status')
                ->pluck('total', 'status')
                ->map(fn ($n): int => (int) $n)
                ->all();

            $listings = (int) DB::table('listings')->where('channel_connection_id', $c->id)->count();

            return [
                'connection' => [
                    'id' => $c->id,
                    'tenantId' => $c->tenant_id,
                    'tenant' => $c->tenant,
                    'demo' => (bool) $c->is_demo,
                    'channel' => $c->channel ?? $c->channel_type_code,
                    'label' => $c->label,
                    'account' => $c->external_account_id,
                    'status' => $c->status,
                    'connected' => $c->connected_at !== null,
                    'connectedAt' => $this->iso($c->connected_at),
                    'health' => $c->health_status,
                    'lastHealthyAt' => $this->iso($c->last_healthy_at),
                    'lastError' => $c->last_error === null ? null : mb_substr((string) $c->last_error, 0, 1000),
                ],
                'listings' => $listings,
                'syncByStatus' => $syncByStatus,
                'attempts' => $attempts,
                'apiErrors' => $apiErrors,
            ];
        });

        return Inertia::render('Admin/ChannelShow', $props);
    }

    /** @param  array<string, mixed>  $row */
    private function isProblem(array $row): bool
    {
        if (! $row['connected'] || ! in_array($row['status'], ['active', 'pending'], true)) {
            return false;
        }

        return $row['health'] !== 'healthy'
            || $row['dead'] > 0
            || $row['syncErrors'] > 0
            || $row['apiErrors24h'] > 0;
    }

    private function iso(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toIso8601String();
    }
}
