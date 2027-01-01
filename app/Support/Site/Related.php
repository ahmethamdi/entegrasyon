<?php

declare(strict_types=1);

namespace App\Support\Site;

/**
 * Sayfalar arası iç bağlantılar: kanal ↔ çözüm ↔ yazı, hep aynı dilde.
 *
 * Kanal sayfasının çözümleri kanalın ÇALIŞAN işlerinden, yazıların kanalı
 * ve çözümü ön bilgideki etiketlerden bulunur; elle tutulan bağlantı
 * listesi yeni kanal ya da yazı eklendiğinde eskirdi. Yazılar yalnız
 * Türkçedir: EN/DE sayfalarına hiç verilmez.
 *
 * @phpstan-type Link array{label: string, url: string}
 */
final class Related
{
    /** Kanalın çalışan işi → o işi anlatan çözüm sayfası. */
    private const CAPABILITY_SOLUTIONS = [
        'inventory' => 'stok-senkronu',
        'order_import' => 'siparis-yonetimi',
        'price' => 'fiyat-kurallari',
        'shipment' => 'kargo-bildirimi',
        'publishing' => 'pazaryerine-acilma',
    ];

    /** Yazı etiketi → ilgili çözüm sayfası. */
    private const TAG_SOLUTIONS = [
        'fazla satış' => 'stok-senkronu',
        'stok senkronizasyonu' => 'stok-senkronu',
        'stok yönetimi' => 'cok-kanalli-stok-yonetimi',
        'e-fatura' => 'e-fatura',
        'sku' => 'excel-toplu-duzenleme',
        'toplu fiyat' => 'excel-toplu-duzenleme',
        'fiyat' => 'fiyat-kurallari',
        'iade' => 'siparis-yonetimi',
        'pazaryerine ürün yükleme' => 'pazaryerine-acilma',
    ];

    public function __construct(private readonly Blog $blog, private readonly Blog $help) {}

    /**
     * @param  array{works: array<string, bool>, marketplace: bool}  $channel
     * @return list<array{label: string, url: string}>
     */
    public static function channelSolutions(array $channel, string $lang): array
    {
        $slugs = [];
        foreach (self::CAPABILITY_SOLUTIONS as $capability => $slug) {
            // "Siteden pazaryerine açılma" yalnız pazaryeri kanalını anlatır.
            if (($channel['works'][$capability] ?? false) && ($capability !== 'publishing' || $channel['marketplace'])) {
                $slugs[] = $slug;
            }
        }

        return self::solutions($slugs, $lang);
    }

    /** @return list<array{label: string, url: string}> */
    public function channelArticles(string $code, string $lang): array
    {
        return $this->articles([$code], $lang);
    }

    /** @return list<array{label: string, url: string}> */
    public function solutionArticles(string $slug, string $lang): array
    {
        return $this->articles(array_keys(self::TAG_SOLUTIONS, $slug, true), $lang);
    }

    /**
     * Yazının kanal ve çözüm sayfaları.
     *
     * @param  list<array<string, mixed>>  $channels  SiteController::channelList()
     * @return list<array{label: string, url: string}>
     */
    public static function postPages(BlogPost $post, array $channels): array
    {
        $links = [];
        foreach ($channels as $channel) {
            if (in_array($channel['code'], $post->tags, true)) {
                $links[] = ['label' => "{$channel['name']} entegrasyonu", 'url' => (string) SiteUrl::find('channel', 'tr', $channel['code'])];
            }
        }

        return [...$links, ...self::solutions(array_values(array_unique(array_intersect_key(self::TAG_SOLUTIONS, array_flip($post->tags)))), 'tr')];
    }

    /**
     * @param  list<string>  $slugs  Türkçe adlar
     * @return list<array{label: string, url: string}>
     */
    private static function solutions(array $slugs, string $lang): array
    {
        $menu = array_column([...Solutions::menu($lang), ...Solutions::problemMenu($lang)], null, 'slug');

        return array_map(fn (string $slug): array => ['label' => $menu[$slug]['label'], 'url' => $menu[$slug]['url']], $slugs);
    }

    /**
     * @param  list<string>  $tags
     * @return list<array{label: string, url: string}>
     */
    private function articles(array $tags, string $lang): array
    {
        if ($lang !== 'tr') {
            return [];
        }

        $links = [];
        foreach ([[$this->help, 'site.help.channel'], [$this->blog, 'site.blog.show']] as [$source, $route]) {
            foreach ($source->all() as $post) {
                if (array_intersect($tags, $post->tags) !== []) {
                    $links[] = ['label' => $post->title, 'url' => route($route, $post->slug)];
                }
            }
        }

        return array_slice($links, 0, 3);
    }
}
