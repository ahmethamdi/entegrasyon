<?php

declare(strict_types=1);

namespace App\Support\Site;

/**
 * Hizmetler (`resources/content/services.php`) — 34Devs'in 34Pazar
 * çevresinde verdiği işler. Fiyat yok; her hizmet iletişim formuna
 * "Hizmet teklifi" konusuyla gider (`offerUrl`).
 */
final class Services
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $cache = null;

    /**
     * Anahtar her dilde Türkçe addır (iletişim formunun `hizmet` değeri de
     * odur); EN/DE metni `$lang` verilince üstüne yazılır.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(string $lang = 'tr'): array
    {
        $all = self::$cache ??= require resource_path('content/services.php');

        return $lang === 'tr' ? $all : array_map(static fn (array $s): array => [...$s, ...$s[$lang]], $all);
    }

    /** Dilin kendi adresindeki ad ile hizmet; `slug` her dilde Türkçe addır. */
    public static function find(string $slug, string $lang = 'tr'): ?array
    {
        foreach (self::all($lang) as $trSlug => $service) {
            if (self::slug($trSlug, $lang) === $slug) {
                return [...$service, 'slug' => $trSlug];
            }
        }

        return null;
    }

    /** Türkçe ad → o dilin adresindeki (ya da sayfa içi bağlantıdaki) ad. */
    public static function slug(string $trSlug, string $lang): string
    {
        return $lang === 'tr' ? $trSlug : (self::all()[$trSlug][$lang]['slug'] ?? $trSlug);
    }

    /** Ayrı sayfası olan hizmetin adresi; yoksa hizmetler sayfasındaki bölümü. */
    public static function url(string $slug, string $lang = 'tr'): string
    {
        return (self::all()[$slug]['detail'] ?? false)
            ? (string) SiteUrl::find('service', $lang, $slug)
            : SiteUrl::find('services', $lang).'#'.self::slug($slug, $lang);
    }

    /** "Teklif al": iletişim formu, konu ve hizmet ön seçili. */
    public static function offerUrl(string $slug, string $lang = 'tr'): string
    {
        return SiteUrl::picker($lang)('contact', null, ['konu' => 'teklif', 'hizmet' => $slug]).'#form';
    }

    /** @return list<array{label: string, hint: string, url: string, slug: string}> */
    public static function menu(string $lang = 'tr'): array
    {
        $items = [];
        foreach (self::all($lang) as $slug => $service) {
            $items[] = ['label' => $service['title'], 'hint' => $service['hint'], 'url' => self::url($slug, $lang), 'slug' => $slug];
        }

        return $items;
    }
}
