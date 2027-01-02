<?php

declare(strict_types=1);

namespace App\Support\Site;

/**
 * Arama sonucu başlığı ve açıklaması: her sayfanın tek kaynağı.
 *
 * Metinler `resources/content/seo.php`'de. Kanal sayfaları ve kanal
 * rehberleri oradan değil, kanalın YETENEK listesinden kurulur: elle
 * yazılsaydı kanal bir işi bıraktığında arama sonucu onu vaat etmeye
 * devam ederdi. Blog ve yardım yazılarının başlığı ön bilgideki
 * `seo_title`'dan, yoksa yazının kendi başlığından gelir.
 */
final class Seo
{
    public const SUFFIX = ' · 34Pazar';

    /** @var array<string, array<string, array{0: string, 1: string}>>|null */
    private static ?array $texts = null;

    /**
     * @param  string  $key  `seo.php` anahtarı: `home`, `solution:stok-senkronu`, `legal:kunye`
     * @return array{title: string, description: string}
     */
    public static function text(string $key, string $lang): array
    {
        self::$texts ??= require resource_path('content/seo.php');
        [$title, $description] = self::$texts[$key][$lang];

        return ['title' => $title, 'description' => $description];
    }

    /**
     * Kanal sayfası. Yalnız çalışan işler sayılır.
     *
     * @param  array{name: string, works: array<string, bool>}  $channel
     * @return array{title: string, description: string}
     */
    public static function channel(array $channel, string $lang): array
    {
        $t = SiteText::picker($lang);
        $name = $channel['name'];
        $works = fn (string $capability): bool => $channel['works'][$capability] ?? false;
        $orders = $works('order_import');

        $titleItems = array_values(array_filter([
            $works('inventory') ? $t('stok', 'stock', 'Bestand') : null,
            $orders ? $t('sipariş', 'orders', 'Bestellungen') : null,
            $works('price') && $lang !== 'de' ? $t('fiyat', 'prices', '') : null,
        ]));
        $items = array_values(array_filter([
            $works('inventory') ? $t('stok', 'stock', 'Bestand') : null,
            $works('price') ? $t('fiyat', 'prices', 'Preise') : null,
            $works('publishing') ? $t('ürün gönderimi', 'listings', 'Produkte') : null,
            $works('shipment') ? $t('kargo numarası', 'tracking numbers', 'Sendungsnummern') : null,
        ]));

        $title = $t("{$name} entegrasyonu", "{$name} integration", "{$name}-Anbindung");

        return [
            'title' => $titleItems === [] ? $title : $title.': '.SiteText::join($titleItems, $lang),
            'description' => implode(' ', array_filter([
                $t("{$name} mağazanı diğer kanallarınla tek panelden yönet.", "Run {$name} from the same panel as your other sales channels.", "Verbinden Sie {$name} mit Ihren anderen Kanälen."),
                $orders ? $t('Siparişler tek listeye düşer.', 'Orders share one list.', 'Bestellungen stehen in einer Liste.') : null,
                ! $orders && ($channel['marketplace'] ?? false) ? $t("Siparişleri {$name} panelinden yönetirsin.", "You manage orders in the {$name} panel.", "Bestellungen verwalten Sie im Panel von {$name}.") : null,
                $items === [] ? null : $t("34Pazar'dan yönetilir: ", 'Managed in 34Pazar: ', 'In 34Pazar verwaltet: ').SiteText::join($items, $lang).'.',
            ])),
        ];
    }

    /**
     * Kanal bağlama rehberi (/yardim/{kanal}, yalnız Türkçe).
     *
     * @param  array{name: string}  $channel
     * @param  array<string, mixed>  $form  ChannelConnectForm::present()
     * @return array{title: string, description: string}
     */
    public static function channelGuide(array $channel, array $form, bool $installOnly): array
    {
        $name = $channel['name'];

        // Formda gizli alan yoksa "API bilgisi nereden alınır" diye bir soru da yok.
        return ($form['secretFields'] ?? []) !== [] && ! $installOnly
            ? [
                'title' => "{$name} API bilgileri nereden alınır?",
                'description' => "{$name} mağazanı bağlamak için hangi API bilgileri gerekir, {$name} tarafında nerede bulunur, 34Pazar'a nasıl girilir? Alan alan bağlama rehberi.",
            ]
            : [
                'title' => "{$name} mağazası nasıl bağlanır?",
                'description' => "{$name} mağazanı 34Pazar'a bağlama adımları: {$name} tarafındaki hazırlık, izin ekranı ve stok ile fiyat gönderimini ne zaman açacağın.",
            ];
    }

    /** @return array{title: string, description: string} */
    public static function post(BlogPost $post): array
    {
        return ['title' => $post->seoTitle ?? $post->title, 'description' => $post->description];
    }

    /** `<title>`: marka adı zaten geçiyorsa ikinci kez eklenmez. */
    public static function fullTitle(string $title): string
    {
        return str_contains($title, '34Pazar') ? $title : $title.self::SUFFIX;
    }
}
