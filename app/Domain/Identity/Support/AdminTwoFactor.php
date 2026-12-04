<?php

declare(strict_types=1);

namespace App\Domain\Identity\Support;

use App\Domain\Identity\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Yönetim girişinin ikinci adımı: kurulum, kod doğrulama, kurtarma kodları
 * ve oturumdaki "doğrulandı" işareti.
 *
 * Oturum işareti `yonetim.mfa_at` (zaman damgası) ve `yonetim.mfa_user`
 * (kullanıcı kimliği) olarak tutulur. Başka kullanıcıyla açılmış oturumda
 * işaret geçersizdir; süre dolunca kod yeniden istenir.
 */
final class AdminTwoFactor
{
    /** Doğrulama bu süre boyunca geçerli; sonra kod yeniden istenir. */
    public const SESSION_TTL_MINUTES = 720;

    public const RECOVERY_CODE_COUNT = 8;

    private const SESSION_AT = 'yonetim.mfa_at';

    private const SESSION_USER = 'yonetim.mfa_user';

    private const SESSION_PENDING_SECRET = 'yonetim.pending_secret';

    public static function isEnabled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null && filled($user->two_factor_secret);
    }

    public static function passed(Request $request, User $user): bool
    {
        $at = $request->session()->get(self::SESSION_AT);

        return is_numeric($at)
            && $request->session()->get(self::SESSION_USER) === $user->id
            && (int) $at >= now()->subMinutes(self::SESSION_TTL_MINUTES)->getTimestamp();
    }

    public static function markPassed(Request $request, User $user): void
    {
        // Yetki yükseldi: oturum kimliği yenilenir (oturum sabitleme saldırısı).
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_AT, now()->getTimestamp());
        $request->session()->put(self::SESSION_USER, $user->id);
    }

    public static function forget(Request $request): void
    {
        $request->session()->forget([self::SESSION_AT, self::SESSION_USER, self::SESSION_PENDING_SECRET]);
    }

    /** Kurulum ekranının sırrı: onaylanana kadar yalnız oturumda durur. */
    public static function pendingSecret(Request $request): string
    {
        $secret = $request->session()->get(self::SESSION_PENDING_SECRET);

        if (! is_string($secret) || $secret === '') {
            $secret = Totp::generateSecret();
            $request->session()->put(self::SESSION_PENDING_SECRET, $secret);
        }

        return $secret;
    }

    public static function qrSvg(string $secret, string $email): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(200, 1), new SvgImageBackEnd));

        return $writer->writeString(Totp::uri($secret, $email, '34Pazar Yönetim'));
    }

    /**
     * Kurulumu ilk doğru kodla onaylar. Başarılıysa kurtarma kodlarını
     * (DÜZ metin, yalnız bir kez gösterilmek üzere) döner.
     *
     * @return list<string>|null
     */
    public static function confirm(Request $request, User $user, string $code): ?array
    {
        $secret = self::pendingSecret($request);
        $step = Totp::verify($secret, $code);

        if ($step === null) {
            return null;
        }

        $codes = self::newRecoveryCodes();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => array_map(self::hash(...), $codes),
        ])->save();

        self::rememberStep($user, $step);
        $request->session()->forget(self::SESSION_PENDING_SECRET);

        return $codes;
    }

    /**
     * Authenticator kodunu doğrular. Aynı kod (ya da daha eski adım) ikinci
     * kez kabul edilmez: kodu gözle gören biri onu 30 saniye içinde
     * yeniden kullanamaz.
     */
    public static function verifyCode(User $user, string $code): bool
    {
        if (! self::isEnabled($user)) {
            return false;
        }

        $step = Totp::verify((string) $user->two_factor_secret, $code);

        if ($step === null) {
            return false;
        }

        // Redis önbelleği sayıyı METİN döndürür; is_int tek başına canlıda
        // tekrar kullanım engelini sessizce kapatıyordu.
        $raw = Cache::get(self::stepKey($user));

        if (is_numeric($raw) && $step <= (int) $raw) {
            return false;
        }

        self::rememberStep($user, $step);

        return true;
    }

    /** Kurtarma kodunu tüketir (tek kullanımlık). */
    public static function useRecoveryCode(User $user, string $code): bool
    {
        $normalized = mb_strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');

        if ($normalized === '' || ! self::isEnabled($user)) {
            return false;
        }

        $hashes = $user->two_factor_recovery_codes ?? [];
        $target = self::hash($normalized);

        foreach ($hashes as $index => $hash) {
            if (hash_equals($hash, $target)) {
                unset($hashes[$index]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    public static function remainingRecoveryCodes(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }

    /** @return list<string> */
    private static function newRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $raw = Str::upper(Str::random(10));
            $codes[] = substr($raw, 0, 5).'-'.substr($raw, 5);
        }

        return $codes;
    }

    private static function hash(string $code): string
    {
        $normalized = mb_strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');

        return hash_hmac('sha256', $normalized, (string) config('app.key'));
    }

    private static function rememberStep(User $user, int $step): void
    {
        Cache::put(self::stepKey($user), $step, now()->addMinutes(5));
    }

    private static function stepKey(User $user): string
    {
        return 'yonetim:totp-step:'.$user->id;
    }
}
