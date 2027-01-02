<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Temu;

/**
 * Mağaza ülkesi → para birimi ve Temu bölge numarası (`regionId`).
 *
 * Para birimi "Product Differences in site currency, volume", bölge numarası
 * sipariş bölge tablosundandır. Hepsi AB uç noktasını kullanır; Türkiye de.
 *
 * LİSTEDE OLMAYANLAR: Çekya ve Macaristan (fiyat tam sayı, sipariş
 * tutarındaki "en küçük birim"in ölçeği belgede belirsiz: 100 kat hata
 * riski); ABD ve diğer bölgeler (ayrı uç nokta, ayrı uygulama, pound/inç).
 */
final class TemuCountry
{
    public const ENDPOINT = 'https://openapi-b-eu.temu.com/openapi/router';

    /** @var array<string, array{0: string, 1: int}> */
    private const COUNTRIES = [
        'TR' => ['TRY', 203],
        'DE' => ['EUR', 76],
        'AT' => ['EUR', 13],
        'BE' => ['EUR', 20],
        'BG' => ['EUR', 32],
        'DK' => ['DKK', 54],
        'ES' => ['EUR', 186],
        'FI' => ['EUR', 68],
        'FR' => ['EUR', 69],
        'GB' => ['GBP', 210],
        'GR' => ['EUR', 79],
        'HR' => ['EUR', 50],
        'IE' => ['EUR', 96],
        'IT' => ['EUR', 98],
        'LT' => ['EUR', 113],
        'NL' => ['EUR', 141],
        'PL' => ['PLN', 162],
        'PT' => ['EUR', 163],
        'RO' => ['RON', 167],
        'SE' => ['SEK', 191],
        'SI' => ['EUR', 181],
        'SK' => ['EUR', 180],
    ];

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::COUNTRIES);
    }

    public static function currency(string $code): ?string
    {
        return self::COUNTRIES[$code][0] ?? null;
    }

    public static function regionId(string $code): ?int
    {
        return self::COUNTRIES[$code][1] ?? null;
    }
}
