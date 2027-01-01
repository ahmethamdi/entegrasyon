<?php

namespace Tests\Feature\Site;

use App\Domain\Channels\Certification\ChannelCapability;
use App\Domain\Channels\Certification\ChannelCertification;
use App\Support\Site\Landing;
use App\Support\Site\Pairs;
use App\Support\Site\SiteUrl;
use Database\Seeders\ChannelTypeSeeder;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Arama için açılan sayfalar: kanal ikilileri, araçlar, sözlük.
 *
 * İkilide korunan iki söz: kapalı kanalın sayfası YOKTUR ve metin o iki
 * kanalın gerçek yeteneklerine dayanır (ad değiştirilmiş kopya değildir).
 * Başlık, açıklama, hreflang ve şema bütün adreslerde SeoTest'te sınanır.
 */
class LandingPagesTest extends TestCase
{
    use RefreshDatabase;

    private const OPEN = ['trendyol', 'hepsiburada', 'n11', 'shopify', 'woocommerce', 'ikas', 'ticimax', 'ebay', 'kaufland'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ChannelTypeSeeder::class);
        $this->seed(PlanSeeder::class);
        DB::table('channel_types')->update(['is_active' => false]);
        DB::table('channel_types')->whereIn('code', self::OPEN)->update(['is_active' => true]);
    }

    #[Test]
    public function every_written_pair_opens_and_shows_what_the_channel_record_says(): void
    {
        foreach (Pairs::all() as $slug => $pair) {
            foreach (['tr', 'en', 'de'] as $lang) {
                if (! Pairs::has($slug, $lang)) {
                    continue;
                }
                $html = (string) $this->get((string) SiteUrl::find('pair', $lang, $slug))->assertOk()->getContent();

                foreach ($pair['channels'] as $code) {
                    foreach (['inventory', 'order_import', 'price', 'publishing', 'shipment'] as $is) {
                        $works = app(ChannelCertification::class)->cell($code, ChannelCapability::from($is))['status']->works();
                        $this->assertSame(1, preg_match('#data-is="'.$code.':'.$is.'">\s*<span class="(fk-tick|fk-none)"#', $html, $m), "{$slug} {$lang} {$code} {$is}");
                        $this->assertSame($works ? 'fk-tick' : 'fk-none', $m[1], "{$slug} {$lang} {$code} {$is}");
                    }
                }
            }
        }
    }

    /** Metin yazılırken dayanılan yetenekler değişirse sayfa metni yeniden okunmalıdır. */
    #[Test]
    public function pair_texts_rest_on_capabilities_that_still_hold(): void
    {
        foreach (Pairs::all() as $slug => $pair) {
            foreach (['works' => true, 'manual' => false] as $key => $expected) {
                foreach ($pair[$key] as $code => $capabilities) {
                    $this->assertContains($code, $pair['channels'], $slug);
                    foreach ($capabilities as $capability) {
                        $this->assertSame($expected, app(ChannelCertification::class)->cell($code, ChannelCapability::from($capability))['status']->works(), "{$slug}: {$code} {$capability}");
                    }
                }
            }
        }
    }

    #[Test]
    public function pair_page_disappears_in_every_language_when_one_channel_closes(): void
    {
        DB::table('channel_types')->where('code', 'kaufland')->update(['is_active' => false]);
        $sitemap = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $closed = 0;

        foreach (array_keys(Pairs::all()) as $slug) {
            if (! str_contains($slug, 'kaufland')) {
                continue;
            }
            foreach (['tr', 'en', 'de'] as $lang) {
                $url = SiteUrl::find('pair', $lang, $slug);
                if ($url === null) {
                    continue;
                }
                $closed++;
                $this->get($url)->assertNotFound();
                $this->assertStringNotContainsString($url, $sitemap);
                foreach ([SiteUrl::find('channels', $lang), SiteUrl::find('channel', $lang, 'shopify')] as $hub) {
                    $this->assertStringNotContainsString($url, (string) $this->get((string) $hub)->assertOk()->getContent(), (string) $hub);
                }
            }
        }
        $this->assertGreaterThan(1, $closed);
        $this->get((string) SiteUrl::find('pair', 'tr', 'shopify-trendyol'))->assertOk();
    }

    #[Test]
    public function pair_without_a_translation_has_no_page_in_that_language(): void
    {
        $this->assertFalse(Pairs::has('trendyol-hepsiburada', 'de'));
        $this->get('/de/verbinden/trendyol-hepsiburada')->assertNotFound();
        $this->get('/en/connect/trendyol-hepsiburada')->assertNotFound();
        $this->get('/entegrasyon/shopify-kaufland')->assertNotFound();
        $this->get('/entegrasyon/olmayan-ikili')->assertNotFound();
    }

    /** Kapı sayfası koruması: iki ikili aynı paragrafı, adımı ya da cevabı paylaşamaz. */
    #[Test]
    public function pairs_do_not_share_paragraphs(): void
    {
        $seen = [];
        foreach (Pairs::all() as $slug => $pair) {
            foreach (['tr', 'en', 'de'] as $lang) {
                if (! Pairs::has($slug, $lang)) {
                    continue;
                }
                $page = $pair[$lang];
                $texts = [$page['lead'], ...array_column($page['parts'], 1), ...array_column($page['faqs'], 'a')];
                // Kanal adları silinince aynı kalan metin, adı değiştirilmiş kopyadır.
                foreach ($texts as $text) {
                    $bare = trim((string) preg_replace('/\s+/', ' ', str_ireplace([...self::OPEN], '', $text)));
                    $this->assertArrayNotHasKey($bare, $seen, "{$slug} ({$lang}) ile ".($seen[$bare] ?? '').' aynı metni taşıyor: '.$text);
                    $seen[$bare] = "{$slug} ({$lang})";
                }
                $body = implode(' ', [...$texts, $page['h1'], ...array_column($page['parts'], 0), ...array_column($page['faqs'], 'q'), ...array_merge(...$page['steps']), ...$page['limits']]);
                $this->assertGreaterThan(300, count((array) preg_split('/\s+/u', trim($body))), "{$slug} {$lang} dolu bir sayfa değil.");
            }
        }
    }

    #[Test]
    public function tools_send_nothing_and_never_suggest_a_commission_rate(): void
    {
        foreach (Landing::tools() as $tool) {
            $html = (string) $this->get($tool['url'])->assertOk()->getContent();
            preg_match('#<main.*?</main>#s', $html, $main);
            $this->assertStringNotContainsString('action=', $main[0], $tool['slug']);
            $this->assertStringContainsString('<noscript', $html, $tool['slug']);

            preg_match_all('#<input[^>]*komisyon[^>]*>#i', $main[0], $inputs);
            foreach ($inputs[0] as $input) {
                $this->assertDoesNotMatchRegularExpression('#\b(value|placeholder)="[^"]*\d#', $input, $tool['slug']);
            }
        }

        $js = (string) file_get_contents(resource_path('js/araclar.js'));
        $this->assertDoesNotMatchRegularExpression('/fetch\(|XMLHttpRequest|sendBeacon|WebSocket|localStorage|document\.cookie/', $js);
    }

    #[Test]
    public function glossary_terms_have_stable_unique_anchors_and_working_links(): void
    {
        $terms = Landing::glossary();
        $ids = array_column($terms, 'id');
        $this->assertSame($ids, array_unique($ids));
        $html = (string) $this->get('/sozluk')->assertOk()->getContent();

        foreach ($terms as $term) {
            $this->assertStringContainsString('id="'.$term['id'].'"', $html);
            if ($term['link'] !== null) {
                $this->get($term['link'][1])->assertOk();
            }
        }
        foreach (['sku', 'barkod', 'buybox', 'varyant', 'mutabakat'] as $id) {
            $this->assertContains($id, $ids);
        }
    }

    #[Test]
    public function menu_lists_only_pages_that_open(): void
    {
        $menu = Landing::menu('tr');
        $this->assertCount(4, $menu);
        foreach ($menu as [$label, $url, $hint]) {
            $this->assertNotSame('', $label);
            $this->assertNotSame('', $hint);
            $this->get($url)->assertOk();
        }
        $this->assertSame([], Landing::menu('en'));
        $this->assertSame([], Landing::menu('de'));
    }
}
