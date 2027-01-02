<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Ideasoft;

use App\Domain\Channels\Models\ChannelConnection;
use DateTimeImmutable;
use RuntimeException;

/**
 * IdeaSoft OAuth 2 yardımcıları — SAF sınıf: oturuma, kasaya, ağa dokunmaz.
 *
 * Kaynak: https://ideasoft.dev/tr/getting-started/authentication
 * (`docs/IDEASOFT-API-NOTLARI.md` §1).
 *
 * eBay'den AYRILDIĞI NOKTALAR:
 *   - istemci çifti `Authorization: Basic`'te değil GÖVDEDEDİR;
 *   - yetki ve token adresleri MAĞAZANIN KENDİ alan adındadır;
 *   - `redirect_uri` ham adrestir ve mağazadaki API kaydındaki
 *     "Redirect URL" ile aynı olmak zorundadır;
 *   - izin (scope) istenmez, API kaydında seçilir;
 *   - yetki kodu 30 SANİYE geçerlidir;
 *   - yenileme anahtarı TEK KULLANIMLIKTIR (her yenilemede değişir), 2 ay.
 */
final class IdeasoftAuth
{
    public const AUTHORIZE_PATH = '/panel/auth';

    public const TOKEN_PATH = '/oauth/v2/token';

    /** Belgede "2 ay"; gün olarak en kısa hâli. */
    private const REFRESH_TOKEN_DAYS = 59;

    public static function newState(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** Boş değer DAİMA reddedilir: `'' === ''` doğrulamayı tümden kapatırdı (P0-10). */
    public static function stateMatches(?string $expected, ?string $provided): bool
    {
        return $expected !== null && $expected !== ''
            && $provided !== null && $provided !== ''
            && hash_equals($expected, $provided);
    }

    /**
     * Mağazanın adresi (`https://magaza.myideasoft.com`).
     *
     * Değer istek ADRESİNE girer: yalnız alan adı kabul edilir. İç ağa
     * çözülen ad ayrıca `OutboundUrlGuard`'da durur.
     */
    public static function baseUrl(ChannelConnection $connection): string
    {
        $domain = $connection->external_account_id ?: ($connection->settings[IdeasoftAdapter::DOMAIN_KEY] ?? null);

        if (! is_string($domain) || preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $domain) !== 1) {
            throw new RuntimeException('IdeaSoft mağaza alan adı tanımsız ya da geçersiz.');
        }

        return 'https://'.strtolower($domain);
    }

    public static function authorizeUrl(string $baseUrl, string $clientId, string $redirectUri, string $state): string
    {
        return $baseUrl.self::AUTHORIZE_PATH.'?'.http_build_query([
            'client_id' => $clientId,
            'response_type' => 'code',
            'state' => $state,
            'redirect_uri' => $redirectUri,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string, string> */
    public static function codeRequest(string $clientId, string $clientSecret, string $code, string $redirectUri): array
    {
        return [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $code,
            'redirect_uri' => $redirectUri,
        ];
    }

    /** @return array<string, string> */
    public static function refreshRequest(string $clientId, string $clientSecret, string $refreshToken): array
    {
        return [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'refresh_token' => $refreshToken,
        ];
    }

    /**
     * Token yanıtı → kasaya yazılacak küme ve süreler.
     *
     * ⚠️ YENİLEME ANAHTARI ZORUNLUDUR. Her yanıtta YENİSİ gelir ve eskisi
     * geçersizleşir; eksik gelip sessizce kabul edilseydi bağlantı 24 saat
     * sonra ölürdü ve sebebi görünmezdi.
     *
     * @param  array<string, mixed>  $body
     * @return array{secrets: array<string, string>, expires_at: DateTimeImmutable|null, refresh_expires_at: DateTimeImmutable}
     */
    public static function credentialsFrom(array $body, string $clientId, string $clientSecret): array
    {
        $access = $body['access_token'] ?? null;
        $refresh = $body['refresh_token'] ?? null;

        if (! is_string($access) || $access === '') {
            throw new RuntimeException('IdeaSoft token yanıtı access token taşımıyor.');
        }

        if (! is_string($refresh) || $refresh === '') {
            throw new RuntimeException('IdeaSoft token yanıtı refresh token taşımıyor.');
        }

        $seconds = $body['expires_in'] ?? null;

        return [
            'secrets' => [
                // Çift KORUNUR — yenileme onlarsız çalışmaz.
                IdeasoftAdapter::CLIENT_ID_SECRET => $clientId,
                IdeasoftAdapter::CLIENT_SECRET_SECRET => $clientSecret,
                'access_token' => $access,
                'refresh_token' => $refresh,
            ],
            // Süre yoksa UYDURULMAZ.
            'expires_at' => is_numeric($seconds) ? new DateTimeImmutable('@'.(time() + (int) $seconds)) : null,
            'refresh_expires_at' => new DateTimeImmutable('@'.(time() + self::REFRESH_TOKEN_DAYS * 86400)),
        ];
    }
}
