<?php

declare(strict_types=1);

namespace App\Support\Site;

/**
 * Kanal ikilisi sayfaları: `resources/content/pairs.php`.
 *
 * Bir ikili ancak İKİ kanalı da sitede sunuluyorsa vardır; liste
 * denetleyicinin açık kanal listesiyle süzülür. Kanal kapanınca sayfa,
 * bağlantıları ve harita satırı birlikte düşer.
 */
final class Pairs
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $pairs = null;

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::$pairs ??= require resource_path('content/pairs.php');
    }

    /** Sayfa bu dilde yazılmış mı (kanalların açık olması ayrı koşul). */
    public static function has(string $slug, string $lang): bool
    {
        return isset(self::all()[$slug][$lang]);
    }

    /**
     * @param  list<array<string, mixed>>  $channels  SiteController::channelList()
     * @return list<string> iki kanalı da açık ikililer
     */
    public static function open(array $channels): array
    {
        $codes = array_column($channels, 'code');

        return array_keys(array_filter(self::all(), fn (array $p): bool => array_diff($p['channels'], $codes) === []));
    }

    /**
     * @param  list<array<string, mixed>>  $channels
     * @return array<string, mixed>|null
     */
    public static function find(string $slug, string $lang, array $channels): ?array
    {
        if (! self::has($slug, $lang) || ! in_array($slug, self::open($channels), true)) {
            return null;
        }

        $pair = self::all()[$slug];
        $byCode = array_column($channels, null, 'code');

        return [
            'slug' => $slug,
            'shot' => $pair['shot'],
            'guide' => $pair['guide'] ?? null,
            'channels' => array_map(fn (string $code): array => $byCode[$code], $pair['channels']),
            ...$pair[$lang],
        ];
    }

    /**
     * İkili bağlantıları; `$code` verilirse yalnız o kanalınkiler.
     *
     * @param  list<array<string, mixed>>  $channels
     * @return list<array{label: string, url: string}>
     */
    public static function links(array $channels, string $lang, ?string $code = null): array
    {
        $names = array_column($channels, 'name', 'code');
        $links = [];
        foreach (self::open($channels) as $slug) {
            $codes = self::all()[$slug]['channels'];
            if (self::has($slug, $lang) && ($code === null || in_array($code, $codes, true))) {
                $links[] = ['label' => self::label($names[$codes[0]], $names[$codes[1]], $lang), 'url' => (string) SiteUrl::find('pair', $lang, $slug)];
            }
        }

        return $links;
    }

    /**
     * Aynı kanallardan birini taşıyan öteki ikililer.
     *
     * @param  list<array<string, mixed>>  $channels
     * @return list<array{label: string, url: string}>
     */
    public static function related(string $slug, array $channels, string $lang): array
    {
        $own = SiteUrl::find('pair', $lang, $slug);
        $links = [];
        foreach (self::all()[$slug]['channels'] as $code) {
            foreach (self::links($channels, $lang, $code) as $link) {
                $links[$link['url']] = $link;
            }
        }
        unset($links[$own]);

        return array_slice(array_values($links), 0, 5);
    }

    private static function label(string $a, string $b, string $lang): string
    {
        return SiteText::picker($lang)("{$a} {$b} entegrasyonu", "{$a} and {$b}", "{$a} und {$b}");
    }
}
