<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Yönetim · denetim kaydı — iki defter tek ekranda:
 *
 *  - `admin_audit_logs`: yönetim girişleri, başarısız denemeler, iki adımlı
 *    doğrulama, plan atama, iade, doğrulama postası (kiracısız).
 *  - `audit_logs`: firmaların kendi işlemleri (kanal bağlama, stok
 *    düzeltme, fatura ayarı …), kiracı bazında.
 *
 * Salt okur; kayıt silinmez ve düzenlenmez.
 */
final class AdminAuditController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request): InertiaResponse
    {
        $book = $request->query('book') === 'tenant' ? 'tenant' : 'admin';
        $action = trim((string) $request->query('action', ''));
        $search = trim((string) $request->query('q', ''));

        $props = TenantContext::runAsSystem(fn (): array => $book === 'admin'
            ? $this->adminBook($action, $search)
            : $this->tenantBook($action, $search));

        return Inertia::render('Admin/Audit', [
            'book' => $book,
            'action' => $action,
            'search' => $search,
            ...$props,
        ]);
    }

    /** @return array<string, mixed> */
    private function adminBook(string $action, string $search): array
    {
        $actions = DB::table('admin_audit_logs')->selectRaw('action, COUNT(*) AS total')->groupBy('action')->orderBy('action')
            ->pluck('total', 'action')->map(fn ($n): int => (int) $n)->all();

        $page = DB::table('admin_audit_logs')
            ->when($action !== '', fn ($q) => $q->where('action', $action))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereRaw('LOWER(email) LIKE ?', ['%'.mb_strtolower($search).'%'])
                ->orWhere('ip', 'like', '%'.$search.'%')))
            ->orderByDesc('occurred_at')
            ->paginate(self::PER_PAGE, ['id', 'email', 'action', 'ip', 'user_agent', 'meta', 'occurred_at'])
            ->withQueryString();

        return [
            'actions' => $actions,
            'entries' => [
                'data' => collect($page->items())->map(fn ($e): array => [
                    'id' => $e->id,
                    'action' => $e->action,
                    'who' => $e->email,
                    'tenant' => null,
                    'tenantId' => null,
                    'ip' => $e->ip,
                    'agent' => $e->user_agent === null ? null : mb_substr((string) $e->user_agent, 0, 120),
                    'detail' => $this->detail($e->meta),
                    'at' => Carbon::parse($e->occurred_at)->toIso8601String(),
                ])->all(),
                'total' => $page->total(),
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function tenantBook(string $action, string $search): array
    {
        $actions = DB::table('audit_logs')->selectRaw('action, COUNT(*) AS total')->groupBy('action')->orderBy('action')
            ->pluck('total', 'action')->map(fn ($n): int => (int) $n)->all();

        $page = DB::table('audit_logs as a')
            ->join('tenants as t', 't.id', '=', 'a.tenant_id')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->when($action !== '', fn ($q) => $q->where('a.action', $action))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereRaw('LOWER(t.name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                ->orWhereRaw('LOWER(u.email) LIKE ?', ['%'.mb_strtolower($search).'%'])))
            ->orderByDesc('a.occurred_at')
            ->paginate(self::PER_PAGE, ['a.id', 'a.action', 'a.subject_type', 'a.changes', 'a.ip', 'a.occurred_at',
                't.id as tenant_id', 't.name as tenant', 'u.email'])
            ->withQueryString();

        return [
            'actions' => $actions,
            'entries' => [
                'data' => collect($page->items())->map(fn ($e): array => [
                    'id' => $e->id,
                    'action' => $e->action,
                    'who' => $e->email,
                    'tenant' => $e->tenant,
                    'tenantId' => $e->tenant_id,
                    'ip' => $e->ip,
                    'agent' => null,
                    'detail' => trim(class_basename((string) $e->subject_type).' '.($this->detail($e->changes) ?? '')),
                    'at' => Carbon::parse($e->occurred_at)->toIso8601String(),
                ])->all(),
                'total' => $page->total(),
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
            ],
        ];
    }

    /** JSON ayrıntının kısa, tek satırlık özeti. */
    private function detail(mixed $json): ?string
    {
        if ($json === null || $json === '') {
            return null;
        }

        $data = is_string($json) ? json_decode($json, true) : $json;
        if (! is_array($data) || $data === []) {
            return null;
        }

        return mb_substr((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 300);
    }
}
