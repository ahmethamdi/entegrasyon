<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Support\StripeChargeHistory;
use App\Http\Controllers\Controller;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Yönetim · ödemeler — abonelikler, Stripe tahsilatları, iadeler,
 * ödeme bildirimleri (webhook).
 *
 * Salt okur. Plan atama ve 14 gün güvencesi iadesi müşteri sayfasında
 * kalır (AdminController); burada para hareketi başlatan düğme yok.
 *
 * Aylık gelir: yalnız `active` Stripe abonelikleri, planın liste fiyatı
 * üzerinden. Shopify abonelikleri ayrı gösterilir (Shopify keser, payı
 * düşer, USD öder); deneme (`trialing`) gelire girmez.
 */
final class AdminPaymentController extends Controller
{
    public function index(Request $request, StripeChargeHistory $stripe): InertiaResponse
    {
        $withDemo = $request->boolean('demo');

        $data = TenantContext::runAsSystem(function () use ($withDemo): array {
            $tenantIds = DB::table('tenants')->when(! $withDemo, fn ($q) => $q->where('is_demo', false))->pluck('id')->all();

            $subscriptions = DB::table('subscriptions as s')
                ->join('tenants as t', 't.id', '=', 's.tenant_id')
                ->leftJoin('plans as p', 'p.code', '=', 's.plan_code')
                ->whereIn('s.tenant_id', $tenantIds)
                // Canlı olanlar üstte, sonra en yeni.
                ->orderByRaw("CASE WHEN s.status IN ('active','trialing','past_due') THEN 0 ELSE 1 END")
                ->orderByDesc('s.created_at')
                ->limit(200)
                ->get(['s.id', 't.id as tenant_id', 't.name as tenant', 't.is_demo', 's.provider', 's.plan_code', 'p.name as plan',
                    'p.price_monthly', 'p.currency', 'p.shopify_price_usd', 's.status', 's.started_at', 's.current_period_end',
                    's.cancel_at', 's.cancelled_at'])
                ->map(fn ($s): array => [
                    'id' => $s->id,
                    'tenantId' => $s->tenant_id,
                    'tenant' => $s->tenant,
                    'demo' => (bool) $s->is_demo,
                    'provider' => $s->provider,
                    'plan' => $s->plan ?? $s->plan_code,
                    'price' => $s->provider === 'shopify'
                        ? ['amount' => $s->shopify_price_usd === null ? null : (float) $s->shopify_price_usd, 'currency' => 'USD']
                        : ['amount' => $s->price_monthly === null ? null : (float) $s->price_monthly, 'currency' => $s->currency ?? 'TRY'],
                    'status' => $s->status,
                    'startedAt' => $this->iso($s->started_at),
                    'periodEnd' => $this->iso($s->current_period_end),
                    'cancelAt' => $this->iso($s->cancel_at),
                    'cancelledAt' => $this->iso($s->cancelled_at),
                ]);

            $live = $subscriptions->whereIn('status', Subscription::LIVE_STATUSES);
            $mrr = fn (string $provider) => $live->where('provider', $provider)->where('status', 'active')
                ->groupBy(fn ($s) => $s['price']['currency'])
                ->map(fn ($g): float => round($g->sum(fn ($s) => $s['price']['amount'] ?? 0), 2))
                ->all();

            $summary = [
                'active' => $live->where('status', 'active')->count(),
                'trialing' => $live->where('status', 'trialing')->count(),
                'pastDue' => $live->where('status', 'past_due')->count(),
                'cancelled30' => $subscriptions->whereNotNull('cancelledAt')
                    ->filter(fn ($s) => Carbon::parse($s['cancelledAt'])->gte(now()->subDays(30)))->count(),
                'mrrStripe' => $mrr('stripe'),
                'mrrShopify' => $mrr('shopify'),
            ];

            $refunds = DB::table('billing_refunds as r')
                ->join('tenants as t', 't.id', '=', 'r.tenant_id')
                ->whereIn('r.tenant_id', $tenantIds)
                ->orderByDesc('r.refunded_at')
                ->limit(50)
                ->get(['r.id', 't.id as tenant_id', 't.name as tenant', 'r.provider', 'r.amount', 'r.currency', 'r.full', 'r.guarantee', 'r.refunded_at'])
                ->map(fn ($r): array => [
                    'id' => $r->id,
                    'tenantId' => $r->tenant_id,
                    'tenant' => $r->tenant,
                    'provider' => $r->provider,
                    'amount' => (float) $r->amount,
                    'currency' => $r->currency,
                    'full' => (bool) $r->full,
                    'guarantee' => (bool) $r->guarantee,
                    'at' => $this->iso($r->refunded_at),
                ])->all();

            // Bildirimler kiracısızdır; işlenmemiş olan "ödeme oldu ama plan açılmadı" demektir.
            $webhooks = [
                'unprocessed' => DB::table('billing_webhook_events')->whereNull('processed_at')->where('received_at', '<', now()->subMinutes(5))->count(),
                'recent' => DB::table('billing_webhook_events')->orderByDesc('received_at')->limit(20)
                    ->get(['id', 'provider', 'type', 'received_at', 'processed_at', 'attempts'])
                    ->map(fn ($w): array => [
                        'id' => $w->id,
                        'provider' => $w->provider,
                        'type' => $w->type,
                        'receivedAt' => $this->iso($w->received_at),
                        'processedAt' => $this->iso($w->processed_at),
                        'attempts' => (int) $w->attempts,
                    ])->all(),
            ];

            $customers = DB::table('tenants')->whereIn('id', $tenantIds)->whereNotNull('billing_customer_ref')
                ->where('billing_customer_ref', '!=', '')->pluck('id', 'billing_customer_ref')->all();
            $names = DB::table('tenants')->whereIn('id', $tenantIds)->pluck('name', 'id')->all();

            return [
                'subscriptions' => $subscriptions->values()->all(),
                'summary' => $summary,
                'refunds' => $refunds,
                'webhooks' => $webhooks,
                'customers' => $customers,
                'names' => $names,
            ];
        });

        $charges = ['configured' => $stripe->isConfigured(), 'charges' => [], 'error' => null, 'fetchedAt' => null];
        if ($charges['configured'] && $data['customers'] !== []) {
            $history = $stripe->forCustomers($data['customers']);
            $charges['charges'] = array_map(
                fn (array $c): array => [...$c, 'tenant' => $data['names'][$c['tenantId']] ?? '?'],
                $history['charges'],
            );
            $charges['error'] = $history['error'];
            $charges['fetchedAt'] = $history['fetchedAt'];
        }

        return Inertia::render('Admin/Payments', [
            'withDemo' => $withDemo,
            'summary' => $data['summary'],
            'subscriptions' => $data['subscriptions'],
            'refunds' => $data['refunds'],
            'webhooks' => $data['webhooks'],
            'stripe' => [...$charges, 'customers' => count($data['customers'])],
        ]);
    }

    private function iso(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toIso8601String();
    }
}
