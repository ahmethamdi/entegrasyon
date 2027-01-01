<?php

declare(strict_types=1);

namespace App\Support\Site;

use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\ChannelLogo;

/**
 * Çözüm sayfalarının içeriği (`resources/content/solutions.php`) ve
 * her çözümün çalıştığı kanallar.
 *
 * Kanal listesi adaptörün YETENEĞİNDEN hesaplanır (arayüz adı): elle
 * tutulan liste, kanal eklendiğinde ya da yetenek kazandığında eskirdi.
 */
final class Solutions
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $cache = null;

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $problems = null;

    /**
     * İş sorununa göre çözüm sayfaları (`resources/content/problems.php`).
     * Modül sayfalarıyla aynı adres alanını (/cozumler/{slug}) paylaşır;
     * iki dosyada aynı slug olamaz (SolutionsContentTest). Anahtar Türkçe
     * addır; EN/DE metni `$lang` verilince üstüne yazılır.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function problems(string $lang = 'tr'): array
    {
        $all = self::$problems ??= require resource_path('content/problems.php');

        return $lang === 'tr' ? $all : array_map(static fn (array $p): array => [...$p, ...$p[$lang]], $all);
    }

    /** Dilin kendi adresindeki ad ile sayfa; `slug` her dilde Türkçe addır. */
    public static function findProblem(string $slug, string $lang = 'tr'): ?array
    {
        foreach (self::problems($lang) as $trSlug => $problem) {
            if (($lang === 'tr' ? $trSlug : $problem[$lang]['slug']) === $slug) {
                return [...$problem, 'slug' => $trSlug];
            }
        }

        return null;
    }

    /**
     * Menüdeki "İş sorununa göre" listesi.
     *
     * @return list<array{label: string, hint: string, url: string, slug: string}>
     */
    public static function problemMenu(string $lang = 'tr'): array
    {
        $items = [];
        foreach (self::problems($lang) as $slug => $problem) {
            $items[] = ['label' => $problem['title'], 'hint' => $problem['hint'], 'url' => (string) SiteUrl::find('solution', $lang, $slug), 'slug' => $slug];
        }

        return $items;
    }

    /** Türkçe ad → o dilin adresindeki ad (çözüm ya da iş sorunu sayfası). */
    public static function slug(string $trSlug, string $lang): string
    {
        return $lang === 'tr' ? $trSlug : (self::all()[$trSlug]["{$lang}_slug"] ?? self::problems()[$trSlug][$lang]['slug'] ?? $trSlug);
    }

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::$cache ??= require resource_path('content/solutions.php');
    }

    /** Dilin kendi adresindeki ad ile çözüm; yoksa null. */
    public static function find(string $slug, string $lang): ?array
    {
        foreach (self::all() as $trSlug => $solution) {
            if (self::slug($trSlug, $lang) === $slug) {
                return ['slug' => $trSlug, ...$solution];
            }
        }

        return null;
    }

    /**
     * Menü için kısa liste — dil başına ad, ipucu ve adres.
     *
     * @return list<array{label: string, hint: string, url: string, icon: string, slug: string}>
     */
    public static function menu(string $lang): array
    {
        $items = [];

        foreach (self::all() as $slug => $solution) {
            $items[] = [
                'label' => $solution[$lang]['menu'],
                'hint' => $solution[$lang]['menu_hint'],
                'url' => (string) SiteUrl::find('solution', $lang, $slug),
                'icon' => $solution['icon'],
                'slug' => $slug,
            ];
        }

        return $items;
    }

    /**
     * Çözümün çalıştığı AÇIK kanallar.
     *
     * @param  array<string, mixed>  $solution
     * @return list<array{code: string, name: string, logo: ?string, wordmark: bool}>
     */
    public static function channels(array $solution): array
    {
        $rule = $solution['channels'] ?? null;

        if ($rule === null) {
            return [];
        }

        return ChannelType::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['code', 'name', 'adapter_class', 'is_active'])
            ->filter(function (ChannelType $type) use ($rule): bool {
                if (! $type->isOffered()) {
                    return false;
                }

                if (is_array($rule)) {
                    return in_array($type->code, $rule, true);
                }

                $interface = 'App\\Domain\\Channels\\Contracts\\'.$rule;

                return is_string($type->adapter_class) && is_a($type->adapter_class, $interface, true);
            })
            ->map(fn (ChannelType $type): array => [
                'code' => $type->code,
                'name' => $type->name,
                'logo' => ChannelLogo::url($type->code),
                'wordmark' => ChannelLogo::isWordmark($type->code),
                'icon' => ChannelLogo::icon($type->code),
            ])
            ->values()
            ->all();
    }
}
