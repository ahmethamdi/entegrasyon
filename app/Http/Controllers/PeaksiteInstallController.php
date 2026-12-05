<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Billing\Actions\EnforceQuota;
use App\Domain\Billing\Enums\QuotaMetric;
use App\Domain\Billing\Exceptions\QuotaExceededException;
use App\Domain\Billing\Support\PartnerDiscount;
use App\Domain\Channels\Actions\CheckChannelHealth;
use App\Domain\Channels\Actions\ConnectChannel;
use App\Domain\Channels\Actions\RegisterChannelWebhooks;
use App\Domain\Channels\Adapters\Peaksite\PeaksiteAdapter;
use App\Domain\Channels\Adapters\Peaksite\PeaksiteAuth;
use App\Domain\Channels\Adapters\Peaksite\PeaksiteEndpoints;
use App\Domain\Channels\Exceptions\AccountAlreadyConnectedException;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Registry\AdapterRegistry;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Identity\Actions\RecordAuditLog;
use App\Domain\Identity\Actions\RecordTenantReferral;
use App\Domain\Identity\Enums\AuditAction;
use App\Domain\Identity\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Peaksite'tan BAŞLAYAN kurulum — "Peaksite Pazaryeri" uygulaması.
 *
 * Satıcı Peaksite panelinde uygulamayı açar; Peaksite onu imzalı adresle
 * buraya yollar (App URL = https://APP_DOMAIN/peaksite). Sıra
 * `ShopifyInstallController` ile aynı:
 *
 *   1. `/peaksite` — imza + taze zaman damgası → OAuth onayı
 *   2. `/peaksite/auth/callback` — anahtar alınır, ŞİFRELİ olarak oturumda
 *      bekletilir (henüz kiracı yok olabilir); mağaza adı/e-postası okunur
 *   3. Giriş yoksa kayıt (alanlar Peaksite'tan dolu); varsa doğrudan
 *   4. `/peaksite/finish` — kiracıda bağlantı, konum, sağlık, webhook ve
 *      ORTAKLIK İŞARETİ (`RecordTenantReferral` → plan indirimi)
 *
 * ZATEN BAĞLI MAĞAZA onay ekranına gönderilmez: uygulama Peaksite'ta her
 * açılışta buraya gelir ve her seferinde OAuth onayı istemek satıcıyı
 * yorardı. Bağlantı aktifse doğrudan panele (gerekirse girişe) gidilir.
 *
 * GÜVENLİK: anahtar isteği AÇILIŞTA doğrulanıp oturuma yazılan
 * `{slug}.peaksite.io`'ya gider — dönüşteki `shop` vitrin adresidir (özel
 * alan adı olabilir) ve ona istemci sırrı gönderilmez.
 */
final class PeaksiteInstallController extends Controller
{
    public const CHANNEL = 'peaksite';

    private const SESSION_STATE = 'peaksite.install.state';

    private const SESSION_SHOP = 'peaksite.install.shop';

    public const SESSION_PENDING = 'peaksite.install.pending';

    /** Bekleyen kurulumun ömrü — kayıt + e-posta doğrulaması sığmalı. */
    private const PENDING_TTL = 86400;

    public function launch(Request $request): Response|RedirectResponse
    {
        if (! PeaksiteAuth::configured() || ! $this->channelOpen()) {
            Log::error('peaksite.install.unavailable');
            abort(503, __('Peaksite bağlantısı şu an kullanılamıyor.'));
        }

        if (! PeaksiteAuth::launchRequestValid($request->query())) {
            Log::warning('peaksite.install.launch_invalid', ['shop' => is_string($request->query('shop')) ? $request->query('shop') : null]);
            abort(400, __('Geçersiz Peaksite isteği.'));
        }

        $shop = strtolower((string) $request->query('shop'));

        if (($shortcut = $this->alreadyConnected($shop)) !== null) {
            return $shortcut;
        }

        $state = PeaksiteAuth::newState();
        $request->session()->put(self::SESSION_STATE, $state);
        $request->session()->put(self::SESSION_SHOP, $shop);

        return redirect()->away(PeaksiteAuth::authorizeUrl(
            shop: $shop,
            redirectUri: route('peaksite.install.callback'),
            state: $state,
        ));
    }

    public function callback(Request $request): RedirectResponse
    {
        // Tek kullanımlık: sonuç ne olursa olsun oturumdan SİLİNİR.
        $expectedState = $request->session()->pull(self::SESSION_STATE);
        $shop = $request->session()->pull(self::SESSION_SHOP);

        $fail = static fn (string $message, string $log): RedirectResponse => tap(
            redirect()->route('login')->with('success', $message),
            static fn () => Log::warning($log, ['shop' => is_string($shop) ? $shop : null]),
        );

        $stateOk = PeaksiteAuth::stateMatches(
            is_string($expectedState) ? $expectedState : null,
            is_string($request->query('state')) ? $request->query('state') : null,
        );

        if ($stateOk && $request->query('error') === 'access_denied') {
            return $fail(__('Peaksite kurulumu onaylanmadı. Uygulamayı Peaksite panelinden yeniden açabilirsin.'), 'peaksite.install.denied');
        }

        if (! $stateOk || ! is_string($shop) || ! PeaksiteAuth::validShopDomain($shop)
            || ! PeaksiteAuth::callbackValid($request->query())) {
            return $fail(__('Peaksite kurulumu doğrulanamadı. Uygulamayı Peaksite panelinden yeniden aç.'), 'peaksite.install.callback_invalid');
        }

        try {
            $response = Http::asJson()->acceptJson()->timeout(15)
                ->post(PeaksiteAuth::tokenUrl($shop), PeaksiteAuth::tokenRequest((string) $request->query('code')));
            $response->throw();
            $credentials = PeaksiteAuth::credentialsFrom((array) $response->json());
        } catch (Throwable $e) {
            Log::warning('peaksite.install.exchange_failed', ['shop' => $shop, 'error' => $e->getMessage()]);

            return redirect()->route('login')->with(
                'success',
                __('Peaksite kimlik bilgisi alınamadı. Uygulamayı Peaksite panelinden yeniden aç.'),
            );
        }

        $profile = $this->shopProfile($shop, $credentials['secrets']['access_token']);

        $request->session()->put(self::SESSION_PENDING, Crypt::encrypt([
            'shop' => $shop,
            'name' => $profile['name'],
            'email' => $profile['email'],
            'credentials' => $credentials,
            'at' => now()->getTimestamp(),
        ]));

        if (Auth::check()) {
            return redirect()->route('peaksite.install.finish');
        }

        $request->session()->put('url.intended', route('peaksite.install.finish'));

        return redirect()->route('register');
    }

    /** Kiracı bağlamında: bağlantıyı aç, kur, hesabı Peaksite'tan gelmiş say. */
    public function finish(Request $request, ConnectChannel $connect): Response|RedirectResponse
    {
        $pending = self::pending($request, pull: true);

        if ($pending === null) {
            return redirect()->route('channels.index')->with(
                'success',
                __('Peaksite kurulumunun süresi doldu. Uygulamayı Peaksite panelinden yeniden aç.'),
            );
        }

        $shop = $pending['shop'];

        $existing = ChannelConnection::query()
            ->where('channel_type_code', self::CHANNEL)
            ->where('external_account_id', $shop)
            ->first();

        if ($existing === null) {
            try {
                app(EnforceQuota::class)->check(QuotaMetric::CHANNELS);
            } catch (QuotaExceededException $e) {
                return redirect()->route('billing.index')->with('success', $e->metric->exceededMessage($e->current, $e->limit));
            }
        }

        try {
            $connection = $existing ?? $connect->run(
                channelTypeCode: self::CHANNEL,
                label: $pending['name'] ?? $shop,
                storeUrl: null,
                secrets: [],
                checkHealth: false,
                accountId: $shop,
            );
        } catch (AccountAlreadyConnectedException) {
            Log::warning('peaksite.install.foreign_tenant', ['shop' => $shop, 'tenant' => TenantContext::id()]);

            return redirect()->route('channels.index')->with(
                'success',
                __(':shop başka bir 34Pazar hesabına bağlı. O hesapla giriş yap ya da bizimle iletişime geç.', ['shop' => $shop]),
            );
        }

        $this->storeCredentials($connection, $pending['credentials']);
        $this->resolveLocation($connection);

        $tenant = Tenant::query()->find(TenantContext::idOrFail());
        $newlyReferred = $tenant !== null && app(RecordTenantReferral::class)->run($tenant, self::CHANNEL);

        $connection = app(CheckChannelHealth::class)->run($connection->refresh());

        if ($connection->status === 'active') {
            app(RegisterChannelWebhooks::class)->run($connection);
        }

        $message = $connection->status === 'active'
            ? __('Peaksite mağazan bağlandı.')
            : __('Peaksite bağlandı ama mağaza yanıt vermedi. "Tekrar dene"ye bas.');

        if ($newlyReferred && ($percent = PartnerDiscount::percentFor(self::CHANNEL)) > 0) {
            $message .= ' '.__('Peaksite kullanıcısı olduğun için bütün planlarda %:percent indirimin tanımlandı.', ['percent' => $percent]);
        }

        return redirect()->route('channels.index')->with('success', $message);
    }

    /**
     * Oturumdaki bekleyen kurulum — süresi dolmuş ya da bozuksa null.
     *
     * @return array{shop: string, name: ?string, email: ?string, credentials: array<string, mixed>, at: int}|null
     */
    public static function pending(Request $request, bool $pull = false): ?array
    {
        $raw = $pull
            ? $request->session()->pull(self::SESSION_PENDING)
            : $request->session()->get(self::SESSION_PENDING);

        if (! is_string($raw)) {
            return null;
        }

        try {
            $data = Crypt::decrypt($raw);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($data) || now()->getTimestamp() - (int) ($data['at'] ?? 0) > self::PENDING_TTL) {
            return null;
        }

        return $data;
    }

    /**
     * Aktif bağlantısı olan mağaza → OAuth'suz panele. Giriş yoksa giriş
     * sayfası (sonra panel). Bağlantı yoksa ya da kaldırılmışsa (inactive)
     * null: normal kurulum.
     *
     * Girişli kullanıcının BAŞKA kiracıdaki bağlantısı da kısa yoldan
     * geçmez: oturumdaki kiracıda bağlantı yoksa OAuth akışı koşar ve
     * `ConnectChannel` yabancı kiracı korumasına takılır (dürüst mesaj).
     */
    private function alreadyConnected(string $shop): ?RedirectResponse
    {
        $connection = TenantContext::runAsSystem(fn (): ?ChannelConnection => ChannelConnection::query()
            ->where('channel_type_code', self::CHANNEL)
            ->where('external_account_id', $shop)
            ->where('status', 'active')
            ->first());

        if ($connection === null) {
            return null;
        }

        if (! Auth::check()) {
            session()->put('url.intended', route('channels.index'));

            return redirect()->route('login')->with('success', __(':shop 34Pazar\'a bağlı. Devam etmek için giriş yap.', ['shop' => $shop]));
        }

        // Kurulum adresi panel grubunun DIŞINDA: kiracı bağlamı kurulmamıştır,
        // oturumdaki seçili kiracı okunur (panel ara katmanının kaynağı).
        return session('tenant_id') === $connection->tenant_id
            ? redirect()->route('channels.index')
            : null;
    }

    /** @param  array{secrets: array<string, string>, expires_at: null, refresh_expires_at: null, scope: ?string}  $credentials */
    private function storeCredentials(ChannelConnection $connection, array $credentials): void
    {
        DB::transaction(function () use ($connection, $credentials): void {
            app(CredentialVault::class)->store(
                $connection,
                $credentials['secrets'],
                $credentials['scope'],
                $credentials['expires_at'],
                $credentials['refresh_expires_at'],
            );

            app(RecordAuditLog::class)->run(
                action: AuditAction::CHANNEL_CREDENTIAL_UPDATED,
                subjectType: 'channel_connections',
                subjectId: $connection->id,
                changes: [
                    'channel_type_code' => self::CHANNEL,
                    'secret_keys' => array_keys($credentials['secrets']),
                ],
            );
        });
    }

    /**
     * Stok konumu: tek aktif konum → o; birden çoksa Peaksite'ın VARSAYILAN
     * konumu (Peaksite'ta varsayılan konum satıcının açıkça işaretlediği
     * depodur ve vitrin stoğu oradan düşer). Seçiliyse (yeniden kurulum)
     * dokunulmaz. Okunamazsa boş kalır; sağlık kontrolü söyler.
     */
    private function resolveLocation(ChannelConnection $connection): void
    {
        $settings = $connection->settings ?? [];

        if (is_string($settings[PeaksiteAdapter::LOCATION_KEY] ?? null)) {
            return;
        }

        try {
            $adapter = app(AdapterRegistry::class)->for($connection);
            $locations = $adapter instanceof PeaksiteAdapter ? $adapter->fetchLocations() : [];
        } catch (Throwable $e) {
            Log::warning('peaksite.install.locations_failed', ['connection' => $connection->id, 'error' => $e->getMessage()]);

            return;
        }

        $chosen = count($locations) === 1
            ? $locations[0]
            : collect($locations)->firstWhere('default', true);

        if ($chosen === null) {
            return;
        }

        $connection->forceFill(['settings' => [
            ...$settings,
            PeaksiteAdapter::LOCATION_KEY => $chosen['id'],
        ]])->save();
    }

    /**
     * Mağaza adı ve iletişim e-postası — kayıt formunu doldurmak için.
     * Başarısızlık kurulumu durdurmaz.
     *
     * @return array{name: ?string, email: ?string}
     */
    private function shopProfile(string $shop, string $accessToken): array
    {
        try {
            $response = Http::acceptJson()->timeout(10)
                ->withHeaders(['X-Peaksite-Access-Token' => $accessToken])
                ->post(PeaksiteEndpoints::graphql($shop), ['query' => '{ shop { name email } }']);

            $data = $response->successful() ? $response->json('data.shop') : null;
        } catch (Throwable) {
            $data = null;
        }

        $name = is_array($data) && is_string($data['name'] ?? null) && $data['name'] !== '' ? $data['name'] : null;
        $email = is_array($data) && is_string($data['email'] ?? null) && filter_var($data['email'], FILTER_VALIDATE_EMAIL)
            ? strtolower($data['email'])
            : null;

        return ['name' => $name, 'email' => $email];
    }

    private function channelOpen(): bool
    {
        return TenantContext::runAsSystem(fn (): bool => ChannelType::query()
            ->where('code', self::CHANNEL)
            ->where('is_active', true)
            ->exists());
    }
}
