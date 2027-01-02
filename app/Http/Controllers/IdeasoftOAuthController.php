<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Channels\Actions\CheckChannelHealth;
use App\Domain\Channels\Adapters\Ideasoft\IdeasoftAdapter;
use App\Domain\Channels\Adapters\Ideasoft\IdeasoftAuth;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Identity\Actions\RecordAuditLog;
use App\Domain\Identity\Enums\AuditAction;
use App\Support\Logging\PayloadRedactor;
use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * IdeaSoft OAuth 2 bağlama akışı — iskelet eBay ile aynı, farklar
 * `IdeasoftAuth` başlığında.
 *
 * Rotalar `web` grubundadır: `state` oturumda yaşar (P0-10). Başlatma POST,
 * dönüş GET.
 *
 * ⚠️ TAKAS `ChannelHttpClient` İLE YAPILIR (eBay/Etsy'nin aksine). Orada
 * token adresi sabittir; burada adresi SATICI yazar. İstemci iç ağ
 * adreslerini durdurur ve IP'yi sabitler (SSRF); düz `Http` çağrısı
 * uygulama sırrını istenen adrese gönderirdi.
 */
final class IdeasoftOAuthController extends Controller
{
    private const SESSION_STATE = 'ideasoft.oauth.state';

    private const SESSION_CONNECTION = 'ideasoft.oauth.connection';

    public function __construct(
        private readonly CredentialVault $vault,
        private readonly CheckChannelHealth $checkHealth,
        private readonly RecordAuditLog $audit,
    ) {}

    public function redirect(Request $request, string $connectionId): Response|RedirectResponse
    {
        $connection = $this->findConnection($connectionId);

        if ($connection === null) {
            return $this->back(__('Bağlantı bulunamadı.'));
        }

        try {
            [$clientId] = $this->clientPair($connection);
            $state = IdeasoftAuth::newState();
            $target = IdeasoftAuth::authorizeUrl(IdeasoftAuth::baseUrl($connection), $clientId, self::redirectUri(), $state);
        } catch (Throwable) {
            return $this->back(__('IdeaSoft bağlantı bilgileri eksik. Bağlantıyı düzenleyip alan adı, Client ID ve Client Secret değerlerini gir.'));
        }

        $request->session()->put(self::SESSION_STATE, $state);
        $request->session()->put(self::SESSION_CONNECTION, $connection->id);

        // Inertia XHR'ı dış adrese 302 ile gönderilemez (409 + başlık).
        return $request->header('X-Inertia') ? Inertia::location($target) : redirect()->away($target);
    }

    public function callback(Request $request): RedirectResponse
    {
        // Tek kullanımlık: sonuç ne olursa olsun oturumdan silinir.
        $expectedState = $request->session()->pull(self::SESSION_STATE);
        $connectionId = $request->session()->pull(self::SESSION_CONNECTION);
        $state = $request->query('state');

        if (! IdeasoftAuth::stateMatches(is_string($expectedState) ? $expectedState : null, is_string($state) ? $state : null)) {
            Log::warning('ideasoft.oauth.state_mismatch', ['connection' => is_string($connectionId) ? $connectionId : null]);

            return $this->back(__('IdeaSoft bağlantısı doğrulanamadı. Lütfen yeniden deneyin.'));
        }

        $code = $request->query('code');

        if (! is_string($code) || $code === '') {
            return $this->back(__('IdeaSoft yetkilendirmesi tamamlanmadı.'));
        }

        $connection = is_string($connectionId) ? $this->findConnection($connectionId) : null;

        if ($connection === null) {
            return $this->back(__('Bağlantı bulunamadı.'));
        }

        try {
            $fresh = $this->exchange($connection, $code);
        } catch (Throwable $e) {
            Log::warning('ideasoft.oauth.exchange_failed', [
                'connection' => $connection->id,
                'error' => $e::class,
            ]);

            return $this->back(__('IdeaSoft erişim anahtarı alınamadı. Yetki kodu 30 saniye geçerlidir; yeniden deneyin.'));
        }

        DB::transaction(function () use ($connection, $fresh): void {
            $this->vault->store(
                $connection,
                $fresh['secrets'],
                expiresAt: $fresh['expires_at'],
                refreshExpiresAt: $fresh['refresh_expires_at'],
            );

            // Denetim kaydına sır değil, yalnız anahtar ADLARI girer.
            $this->audit->run(
                action: AuditAction::CHANNEL_CREDENTIAL_UPDATED,
                subjectType: 'channel_connections',
                subjectId: $connection->id,
                changes: ['channel_type_code' => 'ideasoft', 'secret_keys' => array_keys($fresh['secrets'])],
            );
        });

        // Ağ çağrısı transaction DIŞINDA.
        $this->checkHealth->run($connection);

        return $this->back(__('IdeaSoft bağlantısı yetkilendirildi.'));
    }

    /** Mağazadaki API kaydına yazılan "Redirect URL" ile AYNI olmalı. */
    public static function redirectUri(): string
    {
        return route('channels.ideasoft.callback');
    }

    /** @return array{secrets: array<string, string>, expires_at: DateTimeImmutable|null, refresh_expires_at: DateTimeImmutable} */
    private function exchange(ChannelConnection $connection, string $code): array
    {
        [$clientId, $clientSecret] = $this->clientPair($connection);

        $response = (new ChannelHttpClient($connection, $this->vault, app(PayloadRedactor::class)))->post(
            IdeasoftAuth::baseUrl($connection).IdeasoftAuth::TOKEN_PATH,
            IdeasoftAuth::codeRequest($clientId, $clientSecret, $code, self::redirectUri()),
            headers: ['Authorization' => ''],
            asForm: true,
        );

        $response->throw();

        return IdeasoftAuth::credentialsFrom((array) $response->json(), $clientId, $clientSecret);
    }

    /** Kapsamlı sorgu YETKİLENDİRMEDİR: başka kiracının bağlantısı bulunmaz. */
    private function findConnection(string $connectionId): ?ChannelConnection
    {
        return ChannelConnection::query()
            ->where('id', $connectionId)
            ->where('channel_type_code', 'ideasoft')
            ->first();
    }

    /** @return array{0: string, 1: string} */
    private function clientPair(ChannelConnection $connection): array
    {
        $secrets = $this->vault->read($connection);
        $id = $secrets[IdeasoftAdapter::CLIENT_ID_SECRET] ?? null;
        $secret = $secrets[IdeasoftAdapter::CLIENT_SECRET_SECRET] ?? null;

        if (! is_string($id) || $id === '' || ! is_string($secret) || $secret === '') {
            throw new RuntimeException('IdeaSoft uygulama bilgileri kasada yok.');
        }

        return [$id, $secret];
    }

    private function back(string $message): RedirectResponse
    {
        return redirect()->route('channels.index')->with('success', $message);
    }
}
