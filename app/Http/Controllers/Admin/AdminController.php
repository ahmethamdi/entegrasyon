<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Actions\AssignPlanManually;
use App\Domain\Billing\Actions\CreateCustomPlan;
use App\Domain\Billing\Actions\RefundGuarantee;
use App\Domain\Billing\Enums\QuotaMetric;
use App\Domain\Billing\Models\BillingRefund;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Channels\Certification\CertificationEvidence;
use App\Domain\Channels\Certification\CertificationStatus;
use App\Domain\Channels\Certification\ChannelCapability;
use App\Domain\Channels\Certification\ChannelCertification;
use App\Domain\Identity\Models\AdminAuditLog;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\PlatformStats;
use App\Domain\Identity\Support\SuperAdmin;
use App\Http\Controllers\Controller;
use App\Support\Analytics\VisitStats;
use App\Support\Observability\SystemHealth;
use App\Support\Site\ContactForm;
use App\Support\Site\Services;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Süper admin ekranları — platformu işletenin paneli.
 *
 * Rota `can:superAdmin` arkasında ve `tenant` ara katmanı YOKTUR: yönetici
 * tek bir kiracının içinde değil, hepsinin üstündedir. Bu yüzden her okuma
 * `runAsSystem()` içindedir; kiracı bağlamında koşsaydı listeler sessizce
 * tek kiracıya daralırdı.
 *
 * Yazan tek iş plan atamadır ve o da kiracının KENDİ bağlamında yapılır
 * (`AssignPlanManually` → `runFor`), denetim kaydı o kiracıya düşer.
 */
final class AdminController extends Controller
{
    public function dashboard(PlatformStats $stats, VisitStats $visits): InertiaResponse
    {
        return Inertia::render('Admin/Dashboard', [
            'stats' => $stats->summary(),
            // Çerezsiz ziyaret sayacı (6 Kas 2026) — tablo kiracısız, sistem
            // bağlamı gerekmez. Ayrı prop: huni kayıttan başlar, ziyaret ondan önce.
            'visits' => $visits->summary(),
        ]);
    }

    /** Sistem sağlığı — her açılışta canlı ölçüm (SystemHealth). */
    public function health(SystemHealth $health): InertiaResponse
    {
        return Inertia::render('Admin/Health', ['health' => $health->snapshot()]);
    }

    /**
     * Kullanıcılar — tüm hesaplar, firma üyelikleriyle.
     *
     * Süzgeçler "kaç kişi gerçekten kullanıyor" sorusunun parçalarıdır:
     * doğrulamamış, hiç giriş yapmamış, 30 gündür girmemiş, firmasız.
     */
    public function users(Request $request): InertiaResponse
    {
        $search = trim((string) $request->query('q', ''));
        $filter = (string) $request->query('filter', 'all');
        $filters = ['all', 'unverified', 'never', 'inactive', 'no_tenant'];
        if (! in_array($filter, $filters, true)) {
            $filter = 'all';
        }

        $apply = function ($query, string $name) {
            return match ($name) {
                'unverified' => $query->whereNull('u.email_verified_at'),
                'never' => $query->whereNull('u.last_login_at'),
                'inactive' => $query->whereNotNull('u.last_login_at')->where('u.last_login_at', '<', now()->subDays(30)),
                'no_tenant' => $query->whereNotExists(fn ($e) => $e->from('tenant_users as tu')->whereColumn('tu.user_id', 'u.id')),
                default => $query,
            };
        };

        [$page, $counts, $memberships] = TenantContext::runAsSystem(function () use ($search, $filter, $filters, $apply): array {
            $base = DB::table('users as u');

            if ($search !== '') {
                $like = '%'.mb_strtolower($search).'%';
                $base->where(fn ($q) => $q->whereRaw('LOWER(u.email) LIKE ?', [$like])->orWhereRaw('LOWER(u.name) LIKE ?', [$like]));
            }

            $counts = [];
            foreach ($filters as $name) {
                $counts[$name] = $apply(clone $base, $name)->count();
            }

            $page = $apply(clone $base, $filter)
                ->orderByDesc('u.created_at')
                ->paginate(50, ['u.id', 'u.name', 'u.email', 'u.email_verified_at', 'u.last_login_at', 'u.created_at', 'u.locale', 'u.two_factor_confirmed_at'])
                ->withQueryString();

            $ids = collect($page->items())->pluck('id')->all();

            $memberships = DB::table('tenant_users as tu')
                ->join('tenants as t', 't.id', '=', 'tu.tenant_id')
                ->whereIn('tu.user_id', $ids)
                ->orderBy('t.name')
                ->get(['tu.user_id', 't.id', 't.name', 't.is_demo', 'tu.role'])
                ->groupBy('user_id');

            return [$page, $counts, $memberships];
        });

        return Inertia::render('Admin/Users', [
            'search' => $search,
            'filter' => $filter,
            'counts' => $counts,
            'users' => [
                'data' => collect($page->items())->map(fn ($u): array => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'verified' => $u->email_verified_at !== null,
                    'createdAt' => Carbon::parse($u->created_at)->toIso8601String(),
                    'lastLoginAt' => $u->last_login_at === null ? null : Carbon::parse($u->last_login_at)->toIso8601String(),
                    'locale' => $u->locale,
                    'twoFactor' => $u->two_factor_confirmed_at !== null,
                    'superAdmin' => in_array(mb_strtolower((string) $u->email), SuperAdmin::emails(), true),
                    'tenants' => collect($memberships->get($u->id, []))->map(fn ($m): array => [
                        'id' => $m->id,
                        'name' => $m->name,
                        'role' => $m->role,
                        'demo' => (bool) $m->is_demo,
                    ])->values()->all(),
                ])->all(),
                'total' => $page->total(),
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
            ],
        ]);
    }

    /**
     * Doğrulama postasını yeniden gönderir — yalnız doğrulanmamış hesaba,
     * hesap başına 10 dakikada bir. Denetim kaydına düşer.
     */
    public function resendVerification(Request $request, string $user): RedirectResponse
    {
        /** @var User $model */
        $model = User::query()->findOrFail($user);

        if ($model->hasVerifiedEmail()) {
            return back()->withErrors(['verification' => __('Bu hesabın e-postası zaten doğrulanmış.')]);
        }

        if (! Cache::add('yonetim:verification-resend:'.$model->id, 1, 600)) {
            return back()->withErrors(['verification' => __('Bu hesaba az önce gönderildi. 10 dakika sonra tekrar dene.')]);
        }

        $model->sendEmailVerificationNotification();
        AdminAuditLog::record('user.verification_resent', $request, $request->user(), meta: ['target' => $model->email]);

        return back()->with('success', __(':email adresine doğrulama postası gönderildi.', ['email' => $model->email]));
    }

    public function tenants(Request $request): InertiaResponse
    {
        $search = trim((string) $request->query('q', ''));

        $page = TenantContext::runAsSystem(function () use ($search) {
            $query = DB::table('tenants as t')
                ->select([
                    't.id', 't.name', 't.created_at',
                    DB::raw('(SELECT u.email FROM tenant_users tu JOIN users u ON u.id = tu.user_id WHERE tu.tenant_id = t.id ORDER BY tu.created_at LIMIT 1) AS owner_email'),
                    DB::raw('(SELECT MAX(u.last_login_at) FROM tenant_users tu JOIN users u ON u.id = tu.user_id WHERE tu.tenant_id = t.id) AS last_login_at'),
                    DB::raw('(SELECT COUNT(*) FROM channel_connections c WHERE c.tenant_id = t.id AND c.connected_at IS NOT NULL AND c.status IN (\'active\', \'pending\')) AS channels'),
                    DB::raw('(SELECT COUNT(*) FROM products p WHERE p.tenant_id = t.id) AS products'),
                    DB::raw('(SELECT COUNT(*) FROM orders o WHERE o.tenant_id = t.id AND o.placed_at >= NOW() - INTERVAL \'30 days\') AS orders30'),
                    DB::raw('(SELECT s.plan_code FROM subscriptions s WHERE s.tenant_id = t.id AND s.status IN (\'active\', \'trialing\') ORDER BY s.created_at DESC LIMIT 1) AS plan_code'),
                ])
                ->orderByDesc('t.created_at');

            if ($search !== '') {
                $like = '%'.mb_strtolower($search).'%';
                $query->where(fn ($q) => $q
                    ->whereRaw('LOWER(t.name) LIKE ?', [$like])
                    ->orWhereExists(fn ($e) => $e->from('tenant_users as tu')
                        ->join('users as u', 'u.id', '=', 'tu.user_id')
                        ->whereColumn('tu.tenant_id', 't.id')
                        ->whereRaw('LOWER(u.email) LIKE ?', [$like])));
            }

            return $query->paginate(25)->withQueryString();
        });

        $planNames = TenantContext::runAsSystem(fn () => Plan::query()->pluck('name', 'code'));

        return Inertia::render('Admin/Tenants', [
            'search' => $search,
            'tenants' => [
                'data' => collect($page->items())->map(fn ($t): array => [
                    'id' => $t->id,
                    'name' => $t->name,
                    'ownerEmail' => $t->owner_email,
                    'createdAt' => Carbon::parse($t->created_at)->toIso8601String(),
                    'lastLoginAt' => $t->last_login_at === null ? null : Carbon::parse($t->last_login_at)->toIso8601String(),
                    'channels' => (int) $t->channels,
                    'products' => (int) $t->products,
                    'orders30' => (int) $t->orders30,
                    'plan' => $t->plan_code === null ? null : ($planNames[$t->plan_code] ?? $t->plan_code),
                ])->all(),
                'total' => $page->total(),
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
            ],
        ]);
    }

    public function showTenant(string $tenant, RefundGuarantee $guarantee): InertiaResponse
    {
        return Inertia::render('Admin/TenantShow', TenantContext::runAsSystem(function () use ($tenant, $guarantee): array {
            $model = Tenant::query()->findOrFail($tenant);

            $users = DB::table('tenant_users as tu')
                ->join('users as u', 'u.id', '=', 'tu.user_id')
                ->where('tu.tenant_id', $model->id)
                ->orderBy('tu.created_at')
                ->get(['u.name', 'u.email', 'u.email_verified_at', 'u.last_login_at', 'tu.role'])
                ->map(fn ($u): array => [
                    'name' => $u->name,
                    'email' => $u->email,
                    'verified' => $u->email_verified_at !== null,
                    'role' => $u->role,
                    'lastLoginAt' => $u->last_login_at === null ? null : Carbon::parse($u->last_login_at)->toIso8601String(),
                ])->all();

            $connections = DB::table('channel_connections as c')
                ->leftJoin('channel_types as t', 't.code', '=', 'c.channel_type_code')
                ->where('c.tenant_id', $model->id)
                ->orderBy('c.created_at')
                ->get(['c.label', 'c.channel_type_code', 't.name as type_name', 'c.status', 'c.health_status', 'c.last_error', 'c.connected_at'])
                ->map(fn ($c): array => [
                    'label' => $c->label,
                    'channel' => $c->type_name ?? $c->channel_type_code,
                    'status' => $c->status,
                    'health' => $c->health_status,
                    'lastError' => $c->last_error === null ? null : mb_substr((string) $c->last_error, 0, 300),
                    'connected' => $c->connected_at !== null,
                ])->all();

            $subscriptions = Subscription::query()
                ->withoutGlobalScopes()
                ->where('tenant_id', $model->id)
                ->orderByDesc('created_at')
                ->limit(10)
                ->get()
                ->map(fn (Subscription $s): array => [
                    'plan' => $s->plan_code,
                    'status' => $s->status,
                    'provider' => $s->provider,
                    'startedAt' => $s->started_at?->toIso8601String(),
                    'endsAt' => $s->current_period_end?->toIso8601String(),
                ])->all();

            return [
                'tenant' => [
                    'id' => $model->id,
                    'name' => $model->name,
                    'createdAt' => $model->created_at?->toIso8601String(),
                ],
                'users' => $users,
                'connections' => $connections,
                'subscriptions' => $subscriptions,
                'usage' => [
                    'products' => DB::table('products')->where('tenant_id', $model->id)->count(),
                    'channels' => DB::table('channel_connections')->where('tenant_id', $model->id)->whereNotNull('connected_at')->whereIn('status', ['active', 'pending'])->count(),
                    'orders30' => DB::table('orders')->where('tenant_id', $model->id)->where('placed_at', '>=', now()->subDays(30))->count(),
                ],
                'plans' => $this->planOptions(),
                // S14 · 14 gün iade güvencesi: uygun mu, değilse neden.
                'refundGuarantee' => (function () use ($guarantee, $model): array {
                    $check = $guarantee->eligibility($model->id);

                    return ['eligible' => $check['eligible'], 'reason' => $check['reason'], 'deadline' => $check['deadline']];
                })(),
                'refunds' => BillingRefund::withoutGlobalScopes()
                    ->where('tenant_id', $model->id)
                    ->orderByDesc('refunded_at')
                    ->limit(10)
                    ->get()
                    ->map(fn (BillingRefund $r): array => [
                        'amount' => (string) $r->amount,
                        'currency' => $r->currency,
                        'full' => $r->full,
                        'guarantee' => $r->guarantee,
                        'at' => $r->refunded_at?->toIso8601String(),
                    ])->all(),
            ];
        }));
    }

    /**
     * S14 · 14 gün iade güvencesi — PARA İADESİ YAPAR (Stripe), aboneliği
     * keser, planı hemen ücretsize düşürür. Yalnız süper admin (rota grubu).
     */
    public function refundGuarantee(Request $request, string $tenant, RefundGuarantee $guarantee): RedirectResponse
    {
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => __('İadeyi onaylaman gerekiyor.')]);

        $model = TenantContext::runAsSystem(fn () => Tenant::query()->findOrFail($tenant));

        try {
            $record = $guarantee->run($model->id, $request->user()?->id);
        } catch (\Throwable $e) {
            report($e);

            return redirect("/yonetim/tenants/{$model->id}")->withErrors(['refund' => $e->getMessage()]);
        }

        AdminAuditLog::record(AdminAuditLog::REFUND_ISSUED, $request, $request->user(), meta: [
            'tenant_id' => $model->id,
            'tenant' => $model->name,
            'amount' => (string) $record->amount,
            'currency' => $record->currency,
        ]);

        return redirect("/yonetim/tenants/{$model->id}")->with('success', __(':amount :currency iade edildi; :tenant ücretsiz plana geçti.', [
            'amount' => (string) $record->amount,
            'currency' => $record->currency,
            'tenant' => $model->name,
        ]));
    }

    public function assignPlan(Request $request, string $tenant, AssignPlanManually $assign): RedirectResponse
    {
        $validated = $request->validate([
            'plan_code' => ['required', 'string'],
            'ends_at' => ['nullable', 'date', 'after:today'],
        ]);

        [$model, $plan] = TenantContext::runAsSystem(fn (): array => [
            Tenant::query()->findOrFail($tenant),
            Plan::query()->findOrFail($validated['plan_code']),
        ]);

        $assign->run(
            $model,
            $plan,
            empty($validated['ends_at']) ? null : Carbon::parse($validated['ends_at'])->endOfDay(),
            $request->user()?->id,
        );

        AdminAuditLog::record(AdminAuditLog::PLAN_ASSIGNED, $request, $request->user(), meta: [
            'tenant_id' => $model->id,
            'tenant' => $model->name,
            'plan' => $plan->code,
            'ends_at' => $validated['ends_at'] ?? null,
        ]);

        return redirect("/yonetim/tenants/{$model->id}")->with('success', __(':plan planı :tenant için atandı.', [
            'plan' => $plan->name,
            'tenant' => $model->name,
        ]));
    }

    /**
     * S15 · kanal × yetenek sertifikasyon matrisi + son 24 saat hataları.
     * Durum adları yalnız burada (yönetim) görünür; satıcı sade liste görür.
     */
    public function certification(ChannelCertification $certification): InertiaResponse
    {
        $names = $certification->names();
        $errors = $certification->errorsLast24h();

        $rows = [];
        foreach ($certification->matrix() as $channel => $cells) {
            $rows[] = [
                'code' => $channel,
                'name' => $names[$channel] ?? $channel,
                'errors' => $errors[$channel] ?? ['api_errors' => 0, 'dead_operations' => 0],
                'cells' => array_map(fn (array $cell): array => [
                    'status' => $cell['status']->value,
                    'tests' => $cell['tests'],
                    'evidence' => $cell['evidence'],
                    'note' => $cell['note'],
                ], $cells),
            ];
        }

        return Inertia::render('Admin/Certification', [
            'capabilities' => array_map(fn (ChannelCapability $c): array => ['key' => $c->value, 'label' => $c->label()], ChannelCapability::cases()),
            'statuses' => array_map(fn (CertificationStatus $s): array => ['key' => $s->value, 'label' => $s->label()], CertificationStatus::cases()),
            'rows' => $rows,
            'services' => array_map(fn (array $s): array => ['service' => $s['service'], 'status' => $s['status']->value, 'date' => $s['date'], 'evidence' => $s['evidence']], CertificationEvidence::services()),
        ]);
    }

    /**
     * Site sprint 1 · iletişim formu gönderimleri — en yeni üstte.
     * Platform tablosu (kiracısız); `mailed_at` boşsa posta gitmemiştir.
     */
    public function contactMessages(): InertiaResponse
    {
        $page = DB::table('contact_messages')->orderByDesc('created_at')->paginate(50);

        return Inertia::render('Admin/ContactMessages', [
            'messages' => [
                'data' => collect($page->items())->map(fn ($m): array => [
                    'id' => $m->id,
                    'name' => $m->name,
                    'email' => $m->email,
                    'phone' => $m->phone,
                    'topic' => ContactForm::topicLabel($m->topic),
                    'service' => $m->service === null ? null : (Services::find($m->service)['title'] ?? $m->service),
                    'message' => $m->message,
                    'mailed' => $m->mailed_at !== null,
                    'createdAt' => Carbon::parse($m->created_at)->toIso8601String(),
                ])->all(),
                'total' => $page->total(),
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
            ],
        ]);
    }

    public function plans(): InertiaResponse
    {
        return Inertia::render('Admin/Plans', ['plans' => $this->planOptions(withCounts: true)]);
    }

    public function storePlan(Request $request, CreateCustomPlan $create): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'price_monthly' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'currency' => ['required', 'in:TRY,EUR,USD'],
            'max_products' => ['nullable', 'integer', 'min:1'],
            'max_channels' => ['nullable', 'integer', 'min:1'],
        ]);

        $plan = $create->run(
            $validated['name'],
            (string) $validated['price_monthly'],
            $validated['currency'],
            isset($validated['max_products']) ? (int) $validated['max_products'] : null,
            isset($validated['max_channels']) ? (int) $validated['max_channels'] : null,
        );

        AdminAuditLog::record(AdminAuditLog::PLAN_CREATED, $request, $request->user(), meta: [
            'plan' => $plan->code,
            'name' => $plan->name,
            'price_monthly' => (string) $validated['price_monthly'],
            'currency' => $validated['currency'],
        ]);

        return redirect('/yonetim/plans')->with('success', __(':plan oluşturuldu. Müşteri sayfasından atayabilirsin.', ['plan' => $plan->name]));
    }

    /** @return list<array<string, mixed>> */
    private function planOptions(bool $withCounts = false): array
    {
        return TenantContext::runAsSystem(function () use ($withCounts): array {
            $counts = $withCounts
                ? Subscription::query()->withoutGlobalScopes()
                    ->whereIn('status', Subscription::ACTIVE_STATUSES)
                    ->groupBy('plan_code')
                    // Takma ad ŞART: Postgres `COUNT(*)` sütununu `count` diye
                    // döndürür, pluck `COUNT(*)` adını bulamayıp 500 veriyordu
                    // (canlıda 4 Ara 2026). Testte abonelik yokken görünmüyordu.
                    ->selectRaw('plan_code, COUNT(*) AS tenants')
                    ->pluck('tenants', 'plan_code')
                : collect();

            return Plan::query()->orderBy('is_public', 'desc')->orderBy('price_monthly')->get()
                ->map(fn (Plan $p): array => [
                    'code' => $p->code,
                    'name' => $p->name,
                    'price' => (string) $p->price_monthly,
                    'currency' => $p->currency,
                    'isPublic' => $p->is_public,
                    'maxProducts' => $p->limitFor(QuotaMetric::PRODUCTS),
                    'maxChannels' => $p->limitFor(QuotaMetric::CHANNELS),
                    'tenants' => (int) ($counts[$p->code] ?? 0),
                ])->all();
        });
    }
}
