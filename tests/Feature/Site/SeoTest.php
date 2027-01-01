<?php

declare(strict_types=1);

namespace Tests\Feature\Site;

use App\Support\Site\SiteText;
use Database\Seeders\ChannelTypeSeeder;
use Database\Seeders\PlanSeeder;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Arama motorunun gördüğü her şey (1 Oca 2027 · SEO turu).
 *
 * Sayfa listesi elle yazılmaz: kurallar SİTE HARİTASINDAKİ her adreste
 * sınanır. Yeni sayfa haritaya girdiği an aynı kurallara tabi olur.
 */
final class SeoTest extends TestCase
{
    use RefreshDatabase;

    /** Dizine girmemesi gereken, siteden bağlantı alan adresler. */
    private const NOT_INDEXED = ['/login', '/register', '/demo', '/panel'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ChannelTypeSeeder::class);
        $this->seed(PlanSeeder::class);
        DB::table('channel_types')->whereIn('code', ['trendyol', 'hepsiburada', 'n11', 'shopify', 'woocommerce', 'ikas', 'ticimax', 'ebay', 'kaufland'])->update(['is_active' => true]);
        DB::table('channel_types')->where('code', 'etsy')->update(['is_active' => false]);
    }

    /** @return array<string, array<string, string>> adres → hreflang eşleri (haritadaki) */
    private function sitemap(): array
    {
        $dom = new DOMDocument;
        $this->assertTrue($dom->loadXML((string) $this->get('/sitemap.xml')->assertOk()->getContent()));

        $out = [];
        foreach ($dom->getElementsByTagName('url') as $url) {
            /** @var DOMElement $url */
            $links = [];
            foreach ($url->getElementsByTagNameNS('http://www.w3.org/1999/xhtml', 'link') as $link) {
                $links[$link->getAttribute('hreflang')] = $link->getAttribute('href');
            }
            $loc = $url->getElementsByTagName('loc')->item(0)->textContent;
            $this->assertArrayNotHasKey($loc, $out, "Haritada iki kez: {$loc}");
            $out[$loc] = $links;
        }

        return $out;
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($dom);
    }

    private static function squish(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function path(string $url): string
    {
        return '/'.trim((string) parse_url($url, PHP_URL_PATH), '/');
    }

    #[Test]
    public function every_sitemap_page_follows_the_search_rules(): void
    {
        $sitemap = $this->sitemap();
        $this->assertGreaterThan(100, count($sitemap));

        $titles = $descriptions = $headings = $linked = $mainLinked = [];

        foreach ($sitemap as $url => $alternates) {
            $response = $this->get($url);
            $this->assertSame(200, $response->getStatusCode(), "Haritadaki adres açılmıyor: {$url}");
            $x = $this->xpath((string) $response->getContent());
            $text = fn (string $query): string => self::squish((string) $x->evaluate("string({$query})"));

            $lang = $text('/html/@lang');
            $title = $text('//title');
            $description = $text('//meta[@name="description"]/@content');

            $this->assertLessThanOrEqual(62, mb_strlen($title), "Başlık uzun: {$url} ({$title})");
            $this->assertGreaterThanOrEqual(30, mb_strlen($title), "Başlık kısa: {$url} ({$title})");
            $this->assertStringContainsString('34Pazar', $title);
            $this->assertSame(1, substr_count($title, '34Pazar'), "Marka adı iki kez: {$url}");
            $this->assertLessThanOrEqual(160, mb_strlen($description), "Açıklama uzun: {$url}");
            $this->assertGreaterThanOrEqual(110, mb_strlen($description), "Açıklama kısa: {$url}");
            $this->assertMatchesRegularExpression('/[.?!]$/u', $description, "Açıklama yarım: {$url}");
            $this->assertDoesNotMatchRegularExpression('/(\.\.\.|…)$/u', $description, "Açıklama kırpılmış: {$url}");
            $this->assertSame(1, $x->query('//h1')->length, "Tek H1 olmalı: {$url}");

            $this->assertSame($url, $text('//link[@rel="canonical"]/@href'), "Canonical kendini göstermiyor: {$url}");
            $this->assertSame($url, $text('//meta[@property="og:url"]/@content'));
            $this->assertSame(0, $x->query('//meta[@name="robots"]')->length, "Haritadaki sayfa robots etiketi taşıyor: {$url}");
            $this->assertSame(0, $x->query('//img[not(@alt)]')->length, "Alt metni olmayan görsel: {$url}");

            foreach (['başlık' => &$titles, 'açıklama' => &$descriptions] as $ne => &$list) {
                $value = $ne === 'başlık' ? $title : $description;
                $this->assertArrayNotHasKey($value, $list, "Aynı {$ne}: {$url} ve ".($list[$value] ?? ''));
                $list[$value] = $url;
            }
            unset($list);
            $heading = $lang.$text('//h1');
            $this->assertArrayNotHasKey($heading, $headings, "Aynı H1: {$url} ve ".($headings[$heading] ?? ''));
            $headings[$heading] = $url;

            $this->assertHreflang($x, $url, $lang, $alternates, $sitemap);
            $this->assertShareImage($text('//meta[@property="og:image"]/@content'), $url);
            $this->assertStructuredData($x, $url);

            foreach ($x->query('//a[@href]') as $a) {
                /** @var DOMElement $a */
                $target = strtok($a->getAttribute('href'), '?#') ?: '';
                if (str_starts_with($target, url('/')) && $target !== $url) {
                    $linked[$target] = $lang;
                    $inMain = $x->query('ancestor::main', $a)->length > 0;
                    $mainLinked[$target] = ($mainLinked[$target] ?? false) || $inMain;
                }
            }
        }

        foreach (array_keys($sitemap) as $url) {
            if (in_array(self::path($url), ['/', '/en', '/de'], true) || str_contains($url, '/yasal/')) {
                continue;
            }
            $this->assertTrue($mainLinked[$url] ?? false, "Yetim sayfa, hiçbir gövdeden bağlantı almıyor: {$url}");
        }

        foreach (array_diff(array_map(self::path(...), array_keys($linked)), array_map(self::path(...), array_keys($sitemap))) as $outside) {
            $this->assertContains($outside, self::NOT_INDEXED, "Siteden bağlanan ama haritada olmayan adres: {$outside}");
        }
    }

    /**
     * Sayfadaki ve haritadaki eşler aynı, kendine dönük ve karşılıklıdır.
     *
     * @param  array<string, string>  $alternates
     * @param  array<string, array<string, string>>  $sitemap
     */
    private function assertHreflang(DOMXPath $x, string $url, string $lang, array $alternates, array $sitemap): void
    {
        $onPage = [];
        foreach ($x->query('//link[@rel="alternate"][@hreflang]') as $link) {
            /** @var DOMElement $link */
            $onPage[$link->getAttribute('hreflang')] = $link->getAttribute('href');
        }
        $this->assertEquals($alternates, $onPage, "Harita ile sayfanın hreflang'i farklı: {$url}");

        if ($alternates === []) {
            return;
        }

        $this->assertSame($url, $alternates[$lang] ?? null, "Kendine dönük hreflang yok: {$url}");
        $this->assertSame($alternates['tr'] ?? $alternates['en'], $alternates['x-default']);
        foreach (array_intersect_key($alternates, array_flip(SiteText::LANGS)) as $other) {
            $this->assertEquals($alternates, $sitemap[$other] ?? null, "Karşılıksız hreflang: {$url} → {$other}");
        }
    }

    private function assertShareImage(string $image, string $url): void
    {
        $file = public_path(ltrim((string) parse_url($image, PHP_URL_PATH), '/'));
        $this->assertFileExists($file, "Paylaşım görseli yok: {$url}");
        $this->assertSame([1200, 630], array_slice((array) getimagesize($file), 0, 2));
    }

    private function assertStructuredData(DOMXPath $x, string $url): void
    {
        $visible = [];
        foreach ($x->query('//main//details') as $item) {
            $visible[self::squish((string) $x->evaluate('string(summary)', $item))] = self::squish((string) $x->evaluate('string(div)', $item));
        }

        foreach ($x->query('//script[@type="application/ld+json"]') as $script) {
            $data = json_decode($script->textContent, true);
            $this->assertIsArray($data, "Bozuk JSON-LD: {$url}");
            $this->assertSame('https://schema.org', $data['@context'] ?? null);

            // Adres/telefon yalnız künye ve iletişimde; puan ve yorum verimiz yok.
            foreach (['PostalAddress', 'telephone', 'aggregateRating', 'review"'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $script->textContent, $url);
            }

            if (($data['@type'] ?? null) === 'FAQPage') {
                $this->assertNotEmpty($data['mainEntity']);
                foreach ($data['mainEntity'] as $question) {
                    $name = self::squish($question['name']);
                    $this->assertArrayHasKey($name, $visible, "Görünmeyen soru işaretlenmiş: {$url}");
                    $this->assertSame(self::squish(strip_tags($visible[$name])), self::squish($question['acceptedAnswer']['text']), $url);
                }
            }

            if (($data['@type'] ?? null) === 'BreadcrumbList') {
                $last = end($data['itemListElement']);
                $this->assertSame($url, $last['item'], "Kırıntının son adımı sayfanın kendisi değil: {$url}");
            }

            if (($data['@type'] ?? null) === 'SoftwareApplication') {
                $this->assertEqualsCanonicalizing(
                    DB::table('plans')->where('is_public', true)->pluck('price_monthly')->map(fn ($p): string => number_format((float) $p, 2, '.', ''))->all(),
                    array_column($data['offers'], 'price'),
                );
                $this->assertSame(['TRY'], array_values(array_unique(array_column($data['offers'], 'priceCurrency'))));
            }
        }
    }

    #[Test]
    public function home_pages_mark_up_the_site_and_services_mark_up_the_service(): void
    {
        foreach (['/', '/en', '/de'] as $home) {
            $this->get($home)->assertSee('"@type":"WebSite"', false)->assertSee('"@type":"SoftwareApplication"', false);
        }
        foreach (['/hizmetler', '/en/services', '/de/leistungen', '/hizmetler/kurulum-ve-veri-tasima'] as $page) {
            $this->get($page)->assertSee('"@type":"Service"', false);
        }
    }

    /** Arama motoru noindex'i ancak sayfayı okuyabilirse görür. */
    #[Test]
    public function account_pages_are_noindex_and_crawlable(): void
    {
        $robots = (string) file_get_contents(public_path('robots.txt'));

        foreach (['/login', '/register', '/forgot-password'] as $path) {
            $this->get($path)->assertOk()->assertSee('<meta name="robots" content="noindex">', false);
            $this->assertStringNotContainsString("Disallow: {$path}", $robots);
        }
    }

    #[Test]
    public function unknown_addresses_answer_404(): void
    {
        foreach (['/olmayan-sayfa', '/en/olmayan', '/cozumler/olmayan', '/blog/olmayan', '/yardim/olmayan', '/yasal/olmayan', '/entegrasyonlar/etsy'] as $path) {
            $this->get($path)->assertNotFound();
        }
    }

    /** `/index.php/fiyatlar` aynı sayfanın ikinci kopyasıdır; kalıcı yönlenir. */
    #[Test]
    public function index_php_copies_redirect_permanently(): void
    {
        $server = ['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => public_path('index.php')];

        $response = $this->call('GET', '/index.php/fiyatlar?a=1', [], [], [], $server);

        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('http://localhost/fiyatlar?a=1', str_replace(config('app.url'), 'http://localhost', (string) $response->headers->get('Location')));
    }
}
