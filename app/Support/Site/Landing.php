<?php

declare(strict_types=1);

namespace App\Support\Site;

/**
 * Araçlar ve sözlük: arama için açılan kaynak sayfaları (1 Oca 2027).
 *
 * Yalnız Türkçedir. `menu()` üst menünün okuyacağı tek kaynaktır; yeni araç
 * `content/tools.php`'ye eklenince menüye, merkeze ve haritaya birlikte girer.
 */
final class Landing
{
    /** @var array<string, array{menu: string, hint: string, h1: string, lead: string, faqs: list<array{q: string, a: string}>}>|null */
    private static ?array $tools = null;

    /**
     * Üst menü satırları: [etiket, adres, kısa açıklama]. Sayfa o dilde yoksa boş.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function menu(string $lang): array
    {
        if ($lang !== 'tr') {
            return [];
        }

        return [
            ...array_map(fn (array $t): array => [$t['menu'], $t['url'], $t['hint']], self::tools()),
            ['E-ticaret sözlüğü', (string) SiteUrl::find('glossary', 'tr'), 'SKU, barkod, buybox ve diğer terimler'],
        ];
    }

    /** @return list<array{slug: string, url: string, menu: string, hint: string, h1: string, lead: string, faqs: list<array{q: string, a: string}>}> */
    public static function tools(): array
    {
        self::$tools ??= require resource_path('content/tools.php');

        return array_map(
            fn (string $slug): array => ['slug' => $slug, 'url' => (string) SiteUrl::find('tool', 'tr', $slug), ...self::$tools[$slug]],
            array_keys(self::$tools),
        );
    }

    /** @return array{slug: string, url: string, menu: string, hint: string, h1: string, lead: string, faqs: list<array{q: string, a: string}>}|null */
    public static function tool(string $slug): ?array
    {
        return array_column(self::tools(), null, 'slug')[$slug] ?? null;
    }

    /** @return list<array{id: string, term: string, text: string, link: array{0: string, 1: string}|null}> */
    public static function glossary(): array
    {
        return require resource_path('content/glossary.php');
    }
}
