<?php

declare(strict_types=1);

namespace App\Support\Site;

use Closure;

/**
 * Tanıtım sitesinin adres haritası (1 Oca 2027 · üç dil).
 *
 * TEK KAYNAK: rotalar (`routes/web.php`), menü, dil seçici, hreflang ve
 * site haritası aynı tablodan okur. Elle yazılan ikinci bir liste, yeni
 * sayfada dillerden birini sessizce unuturdu.
 *
 * Çözüm ve hizmet adları da çevrilir: parametre HER ZAMAN Türkçe addır
 * (`stok-senkronu`), adresteki karşılığını bu sınıf bulur.
 */
final class SiteUrl
{
    /**
     * Sayfa → denetleyici metodu ve dil başına adres. Sıra rota sırasıdır.
     *
     * @var array<string, array{action: string, tr?: string, en?: string, de?: string}>
     */
    public const PAGES = [
        'home' => ['action' => 'home', 'tr' => '/', 'en' => '/en', 'de' => '/de'],
        'features' => ['action' => 'features', 'tr' => '/ozellikler', 'en' => '/en/features', 'de' => '/de/funktionen'],
        'pricing' => ['action' => 'pricing', 'tr' => '/fiyatlar', 'en' => '/en/pricing', 'de' => '/de/preise'],
        'channels' => ['action' => 'channels', 'tr' => '/entegrasyonlar', 'en' => '/en/integrations', 'de' => '/de/integrationen'],
        'channel' => ['action' => 'channel', 'tr' => '/entegrasyonlar/{channel}', 'en' => '/en/integrations/{channel}', 'de' => '/de/integrationen/{channel}'],
        // İkili sayfaları (Shopify + Trendyol …): dil başına VAR OLMAYABİLİR, bkz. Pairs.
        'pair' => ['action' => 'pair', 'tr' => '/entegrasyon/{slug}', 'en' => '/en/connect/{slug}', 'de' => '/de/verbinden/{slug}'],
        'solution' => ['action' => 'solution', 'tr' => '/cozumler/{slug}', 'en' => '/en/solutions/{slug}', 'de' => '/de/loesungen/{slug}'],
        'services' => ['action' => 'services', 'tr' => '/hizmetler', 'en' => '/en/services', 'de' => '/de/leistungen'],
        'service' => ['action' => 'service', 'tr' => '/hizmetler/{slug}', 'en' => '/en/services/{slug}', 'de' => '/de/leistungen/{slug}'],
        'about' => ['action' => 'about', 'tr' => '/hakkimizda', 'en' => '/en/about', 'de' => '/de/ueber-uns'],
        'contact' => ['action' => 'contact', 'tr' => '/iletisim', 'en' => '/en/contact', 'de' => '/de/kontakt'],
        'faq' => ['action' => 'faq', 'tr' => '/sss', 'en' => '/en/faq', 'de' => '/de/faq'],
        'security' => ['action' => 'security', 'tr' => '/guvenlik', 'en' => '/en/security', 'de' => '/de/sicherheit'],
        // Hesaplama araçları ve sözlük: yalnız Türkçe (Landing).
        'tools' => ['action' => 'tools', 'tr' => '/araclar'],
        'tool' => ['action' => 'tool', 'tr' => '/araclar/{slug}'],
        'glossary' => ['action' => 'glossary', 'tr' => '/sozluk'],
        // Kullanım sayfaları: Türkçe karşılığı ayrı bir içerik olan /yardim'dir.
        'getting-started' => ['action' => 'guide', 'en' => '/en/getting-started', 'de' => '/de/erste-schritte'],
        'docs' => ['action' => 'guide', 'en' => '/en/docs', 'de' => '/de/dokumentation'],
        'changelog' => ['action' => 'guide', 'en' => '/en/changelog', 'de' => '/de/neuerungen'],
    ];

    /** Rota adı: TR `site.features`, EN `site.en.features`, DE `site.de.features`. */
    public static function routeName(string $page, string $lang): string
    {
        if ($lang === 'tr') {
            return $page === 'home' ? 'home' : "site.{$page}";
        }

        return "site.{$lang}.{$page}";
    }

    /** Sayfanın o dildeki adresi; o dilde yoksa null. */
    public static function find(string $page, string $lang, ?string $param = null): ?string
    {
        if (! isset(self::PAGES[$page][$lang])) {
            return null;
        }
        // İkili sayfasının yazılmadığı dilde adresi de yok: hreflang boş sayfayı göstermesin.
        if ($page === 'pair' && $param !== null && ! Pairs::has($param, $lang)) {
            return null;
        }

        $param = match (true) {
            $param === null => null,
            $page === 'solution' => Solutions::slug($param, $lang),
            $page === 'service' => Services::slug($param, $lang),
            default => $param,
        };

        return route(self::routeName($page, $lang), $param === null ? [] : [$param]);
    }

    /**
     * Görünümdeki kısa yol: `$u('pricing')`, `$u('channel', 'trendyol')`,
     * `$u('contact', null, ['konu' => 'gorusme'])`. O dilde olmayan sayfa
     * dilin ana sayfasına gider; başka dilde sayfa sessizce açılmaz.
     *
     * @return Closure(string, ?string=, array<string, string>=): string
     */
    public static function picker(string $lang): Closure
    {
        return static function (string $page, ?string $param = null, array $query = []) use ($lang): string {
            $url = self::find($page, $lang, $param) ?? self::find('home', $lang);

            return $query === [] ? (string) $url : $url.'?'.http_build_query($query);
        };
    }

    /**
     * Aynı sayfanın var olan dillerdeki adresleri (hreflang).
     *
     * @return array<string, string>
     */
    public static function alternates(?string $page, ?string $param = null): array
    {
        $out = [];
        foreach ($page === null ? [] : SiteText::LANGS as $lang) {
            $url = self::find($page, $lang, $param);
            if ($url !== null) {
                $out[$lang] = $url;
            }
        }

        return $out;
    }

    /**
     * Dil seçicinin üç bağlantısı; karşılığı olmayan dil o dilin ana sayfasına gider.
     *
     * @param  array<string, string>  $alternates
     * @return array<string, string>
     */
    public static function switcher(array $alternates): array
    {
        $out = [];
        foreach (SiteText::LANGS as $lang) {
            $out[$lang] = $alternates[$lang] ?? (string) self::find('home', $lang);
        }

        return $out;
    }
}
