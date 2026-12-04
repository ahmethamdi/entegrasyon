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
 * Yönetim · siparişler ve faturalar — bütün kiracılar.
 *
 * "Satıcılar gerçekten satış yapıyor mu, faturalar kesiliyor mu" sorusu
 * için: 30 günlük özet, müşteri bazında tablo, başarısız faturalar ve
 * son siparişler. Salt okur; fatura yeniden deneme satıcı ekranındadır.
 *
 * Demo kiracıları varsayılan olarak DIŞARIDA: demo kurulumu her deploy'da
 * sipariş üretir ve gerçek rakamı şişirir. `demo=1` ile dahil edilir.
 *
 * Müşteri bilgisi (`customer_ref`) şifrelidir ve burada hiç okunmaz.
 *
 * Tutarlar para birimine göre ayrı toplanır; TRY ile EUR toplanmaz.
 */
final class AdminOrderController extends Controller
{
    private const CANCELLED = ['cancelled', 'superseded'];

    public function index(Request $request): InertiaResponse
    {
        $search = trim((string) $request->query('q', ''));
        $withDemo = $request->boolean('demo');

        $props = TenantContext::runAsSystem(function () use ($search, $withDemo): array {
            $since30 = now()->subDays(30);
            $since7 = now()->subDays(7);

            $tenants = DB::table('tenants as t')
                ->when(! $withDemo, fn ($q) => $q->where('t.is_demo', false))
                ->when($search !== '', fn ($q) => $q->whereRaw('LOWER(t.name) LIKE ?', ['%'.mb_strtolower($search).'%']));

            $tenantIds = (clone $tenants)->pluck('t.id')->all();

            $orders = fn () => DB::table('orders as o')->whereIn('o.tenant_id', $tenantIds);
            $live = fn ($q) => $q->where(fn ($w) => $w->whereNull('o.state')->orWhereNotIn('o.state', self::CANCELLED));
            // Sipariş zamanı kanalın verdiği an; yoksa bize düştüğü an.
            $at = 'COALESCE(o.placed_at, o.created_at)';

            $summary = [
                'orders30' => $live($orders())->whereRaw("$at >= ?", [$since30])->count(),
                'orders7' => $live($orders())->whereRaw("$at >= ?", [$since7])->count(),
                'cancelled30' => $orders()->whereIn('o.state', self::CANCELLED)->whereRaw("$at >= ?", [$since30])->count(),
                'revenue30' => $live($orders())->whereRaw("$at >= ?", [$since30])
                    ->selectRaw('o.currency, SUM(o.grand_total) AS total')
                    ->groupBy('o.currency')
                    ->pluck('total', 'currency')
                    ->map(fn ($v): float => round((float) $v, 2))
                    ->all(),
                'sellingTenants30' => $live($orders())->whereRaw("$at >= ?", [$since30])->distinct()->count('o.tenant_id'),
                'invoicesIssued30' => DB::table('invoices')->whereIn('tenant_id', $tenantIds)->where('status', 'issued')->where('issued_at', '>=', $since30)->count(),
                'invoicesFailed' => DB::table('invoices')->whereIn('tenant_id', $tenantIds)->where('status', 'failed')->count(),
                'invoicesStuck' => DB::table('invoices')->whereIn('tenant_id', $tenantIds)->whereIn('status', ['pending', 'issuing'])->where('updated_at', '<', now()->subHour())->count(),
            ];

            $perTenant = $orders()
                ->selectRaw('o.tenant_id')
                ->selectRaw('COUNT(*) AS total')
                ->selectRaw("SUM(CASE WHEN $at >= ? AND (o.state IS NULL OR o.state NOT IN ('cancelled','superseded')) THEN 1 ELSE 0 END) AS last30", [$since30])
                ->selectRaw("SUM(CASE WHEN $at >= ? AND (o.state IS NULL OR o.state NOT IN ('cancelled','superseded')) THEN 1 ELSE 0 END) AS last7", [$since7])
                ->selectRaw("SUM(CASE WHEN o.state = 'awaiting_shipment' THEN 1 ELSE 0 END) AS awaiting")
                ->selectRaw("MAX($at) AS last_at")
                ->groupBy('o.tenant_id')
                ->get()
                ->keyBy('tenant_id');

            $revenue = $live($orders())->whereRaw("$at >= ?", [$since30])
                ->selectRaw('o.tenant_id, o.currency, SUM(o.grand_total) AS total')
                ->groupBy('o.tenant_id', 'o.currency')
                ->get()
                ->groupBy('tenant_id');

            $invoices = DB::table('invoices')->whereIn('tenant_id', $tenantIds)
                ->selectRaw('tenant_id')
                ->selectRaw("SUM(CASE WHEN status = 'issued' THEN 1 ELSE 0 END) AS issued")
                ->selectRaw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed")
                ->groupBy('tenant_id')
                ->get()
                ->keyBy('tenant_id');

            $invoiceAccounts = DB::table('invoice_accounts')->whereIn('tenant_id', $tenantIds)->pluck('status', 'tenant_id');

            $rows = (clone $tenants)->orderBy('t.name')->get(['t.id', 't.name', 't.is_demo'])
                ->map(function ($t) use ($perTenant, $revenue, $invoices, $invoiceAccounts): array {
                    $o = $perTenant->get($t->id);
                    $i = $invoices->get($t->id);

                    return [
                        'id' => $t->id,
                        'name' => $t->name,
                        'demo' => (bool) $t->is_demo,
                        'total' => (int) ($o->total ?? 0),
                        'last30' => (int) ($o->last30 ?? 0),
                        'last7' => (int) ($o->last7 ?? 0),
                        'awaiting' => (int) ($o->awaiting ?? 0),
                        'lastAt' => $this->iso($o->last_at ?? null),
                        'revenue30' => collect($revenue->get($t->id, []))
                            ->mapWithKeys(fn ($r): array => [$r->currency => round((float) $r->total, 2)])->all(),
                        'invoicesIssued' => (int) ($i->issued ?? 0),
                        'invoicesFailed' => (int) ($i->failed ?? 0),
                        'invoiceAccount' => $invoiceAccounts[$t->id] ?? null,
                    ];
                })
                // Satış yapan önde: önce son 30 gün, sonra toplam.
                ->sortBy([['last30', 'desc'], ['total', 'desc'], ['name', 'asc']])
                ->values()
                ->all();

            $failedInvoices = DB::table('invoices as i')
                ->join('tenants as t', 't.id', '=', 'i.tenant_id')
                ->join('orders as o', 'o.id', '=', 'i.order_id')
                ->whereIn('i.tenant_id', $tenantIds)
                ->where(fn ($q) => $q->where('i.status', 'failed')->orWhere('i.upload_status', 'failed')
                    ->orWhere(fn ($q) => $q->whereIn('i.status', ['pending', 'issuing'])->where('i.updated_at', '<', now()->subHour())))
                ->orderByDesc('i.updated_at')
                ->limit(50)
                ->get(['i.id', 't.id as tenant_id', 't.name as tenant', 'o.external_number', 'o.external_id', 'i.provider', 'i.kind',
                    'i.status', 'i.attempts', 'i.error', 'i.upload_status', 'i.upload_error', 'i.updated_at'])
                ->map(fn ($i): array => [
                    'id' => $i->id,
                    'tenantId' => $i->tenant_id,
                    'tenant' => $i->tenant,
                    'order' => $i->external_number ?? $i->external_id,
                    'provider' => $i->provider,
                    'kind' => $i->kind,
                    'status' => $i->status,
                    'attempts' => (int) $i->attempts,
                    'error' => $this->short($i->error),
                    'uploadStatus' => $i->upload_status,
                    'uploadError' => $this->short($i->upload_error),
                    'updatedAt' => $this->iso($i->updated_at),
                ])->all();

            $recent = DB::table('orders as o')
                ->join('tenants as t', 't.id', '=', 'o.tenant_id')
                ->join('channel_connections as c', 'c.id', '=', 'o.channel_connection_id')
                ->leftJoin('channel_types as ct', 'ct.code', '=', 'c.channel_type_code')
                ->whereIn('o.tenant_id', $tenantIds)
                ->orderByRaw("$at DESC")
                ->limit(50)
                ->get(['o.id', 't.id as tenant_id', 't.name as tenant', 'ct.name as channel', 'c.channel_type_code',
                    'o.external_number', 'o.external_id', 'o.state', 'o.status', 'o.currency', 'o.grand_total',
                    DB::raw("$at AS at")]);

            // Satış faturası alt sorguyla: (sipariş, tür, ref) benzersiz, aynı
            // siparişte birden çok satış satırı olabilir; birleştirme satırı çoğaltırdı.
            $invoiceStatus = DB::table('invoices')
                ->whereIn('order_id', $recent->pluck('id')->all())
                ->where('kind', 'sale')
                ->orderBy('updated_at')
                ->pluck('status', 'order_id');

            $recent = $recent
                ->map(fn ($o): array => [
                    'id' => $o->id,
                    'tenantId' => $o->tenant_id,
                    'tenant' => $o->tenant,
                    'channel' => $o->channel ?? $o->channel_type_code,
                    'number' => $o->external_number ?? $o->external_id,
                    'state' => $o->state,
                    'rawStatus' => $o->status,
                    'currency' => $o->currency,
                    'total' => round((float) $o->grand_total, 2),
                    'at' => $this->iso($o->at),
                    'invoice' => $invoiceStatus[$o->id] ?? null,
                ])->all();

            return compact('summary', 'rows', 'failedInvoices', 'recent');
        });

        return Inertia::render('Admin/Orders', [
            'search' => $search,
            'withDemo' => $withDemo,
            ...$props,
        ]);
    }

    private function short(?string $text): ?string
    {
        return $text === null ? null : mb_substr($text, 0, 300);
    }

    private function iso(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toIso8601String();
    }
}
