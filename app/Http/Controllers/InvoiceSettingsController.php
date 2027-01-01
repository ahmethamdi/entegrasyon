<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Channels\Contracts\SupportsInvoiceData;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Identity\Actions\RecordAuditLog;
use App\Domain\Identity\Enums\AuditAction;
use App\Domain\Invoicing\Exceptions\InvoiceProviderException;
use App\Domain\Invoicing\Models\InvoiceAccount;
use App\Domain\Invoicing\Providers\Nilvera\NilveraClient;
use App\Domain\Invoicing\Providers\Parasut\ParasutApp;
use App\Domain\Invoicing\Providers\Parasut\ParasutAuth;
use App\Domain\Invoicing\Providers\Parasut\ParasutClient;
use App\Domain\Invoicing\Providers\Uyumsoft\UyumsoftClient;
use App\Domain\Invoicing\Support\ErpEndpoint;
use App\Domain\Invoicing\Support\ErpProviders;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Fatura ve muhasebe ayarları — entegratör hesabını bağlama (Nilvera,
 * Paraşüt ya da satıcının şirket içi ERP'si: Logo, Mikro), firma ve seri, kip (e-belge / yalnız muhasebe), otomatik
 * aktarım, tahsilat hesapları.
 *
 * NİLVERA: satıcı Nilvera portalında kendi API anahtarını üretir ve buraya
 * yapıştırır. 34Pazar'ın uygulama anahtarına gerek YOKTUR — bu yüzden
 * Nilvera her kurulumda açıktır; Paraşüt yalnız sunucuda uygulama
 * tanımlıysa (`ParasutApp::configured`). Kip ve tahsilat Nilvera'da yoktur
 * (muhasebe tutmaz, `InvoiceAccount::keepsBooks`).
 *
 * ⚠️ KOMİSYON VE KARGO GİDERİ BURADAN AKTARILMAZ: Trendyol onları aylık
 * e-fatura olarak keser ve fatura Paraşüt'ün gelen kutusuna kendiliğinden
 * düşer; sipariş başına da yazılsaydı gider iki kez sayılırdı
 * (`ParasutInvoiceProvider` başlığı).
 *
 * OAuth iskeleti Etsy'ninkiyle aynıdır (`EtsyOAuthController`): yönlendirme
 * POST (yan etkisi var: oturuma tek kullanımlık `state` yazar), callback
 * GET (biçimi Paraşüt belirler), `state` doğrulaması HER ŞEYDEN ÖNCE —
 * doğrulanmasaydı saldırgan kendi yetkilendirme kodunu kurbanın oturumuna
 * sokar ve kurbanın faturaları SALDIRGANIN Paraşüt firmasına kesilirdi.
 *
 * Token'lar `InvoiceAccount::credentials`'ta ŞİFRELİ durur ve ekrana
 * yalnız durum, firma adı ve seri gider.
 */
final class InvoiceSettingsController extends Controller
{
    private const SESSION_STATE = 'parasut.oauth.state';

    public function __construct(private readonly RecordAuditLog $audit) {}

    public function index(): InertiaResponse
    {
        $account = InvoiceAccount::query()->first();

        [$ledgerAccounts, $ledgerError] = $account !== null && $account->isUsable() && $account->keepsBooks()
            ? $this->ledgerAccountsForScreen($account)
            : [[], null];

        return Inertia::render('Settings/Invoicing', [
            'available' => ParasutApp::configured(),
            'uyumsoftAvailable' => InvoiceAccount::isOffered(InvoiceAccount::PROVIDER_UYUMSOFT),
            // Şirket içi ERP'ler — yalnız sunulanlar (`ErpProviders::offered`).
            'erpProviders' => array_map(fn (string $code): array => [
                'code' => $code,
                'name' => InvoiceAccount::nameOf($code),
                'unverified' => in_array($code, InvoiceAccount::UNVERIFIED, true),
                'fields' => array_map(fn (array $f): array => [
                    'name' => $f['name'], 'label' => $f['label'], 'type' => $f['type'], 'required' => $f['required'], 'help' => $f['help'] ?? null,
                ], ErpProviders::fields($code)),
            ], ErpProviders::offered()),
            'account' => $account === null ? null : [
                'provider' => $account->provider,
                'providerName' => $account->providerName(),
                'keepsBooks' => $account->keepsBooks(),
                'isErp' => $account->isErp(),
                'unverified' => in_array($account->provider, InvoiceAccount::UNVERIFIED, true),
                // ERP'nin ekranda okunan ayarları (cari kodu, birim) — kimlik DEĞİL.
                'erpSettings' => $account->isErp() ? array_values(array_filter(array_map(
                    fn (array $f): ?array => $f['store'] === 'settings' && $account->setting($f['name']) !== null
                        ? ['label' => $f['label'], 'value' => $account->setting($f['name'])]
                        : null,
                    ErpProviders::fields($account->provider),
                ))) : [],
                'environment' => $account->setting(InvoiceAccount::SETTING_ENVIRONMENT),
                'credits' => $account->provider === InvoiceAccount::PROVIDER_NILVERA && $account->isUsable() ? $this->nilveraCredits($account) : null,
                'status' => $account->status,
                'companyId' => $account->company_id,
                'companyName' => $account->company_name,
                'companies' => array_values((array) ($account->settings['companies'] ?? [])),
                'invoiceSeries' => $account->setting(InvoiceAccount::SETTING_SERIES),
                'lastError' => $account->last_error,
                'mode' => $account->mode(),
                'autoIssue' => $account->autoIssue(),
                'autoIssueSince' => $account->autoIssueSince()?->toIso8601String(),
                'paymentAccounts' => (object) array_filter(
                    (array) ($account->settings[InvoiceAccount::SETTING_PAYMENT_ACCOUNTS] ?? []),
                    static fn (mixed $v): bool => is_scalar($v) && (string) $v !== '',
                ),
            ],
            'channels' => $this->invoicingChannels(),
            'ledgerAccounts' => $ledgerAccounts,
            'ledgerAccountsError' => $ledgerError,
        ]);
    }

    /**
     * Nilvera'ya API anahtarıyla bağlanır — anahtar KAYDEDİLMEDEN önce
     * denenir (`general/Company`): yanlış ya da süresi dolmuş anahtar
     * kaydedilseydi hata ancak ilk faturada, satıcının görmediği bir işte
     * çıkardı. Firmanın unvanı ve VKN'si Nilvera'dan okunur, elle girilmez.
     *
     * Anahtar `credentials`'ta ŞİFRELİ durur, ekrana geri dönmez.
     */
    public function connectNilvera(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'api_key' => ['required', 'string', 'min:16', 'max:512', 'regex:/^[A-Za-z0-9._\-]+$/'],
            'environment' => ['required', 'string', Rule::in([InvoiceAccount::ENVIRONMENT_LIVE, InvoiceAccount::ENVIRONMENT_TEST])],
        ]);

        try {
            $company = NilveraClient::probe($validated['api_key'], $validated['environment']);
        } catch (InvoiceProviderException $e) {
            Log::warning('nilvera.connect_failed', ['class' => $e->class->value]);

            throw ValidationException::withMessages(['api_key' => __('Nilvera anahtarı doğrulanamadı: :reason', ['reason' => $e->getMessage()])]);
        }

        $taxNumber = trim((string) ($company['TaxNumber'] ?? ''));
        $name = trim((string) ($company['Name'] ?? ''));

        if ($taxNumber === '') {
            throw ValidationException::withMessages(['api_key' => __('Nilvera bu anahtar için firma bilgisi döndürmedi.')]);
        }

        $this->saveEDocumentAccount($request, InvoiceAccount::PROVIDER_NILVERA, ['api_key' => $validated['api_key']], $validated['environment'], $taxNumber, $name);

        return $this->back(__('Nilvera bağlandı.'));
    }

    /**
     * Uyumsoft'a web servis kullanıcı adı ve şifresiyle bağlanır — kimlik
     * KAYDEDİLMEDEN önce denenir (`WhoAmI`), firma oradan okunur. Gerçek
     * hesapta denenmediği sürece yalnız pilotta açıktır (`isOffered`).
     */
    public function connectUyumsoft(Request $request): RedirectResponse
    {
        abort_unless(InvoiceAccount::isOffered(InvoiceAccount::PROVIDER_UYUMSOFT), 404);

        $validated = $request->validate([
            'username' => ['required', 'string', 'max:128'],
            'password' => ['required', 'string', 'max:128'],
            'environment' => ['required', 'string', Rule::in([InvoiceAccount::ENVIRONMENT_LIVE, InvoiceAccount::ENVIRONMENT_TEST])],
        ]);

        try {
            $company = UyumsoftClient::probe($validated['username'], $validated['password'], $validated['environment']);
        } catch (InvoiceProviderException $e) {
            Log::warning('uyumsoft.connect_failed', ['class' => $e->class->value]);

            throw ValidationException::withMessages(['uyumsoft' => $e->getMessage()]);
        }

        $this->saveEDocumentAccount(
            $request,
            InvoiceAccount::PROVIDER_UYUMSOFT,
            ['username' => $validated['username'], 'password' => $validated['password']],
            $validated['environment'],
            $company['vkn'],
            $company['name'],
        );

        return $this->back(__('Uyumsoft bağlandı.'));
    }

    /**
     * Yalnız e-belge kesen entegratörün (Nilvera, Uyumsoft) hesabı.
     *
     * @param  array<string, string>  $credentials
     */
    private function saveEDocumentAccount(Request $request, string $provider, array $credentials, string $environment, string $taxNumber, string $name): void
    {
        $name = $name !== '' ? $name : $taxNumber;
        $account = InvoiceAccount::query()->firstOrNew(['tenant_id' => TenantContext::idOrFail()]);

        // Başka entegratörden geçişte eski ayarlar (Paraşüt firmaları,
        // tahsilat eşlemesi, seri) TAŞINMAZ: burada anlamları yok.
        $previous = $account->provider === $provider ? ($account->settings ?? []) : [];

        $account->forceFill([
            'provider' => $provider,
            'credentials' => $credentials,
            'token_expires_at' => null,
            'company_id' => $taxNumber,
            'company_name' => $name,
            'settings' => [
                ...$previous,
                InvoiceAccount::SETTING_ENVIRONMENT => $environment,
                'companies' => [['id' => $taxNumber, 'name' => $name]],
            ],
            'status' => InvoiceAccount::STATUS_CONNECTED,
            'last_error' => null,
        ])->save();

        $this->audit->run(
            action: AuditAction::INVOICE_ACCOUNT_CONNECTED,
            subjectType: 'invoice_accounts',
            subjectId: $account->id,
            changes: ['provider' => $provider, 'company_id' => $taxNumber, 'environment' => $environment],
            userId: $request->user()?->id,
        );
    }

    /**
     * Satıcının şirket içi ERP'sine (Logo, Mikro) bağlanır — kimlik KAYDEDİLMEDEN
     * önce ERP'de denenir (token): yanlış şifre ya da dışarıya açık olmayan
     * sunucu ilk siparişte, satıcının görmediği bir işte çıkmasın.
     *
     * Adres SSRF süzgecinden geçer (`ErpEndpoint`): https + 443, iç ağ yok.
     * Kimlik `credentials`'ta ŞİFRELİ, ekrana dönmez; cari kodu ve birim
     * `settings`'te (ekranda okunur).
     */
    public function connectErp(Request $request, string $provider, ErpEndpoint $http): RedirectResponse
    {
        abort_unless(in_array($provider, ErpProviders::offered(), true), 404);

        $validated = $request->validate(ErpProviders::rules($provider));
        $credentials = [];
        $erpSettings = [];

        foreach (ErpProviders::fields($provider) as $field) {
            $value = trim((string) ($validated[$field['name']] ?? ''));

            if ($field['store'] === 'credentials') {
                $credentials[$field['name']] = $field['name'] === 'password' ? (string) ($validated[$field['name']] ?? '') : $value;
            } elseif ($value !== '') {
                $erpSettings[$field['name']] = $value;
            }
        }

        try {
            $credentials = ErpProviders::probe($provider, $credentials, $http, $erpSettings);
        } catch (InvoiceProviderException $e) {
            Log::warning('erp.connect_failed', ['provider' => $provider, 'class' => $e->class->value]);

            throw ValidationException::withMessages(['erp' => __(':provider bağlantısı doğrulanamadı: :reason', ['provider' => InvoiceAccount::nameOf($provider), 'reason' => $e->getMessage()])]);
        }

        $account = InvoiceAccount::query()->firstOrNew(['tenant_id' => TenantContext::idOrFail()]);

        // Başka entegratörden geçişte eski ayarlar TAŞINMAZ (Nilvera kuralı).
        $previous = $account->provider === $provider ? ($account->settings ?? []) : [];
        $firm = ErpProviders::companyId($provider, $credentials);
        $label = ErpProviders::companyLabel($provider, $credentials);

        $account->forceFill([
            'provider' => $provider,
            'credentials' => $credentials,
            'token_expires_at' => null,
            'company_id' => $firm,
            'company_name' => $label,
            'settings' => [...$previous, ...$erpSettings, 'companies' => [['id' => $firm, 'name' => $label]]],
            'status' => InvoiceAccount::STATUS_CONNECTED,
            'last_error' => null,
        ])->save();

        $this->audit->run(
            action: AuditAction::INVOICE_ACCOUNT_CONNECTED,
            subjectType: 'invoice_accounts',
            subjectId: $account->id,
            changes: ['provider' => $provider, 'company_id' => $firm],
            userId: $request->user()?->id,
        );

        return $this->back(__(':provider bağlandı.', ['provider' => InvoiceAccount::nameOf($provider)]));
    }

    public function redirect(Request $request): Response|RedirectResponse
    {
        if (! ParasutApp::configured()) {
            return back()->withErrors(['parasut' => __('Paraşüt bağlantısı henüz açık değil.')]);
        }

        $state = Str::random(40);
        $request->session()->put(self::SESSION_STATE, $state);

        $target = ParasutAuth::authorizeUrl(route(ParasutAuth::REDIRECT_ROUTE), $state);

        // Inertia XHR'ı dış adrese 302'yi izleyemez (Etsy'de bulundu).
        if ($request->header('X-Inertia')) {
            return Inertia::location($target);
        }

        return redirect()->away($target);
    }

    public function callback(Request $request): RedirectResponse
    {
        // Tek kullanımlık: sonuç ne olursa olsun oturumdan silinir.
        $expected = $request->session()->pull(self::SESSION_STATE);
        $given = $request->query('state');

        if (! is_string($expected) || $expected === '' || ! is_string($given) || ! hash_equals($expected, $given)) {
            Log::warning('parasut.oauth.state_mismatch');

            return $this->back(__('Paraşüt bağlantısı doğrulanamadı. Lütfen yeniden deneyin.'));
        }

        $code = $request->query('code');

        if (! is_string($code) || $code === '') {
            return $this->back(__('Paraşüt yetkilendirmesi tamamlanmadı.'));
        }

        try {
            $token = ParasutAuth::exchangeCode($code, route(ParasutAuth::REDIRECT_ROUTE));
            $companies = ParasutAuth::companies($token['credentials']['access_token']);
        } catch (InvoiceProviderException $e) {
            Log::warning('parasut.oauth.exchange_failed', ['error' => $e->getMessage()]);

            return $this->back(__('Paraşüt kimlik bilgisi alınamadı. Lütfen yeniden deneyin.'));
        }

        if ($companies === []) {
            return $this->back(__('Paraşüt hesabında firma bulunamadı.'));
        }

        $account = InvoiceAccount::query()->firstOrNew(['tenant_id' => TenantContext::idOrFail()]);

        // Tek firma → doğrudan seçilir; birden çoksa satıcı seçer. Yeniden
        // bağlamada önceki seçim listede hâlâ varsa korunur.
        $only = count($companies) === 1
            ? $companies[0]
            : collect($companies)->firstWhere('id', $account->company_id);

        $account->forceFill([
            'provider' => InvoiceAccount::PROVIDER_PARASUT,
            'credentials' => $token['credentials'],
            'token_expires_at' => $token['expires_at'],
            'company_id' => $only['id'] ?? null,
            'company_name' => $only['name'] ?? null,
            'settings' => [...$account->settings ?? [], 'companies' => $companies],
            'status' => $only === null ? InvoiceAccount::STATUS_NEEDS_COMPANY : InvoiceAccount::STATUS_CONNECTED,
            'last_error' => null,
        ])->save();

        $this->audit->run(
            action: AuditAction::INVOICE_ACCOUNT_CONNECTED,
            subjectType: 'invoice_accounts',
            subjectId: $account->id,
            changes: ['provider' => InvoiceAccount::PROVIDER_PARASUT, 'company_id' => $account->company_id],
            userId: $request->user()?->id,
        );

        return $this->back($only === null
            ? __('Paraşüt bağlandı. Fatura kesilecek firmayı seçin.')
            : __('Paraşüt bağlandı.'));
    }

    /**
     * Firma, seri, kip, otomatik aktarım ve tahsilat hesapları.
     *
     * Firma yalnız Paraşüt'ün döndürdüğü listeden seçilir. Kip, otomatik
     * aktarım ve tahsilat alanları GÖNDERİLMEZSE eski değer korunur (firma
     * seçimi bekleyen hesabın formunda bu bölümler yoktur).
     *
     * TAHSİLAT HESABI DA YALNIZ LİSTEDEN: kayıtta Paraşüt'e yeniden sorulur.
     * Ekrandan gelen kimliğe güvenilseydi elle yazılmış bir kimlik başka bir
     * hesaba (ya da hiç olmayan bir hesaba) tahsilat işletirdi — hata ancak
     * ilk siparişte, satıcının görmediği bir iş içinde çıkardı.
     */
    public function update(Request $request): RedirectResponse
    {
        $account = InvoiceAccount::query()->firstOrFail();

        $companies = collect((array) ($account->settings['companies'] ?? []));

        $validated = $request->validate([
            'company_id' => ['required', 'string', Rule::in($companies->pluck('id')->all())],
            // Nilvera seriyi 3 karakter ister (portalda tanımlı seri).
            'invoice_series' => ['nullable', 'string', 'max:16', $account->provider === InvoiceAccount::PROVIDER_NILVERA ? 'regex:/^([A-Za-z0-9]{3})?$/' : 'regex:/^[A-Za-z0-9]*$/'],
            'mode' => ['sometimes', 'string', Rule::in(InvoiceAccount::MODES)],
            'auto_issue' => ['sometimes', 'string', Rule::in(InvoiceAccount::AUTO_ISSUE_OPTIONS)],
            'payment_accounts' => ['sometimes', 'array'],
            'payment_accounts.*' => ['nullable', 'string', 'max:64'],
        ]);

        $company = $companies->firstWhere('id', $validated['company_id']);
        $series = trim((string) ($validated['invoice_series'] ?? ''));

        $settings = [...$account->settings ?? [], InvoiceAccount::SETTING_SERIES => $series === '' ? null : strtoupper($series)];

        if (array_key_exists('mode', $validated)) {
            $settings[InvoiceAccount::SETTING_MODE] = $validated['mode'];
        }

        if (array_key_exists('auto_issue', $validated)) {
            $settings = $this->withAutoIssue($account, $settings, $validated['auto_issue']);
        }

        if (array_key_exists('payment_accounts', $validated) && $account->keepsBooks()) {
            $settings[InvoiceAccount::SETTING_PAYMENT_ACCOUNTS] = $this->validatedPaymentAccounts($account, (array) $validated['payment_accounts']);
        }

        $account->forceFill([
            'company_id' => $validated['company_id'],
            'company_name' => $company['name'] ?? null,
            'settings' => $settings,
            // Firma seçimi bekleyen hesap seçimle açılır; kopmuş hesap
            // ise ancak yeniden bağlanarak açılır, burada değil.
            'status' => $account->status === InvoiceAccount::STATUS_NEEDS_COMPANY ? InvoiceAccount::STATUS_CONNECTED : $account->status,
        ])->save();

        return back()->with('success', __('Fatura ve muhasebe ayarları kaydedildi.'));
    }

    /**
     * Bağlantıyı kaldırır — token'lar silinir. Kesilmiş faturaların
     * kaydı (`invoices`) KALIR: satıcı hangi siparişin faturalandığını
     * görmeye devam eder.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $account = InvoiceAccount::query()->first();

        if ($account !== null) {
            $account->delete();

            $this->audit->run(
                action: AuditAction::INVOICE_ACCOUNT_DISCONNECTED,
                subjectType: 'invoice_accounts',
                subjectId: $account->id,
                changes: ['provider' => $account->provider],
                userId: $request->user()?->id,
            );
        }

        return back()->with('success', __('e-Fatura bağlantısı kaldırıldı.'));
    }

    /**
     * Kalan kontör — ekran için, HATA EKRANI DÜŞÜRMEZ (Nilvera o an
     * cevap vermese de satıcı ayarlarını değiştirebilmeli).
     *
     * @return list<array{name: string, remaining: int}>|null
     */
    private function nilveraCredits(InvoiceAccount $account): ?array
    {
        try {
            $credits = (new NilveraClient($account))->get('general/Credits');
        } catch (Throwable $e) {
            Log::warning('nilvera.credits_unavailable', ['error' => $e->getMessage()]);

            return null;
        }

        return array_values(array_map(static fn (mixed $c): array => [
            'name' => (string) (is_array($c) ? ($c['Name'] ?? '') : ''),
            'remaining' => (int) (is_array($c) ? ($c['RemainingCredit'] ?? 0) : 0),
        ], array_is_list($credits) ? $credits : []));
    }

    private function back(string $message): RedirectResponse
    {
        return redirect()->route('settings.invoicing')->with('success', $message);
    }

    /**
     * Otomatik aktarım — KAPALIDAN AÇIĞA geçişte başlangıç anı yazılır.
     *
     * ⚠️ GERİYE DÖNÜK FATURA YOK (`MaybeAutoInvoice`): yalnız bu andan sonra
     * verilen siparişler faturalanır. "Kargoda" → "teslimde" geçişi anı
     * KORUR — ayar zaten açıktı, aradaki siparişler kapsamdadır. Kapatınca
     * an silinir: yeniden açan satıcı yine o andan başlar, aradaki kapalı
     * dönemin siparişleri sessizce faturalanmaz.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function withAutoIssue(InvoiceAccount $account, array $settings, string $wanted): array
    {
        $settings[InvoiceAccount::SETTING_AUTO_ISSUE] = $wanted;

        if ($wanted === InvoiceAccount::AUTO_OFF) {
            $settings[InvoiceAccount::SETTING_AUTO_ISSUE_SINCE] = null;
        } elseif ($account->autoIssue() === InvoiceAccount::AUTO_OFF || $account->autoIssueSince() === null) {
            $settings[InvoiceAccount::SETTING_AUTO_ISSUE_SINCE] = now()->toIso8601String();
        }

        return $settings;
    }

    /**
     * Kanal → tahsilat hesabı eşlemesi; boş seçim "eşleme yok" demektir.
     *
     * Anahtar yalnız kiracının faturalanabilir kanalı, değer yalnız
     * Paraşüt'ün o an döndürdüğü hesap olabilir.
     *
     * @param  array<array-key, mixed>  $given
     * @return array<string, string>
     */
    private function validatedPaymentAccounts(InvoiceAccount $account, array $given): array
    {
        $map = [];

        foreach ($given as $channel => $accountId) {
            $accountId = trim((string) ($accountId ?? ''));

            if ($accountId !== '') {
                $map[(string) $channel] = $accountId;
            }
        }

        $channels = array_column($this->invoicingChannels(), 'code');
        $unknownChannels = array_diff(array_keys($map), $channels);

        if ($unknownChannels !== []) {
            throw ValidationException::withMessages([
                'payment_accounts' => __('Bu kanal faturalanabilir kanallarınız arasında değil.'),
            ]);
        }

        if ($map === []) {
            return [];
        }

        try {
            $known = array_column((new ParasutClient($account))->accounts(), 'id');
        } catch (Throwable $e) {
            Log::warning('parasut.accounts_unavailable', ['error' => $e->getMessage()]);

            throw ValidationException::withMessages([
                'payment_accounts' => __('Paraşüt hesapları okunamadı; tahsilat eşlemesi kaydedilmedi. Biraz sonra yeniden deneyin.'),
            ]);
        }

        foreach ($map as $accountId) {
            if (! in_array($accountId, $known, true)) {
                throw ValidationException::withMessages([
                    'payment_accounts' => __('Seçilen kasa/banka hesabı Paraşüt\'te bulunamadı.'),
                ]);
            }
        }

        return $map;
    }

    /**
     * Kasa/banka listesi ekran için — HATA EKRANI DÜŞÜRMEZ.
     *
     * Paraşüt o an cevap vermese de satıcı firma, kip ve otomatik aktarımı
     * değiştirebilmeli; liste boş gelir ve ekran uyarı gösterir.
     *
     * @return array{0: list<array{id: string, name: string, type: string|null}>, 1: string|null}
     */
    private function ledgerAccountsForScreen(InvoiceAccount $account): array
    {
        try {
            return [(new ParasutClient($account))->accounts(), null];
        } catch (Throwable $e) {
            Log::warning('parasut.accounts_unavailable', ['error' => $e->getMessage()]);

            return [[], __('Paraşüt kasa/banka hesapları şu an okunamadı. Tahsilat eşlemesini daha sonra yapabilirsiniz.')];
        }
    }

    /**
     * Kiracının faturalanabilir kanalları — tahsilat eşlemesinin satırları.
     *
     * Adapter KURULMADAN sınıftan okunur (`OrderController` kuralı): ekranı
     * açmak kanal kimlik bilgisini çözmeyi gerektirmemeli.
     *
     * @return list<array{code: string, name: string}>
     */
    private function invoicingChannels(): array
    {
        $channels = [];

        $connections = ChannelConnection::query()
            ->with('channelType:code,name,adapter_class')
            ->get(['id', 'channel_type_code']);

        foreach ($connections as $connection) {
            $type = $connection->channelType;
            $class = $type?->adapter_class;

            if ($type === null || ! is_string($class) || $class === '' || ! is_subclass_of($class, SupportsInvoiceData::class)) {
                continue;
            }

            $channels[$type->code] = ['code' => (string) $type->code, 'name' => (string) $type->name];
        }

        return array_values($channels);
    }
}
