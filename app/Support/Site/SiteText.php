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
            'de' => self::panelNames($de ?? $en, $lang),
            default => $tr,
        };
    }

    /** Dilin kendi adı (dil seçici) ve Open Graph yerel kodu. */
    public const NAMES = ['tr' => 'Türkçe', 'en' => 'English', 'de' => 'Deutsch'];

    public const OG_LOCALES = ['tr' => 'tr_TR', 'en' => 'en_US', 'de' => 'de_DE'];

    /**
     * Paket adının çevirisi YALNIZ görünümdedir: veritabanındaki ad (panel,
     * fatura) Türkçe kalır. Listede olmayan paket kendi adıyla yazılır.
     */
    private const PLAN_NAMES = [
        'en' => ['free' => 'Free', 'starter' => 'Starter', 'pro' => 'Professional', 'business' => 'Business'],
        'de' => ['free' => 'Kostenlos', 'starter' => 'Starter', 'pro' => 'Professional', 'business' => 'Business'],
    ];

    public static function planName(string $code, string $name, string $lang): string
    {
        return self::PLAN_NAMES[$lang][$code] ?? $name;
    }

    /**
     * Panel ekranının adı, ziyaretçinin panelde GÖRECEĞİ hâliyle. İngilizce
     * panel kapalıyken ekran Türkçedir; adın yanına sayfanın dilindeki
     * karşılığı yazılır ki ziyaretçi menüde onu bulabilsin.
     */
    public static function screen(string $tr, string $en, string $de, string $lang): string
    {
        return match (true) {
            $lang === 'tr' => $tr,
            ! config('app.english_panel') => $tr.' ('.($lang === 'de' ? $de : $en).')',
            $lang === 'de' && $de !== $en => "{$en} ({$de})",
            default => $en,
        };
    }

    /**
     * Almanca metindeki „Türkçe ekran adı“ → panel İngilizceyse İngilizce adı.
     * Parantezdeki Almanca karşılık yerinde kalır. Panelin Almancası yok.
     */
    private const PANEL_NAMES = [
        'Kanallar' => 'Channels',
        'Mağaza bağla' => 'Connect store',
        'Kanal onayları' => 'Channel approvals',
        'Kategori eşleştirme' => 'Category mapping',
        'Fiyat kuralı' => 'Price rule',
        'Zarar koruması' => 'Loss protection',
        'Abonelik' => 'Subscription',
        'Ücretsiz plana geç' => 'Switch to the free plan',
    ];

    /**
     * @template T of string|array<mixed>|null
     *
     * @param  T  $text
     * @return T
     */
    public static function panelNames(string|array|null $text, string $lang): string|array|null
    {
        if ($lang !== 'de' || ! config('app.english_panel')) {
            return $text;
        }
        if (is_array($text)) {
            return array_map(static fn (mixed $v): mixed => is_string($v) || is_array($v) ? self::panelNames($v, $lang) : $v, $text);
        }
        $map = [];
        foreach (self::PANEL_NAMES as $tr => $en) {
            $map["„{$tr}“"] = "„{$en}“";
        }

        return $text === null ? null : strtr($text, $map);
    }

    /** Sayı biçimi: TR ve DE 5.000 · EN 5,000. */
    public static function number(float|int $value, string $lang, int $decimals = 0): string
    {
        return $lang === 'en'
            ? number_format($value, $decimals, '.', ',')
            : number_format($value, $decimals, ',', '.');
    }

    /** Aylık tutar: TR/DE "1.499 ₺", EN "₺1,499". TRY dışında simge uydurulmaz, kod yazılır. */
    public static function money(string $amount, string $currency, string $lang): string
    {
        $value = (float) $amount;
        $number = self::number($value, $lang, floor($value) === $value ? 0 : 2);

        return match (true) {
            $currency !== 'TRY' => "{$number} {$currency}",
            $lang === 'en' => "₺{$number}",
            default => "{$number} ₺",
        };
    }

    /**
     * Ad listesi: "A, B ve C".
     *
     * @param  list<string>  $names
     */
    public static function join(array $names, string $lang): string
    {
        $last = array_pop($names);

        return $names === []
            ? (string) $last
            : implode(', ', $names).' '.self::picker($lang)('ve', 'and', 'und').' '.$last;
    }
}
