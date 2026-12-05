<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Peaksite;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * "Peaksite Pazaryeri" uygulamasının OAuth yardımcıları — SAF sınıf: oturuma,
 * kasaya, ağa dokunmaz (EtsyAuth / ShopifyAuth kalıbı).
 *
 * Peaksite'ın OAuth'u Shopify'ınkinin ikizidir ama ÜÇ noktada ayrılır
 * (devs.peaksite.io/uygulamalar/oauth · peaksite/sdk `OAuth`):
 *
 *   1. İMZA MESAJI RFC 3986 kodlanmış sorgu dizesidir
 *      (`http_build_query(..., PHP_QUERY_RFC3986)`), Shopify'ın ham
 *      `k=v&…` birleştirmesi DEĞİL. Değerde boşluk/+ olduğunda iki biçim
 *      ayrışır ve meşru açılış reddedilirdi.
 *   2. Açılışta `id_token` imzadan SONRA eklenir → imza hesabından ÇIKARILIR.
 *   3. Anahtar isteği JSON'dur ve anahtar SÜRESİZDİR (yenileme yok,
 *      `SupportsTokenRefresh` uygulanmaz); kaldırmada `app/uninstalled` gelir.
 */
final class PeaksiteAuth
{
    /**
     * İstenen izinler — Peaksite uygulamasının `peaksite.app.toml`'u ile AYNI
     * kalmalı. `write_*` kendi `read_*`'ını kapsar.
     *
     * products: katalog içe alma + fiyat (`productVariantsBulkUpdate`) ·
     * inventory: stok (`inventorySetQuantities`) + konum ·
     * orders: Peaksite siparişleri, kargo bildirimi, pazaryeri siparişini
     * Peaksite'a yazma (`orderImport`).
     */
    public const DEFAULT_SCOPES = 'read_products,write_products,read_inventory,write_inventory,read_orders,write_orders';

    /**
     * Açılış/dönüş imzasının en fazla yaşı. Peaksite adresi o an imzalayıp
     * yönlendirir; SDK'nın değeriyle aynı (5 dk). Shopify'daki bir günlük pay
     * burada gereksiz: eski bir adresin yeniden oynatılma penceresi daralır.
     */
    public const LAUNCH_MAX_AGE = 300;

    public static function configured(): bool
    {
        return self::clientIdOrNull() !== null && self::clientSecretOrNull() !== null;
    }

    public static function clientId(): string
    {
        return self::clientIdOrNull()
            ?? throw new RuntimeException('Peaksite uygulaması tanımsız: PEAKSITE_CLIENT_ID boş.');
    }

    public static function clientSecret(): string
    {
        return self::clientSecretOrNull()
            ?? throw new RuntimeException('Peaksite uygulaması tanımsız: PEAKSITE_CLIENT_SECRET boş.');
    }

    public static function scopes(): string
    {
        $v = config('services.peaksite.scopes');

        return is_string($v) && $v !== '' ? $v : self::DEFAULT_SCOPES;
    }

    /**
     * Mağaza adresi `{slug}.peaksite.io` — İKİ UCU DA SABİTLİ. `$` olmasaydı
     * `magaza.peaksite.io.saldirgan.example` geçer ve anahtar isteği (istemci
     * sırrıyla birlikte) saldırganın sunucusuna giderdi.
     */
    public static function validShopDomain(?string $shop): bool
    {
        if (! is_string($shop)) {
            return false;
        }

        foreach (self::domains() as $domain) {
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}\.'.preg_quote($domain, '/').'$/', $shop) === 1) {
                return true;
            }
        }

        return false;
    }

    public static function newState(): string
    {
        return Str::random(40);
    }

    public static function stateMatches(?string $expected, ?string $given): bool
    {
        return is_string($expected) && $expected !== ''
            && is_string($given) && hash_equals($expected, $given);
    }

    public static function authorizeUrl(string $shop, string $redirectUri, string $state): string
    {
        return self::base($shop).'/admin/oauth/authorize?'.http_build_query([
            'client_id' => self::clientId(),
            'scope' => self::scopes(),
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ]);
    }

    /**
     * Açılış ya da dönüş parametrelerinin Peaksite'tan geldiğini kanıtlar:
     * `hmac` ve `id_token` çıkarılır, kalanlar ada göre sıralanıp RFC 3986
     * sorgu dizesi yapılır, istemci sırrıyla HMAC-SHA256 (HEX).
     *
     * @param  array<string, mixed>  $query
     */
    public static function hmacValid(array $query): bool
    {
        $given = $query['hmac'] ?? null;
        $secret = self::clientSecretOrNull();

        if (! is_string($given) || $given === '' || $secret === null) {
            return false;
        }

        unset($query['hmac'], $query['id_token']);

        // Dizi değer imzalanmış olamaz (Peaksite yalnız düz değer gönderir);
        // kabul edilseydi `http_build_query` onu `a[0]=…` diye açar ve mesaj
        // saldırganın kurduğu biçime dönerdi.
        foreach ($query as $value) {
            if (! is_string($value)) {
                return false;
            }
        }

        ksort($query);
        $message = http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return hash_equals(hash_hmac('sha256', $message, $secret), $given);
    }

    /**
     * Uygulama adresine (App URL) Peaksite'tan gelen istek — panelde uygulama
     * her açıldığında. Üç koşul: geçerli mağaza adresi, TAZE zaman damgası,
     * imza.
     *
     * @param  array<string, mixed>  $query
     */
    public static function launchRequestValid(array $query, ?int $now = null): bool
    {
        $shop = $query['shop'] ?? null;
        $timestamp = $query['timestamp'] ?? null;

        return self::validShopDomain(is_string($shop) ? $shop : null)
            && is_string($timestamp) && ctype_digit($timestamp)
            && abs(($now ?? time()) - (int) $timestamp) <= self::LAUNCH_MAX_AGE
            && self::hmacValid($query);
    }

    /**
     * OAuth dönüşü — TAZE zaman damgası + imza. `shop` burada mağazanın
     * VİTRİN adresidir (özel alan adı olabilir: `www.marka.com`), açılıştaki
     * `{slug}.peaksite.io` değil → desene bakılmaz. Anahtar isteği bu
     * değere DEĞİL, açılışta doğrulanıp oturuma yazılan adrese gider
     * (PeaksiteInstallController::callback).
     *
     * @param  array<string, mixed>  $query
     */
    public static function callbackValid(array $query, ?int $now = null): bool
    {
        $timestamp = $query['timestamp'] ?? null;

        return is_string($query['code'] ?? null) && $query['code'] !== ''
            && is_string($timestamp) && ctype_digit($timestamp)
            && abs(($now ?? time()) - (int) $timestamp) <= self::LAUNCH_MAX_AGE
            && self::hmacValid($query);
    }

    /**
     * Webhook gövdesi imzası — `X-Peaksite-Hmac-Sha256`, base64, HAM gövde.
     * Uygulamanın WEBHOOK SIRRIYLA imzalanır (istemci sırrı DEĞİL). Sır yoksa
     * doğrulama "geçti" demez.
     */
    public static function webhookHmacValid(string $raw, ?string $given): bool
    {
        $secret = config('services.peaksite.webhook_secret');

        if (! is_string($secret) || $secret === '' || ! is_string($given) || $given === '') {
            return false;
        }

        return hash_equals(base64_encode(hash_hmac('sha256', $raw, $secret, true)), $given);
    }

    public static function tokenUrl(string $shop): string
    {
        return self::base($shop).'/admin/oauth/access_token';
    }

    /** @return array<string, string> JSON gövdesi */
    public static function tokenRequest(string $code): array
    {
        return [
            'client_id' => self::clientId(),
            'client_secret' => self::clientSecret(),
            'code' => $code,
        ];
    }

    /**
     * Token yanıtı → kasaya yazılacak biçim. Anahtar SÜRESİZDİR.
     *
     * @param  array<string, mixed>  $body
     * @return array{secrets: array<string, string>, expires_at: null, refresh_expires_at: null, scope: ?string}
     */
    public static function credentialsFrom(array $body): array
    {
        $access = $body['access_token'] ?? null;

        if (! is_string($access) || $access === '') {
            throw new RuntimeException('Peaksite yanıtı erişim anahtarı taşımıyor.');
        }

        return [
            'secrets' => ['access_token' => $access],
            'expires_at' => null,
            'refresh_expires_at' => null,
            'scope' => is_string($body['scope'] ?? null) ? $body['scope'] : null,
        ];
    }

    /** `https://{shop}` — yerelde `PEAKSITE_SCHEME=http`. */
    public static function base(string $shop): string
    {
        $scheme = config('services.peaksite.scheme') === 'http' ? 'http' : 'https';

        return $scheme.'://'.$shop;
    }

    /** @return list<string> */
    private static function domains(): array
    {
        $domains = config('services.peaksite.domains');

        return is_array($domains) && $domains !== []
            ? array_values(array_filter($domains, 'is_string'))
            : ['peaksite.io'];
    }

    private static function clientIdOrNull(): ?string
    {
        $v = config('services.peaksite.client_id');

        return is_string($v) && $v !== '' ? $v : null;
    }

    private static function clientSecretOrNull(): ?string
    {
        $v = config('services.peaksite.client_secret');

        return is_string($v) && $v !== '' ? $v : null;
    }
}
