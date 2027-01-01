<?php

declare(strict_types=1);

namespace App\Support\Site;

use Closure;

/**
 * Tanıtım sitesinin üç dilli metin seçicisi (TR · EN · DE).
 *
 * Görünümde: `$t = SiteText::picker($lang ?? 'tr')`, sonra
 * `$t('Türkçe', 'English', 'Deutsch')`. Almancası yazılmamış metin
 * İNGİLİZCEYE düşer, Türkçeye değil: Almanca sayfada Türkçe cümle
 * okunmaz, İngilizcesi anlaşılır.
 */
final class SiteText
{
    public const LANGS = ['tr', 'en', 'de'];

    /** @return Closure(string, string, ?string=): string */
    public static function picker(string $lang): Closure
    {
        return static fn (string $tr, string $en, ?string $de = null): string => match ($lang) {
            'en' => $en,
            'de' => $de ?? $en,
            default => $tr,
        };
    }
}
