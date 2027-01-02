<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Temu;

/**
 * Temu istek imzası ("Signature" belgesi).
 *
 * `sign` dışındaki üst düzey parametreler ada göre ASCII artan sıralanır,
 * `anahtar + değer` ayraçsız birleştirilir, başına ve sonuna app_secret
 * eklenir, MD5'i BÜYÜK HARFLE yazılır. Dizi ve nesneler JSON metnidir.
 */
final class TemuSignature
{
    /** @param array<string, mixed> $params */
    public static function sign(array $params, string $appSecret): string
    {
        unset($params['sign']);
        ksort($params, SORT_STRING);

        $text = '';

        foreach ($params as $key => $value) {
            $text .= $key.(is_array($value) ? self::json($value) : (string) $value);
        }

        return strtoupper(md5($appSecret.$text.$appSecret));
    }

    /** İmzada ve gövdede AYNI metin kullanılır; kaçış farkı imzayı bozardı. */
    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
