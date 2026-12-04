<?php

declare(strict_types=1);

namespace App\Domain\Identity\Support;

/**
 * RFC 6238 TOTP — Google Authenticator, Microsoft Authenticator, 1Password
 * ve benzerleriyle uyumlu (SHA-1, 6 hane, 30 saniye).
 *
 * Kütüphane yerine burada: algoritma 20 satır ve RFC'nin kendi test
 * vektörleriyle sınanıyor (TotpTest). Dışarıya bağımlılık yalnız QR
 * çizimi için (bacon/bacon-qr-code).
 */
final class Totp
{
    public const DIGITS = 6;

    public const PERIOD = 30;

    /** Saat kayması payı: önceki ve sonraki 30 saniyelik pencere de kabul. */
    public const WINDOW = 1;

    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** 160 bit rastgele sır, Base32 (uygulamaya elle de yazılabilir). */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /** Verilen zaman adımı için kod. */
    public static function code(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($binary % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function stepAt(int $timestamp): int
    {
        return intdiv($timestamp, self::PERIOD);
    }

    /**
     * Kod geçerliyse eşleşen zaman adımını, değilse null döner.
     *
     * Adım, TEKRAR KULLANIMI engellemek için çağırana döner: aynı kod
     * (ya da daha eski bir adım) ikinci kez kabul edilmemeli.
     */
    public static function verify(string $secret, string $code, ?int $now = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        if (! preg_match('/^\d{'.self::DIGITS.'}$/', $code)) {
            return null;
        }

        $current = self::stepAt($now ?? time());

        for ($i = -self::WINDOW; $i <= self::WINDOW; $i++) {
            if (hash_equals(self::code($secret, $current + $i), $code)) {
                return $current + $i;
            }
        }

        return null;
    }

    /** Authenticator uygulamasının okuduğu adres (QR'ın içeriği). */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer.':'.$account)
            .'?secret='.$secret
            .'&issuer='.rawurlencode($issuer)
            .'&algorithm=SHA1&digits='.self::DIGITS.'&period='.self::PERIOD;
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public static function base32Decode(string $text): string
    {
        $text = strtoupper(rtrim(preg_replace('/\s+/', '', $text) ?? '', '='));
        $bits = '';
        foreach (str_split($text) as $char) {
            $value = strpos(self::BASE32, $char);
            if ($value === false) {
                throw new \InvalidArgumentException('Geçersiz Base32 karakteri.');
            }
            $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
