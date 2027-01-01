<?php

declare(strict_types=1);

namespace Tests\Feature\Site;

use App\Support\Security\FormShield;
use App\Support\Site\ContactForm;
use App\Support\Site\Landing;
use App\Support\Site\Pairs;
use App\Support\Site\Services;
use App\Support\Site\SiteText;
use App\Support\Site\SiteUrl;
use App\Support\Site\Solutions;
use Database\Seeders\ChannelTypeSeeder;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tanıtım sitesi üç dilde (1 Oca 2027).
 *
 * SÖZLEŞME:
 *   - `SiteUrl::PAGES`'teki her adres açılır ve kendi dilini bildirir.
 *   - Dil seçici aynı sayfanın karşılığına, yoksa o dilin ana sayfasına gider;
 *     tarayıcı diline göre yönlendirme yoktur.
 *   - Almanca sayfada Türkçe menü metni kalmaz.
 *   - Kapalı kanal hiçbir dilde sayfa açmaz.
 */
final class ThreeLanguageSiteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ChannelTypeSeeder::class);
        $this->seed(PlanSeeder::class);
        DB::table('channel_types')->whereIn('code', ['trendyol', 'shopify', 'kaufland'])->update(['is_active' => true]);
        DB::table('channel_types')->where('code', 'etsy')->update(['is_active' => false]);
        // Rehberdeki ekran adları panel diline bağlı; panel Türkçeyken sınanır.
        config(['app.english_panel' => false]);
    }

    /** @return array<string, array{0: string}> */
    public static function langs(): array
    {
        return ['tr' => ['tr'], 'en' => ['en'], 'de' => ['de']];
    }

    /**
     * O dildeki bütün adresler: [sayfa, parametre, adres].
     *
     * @return list<array{0: string, 1: ?string, 2: string}>
     */
    private function pages(string $lang): array
    {
        $out = [];
        foreach (SiteUrl::PAGES as $key => $page) {
            if (! isset($page[$lang])) {
                continue;
            }
            $params = match ($key) {
                'channel' => ['trendyol'],
                'solution' => [...array_keys(Solutions::all()), ...array_keys(Solutions::problems())],
                // Ayrı sayfası olmayan hizmet, hizmetler sayfasının bölümüdür.
                'service' => array_keys(array_filter(Services::all(), fn (array $s): bool => $s['detail'])),
                // İkili sayfası: burada açık olan iki kanalınki, yazıldığı dillerde.
                'pair' => array_values(array_filter(['shopify-trendyol', 'shopify-kaufland'], fn (string $slug): bool => Pairs::has($slug, $lang))),
                'tool' => array_column(Landing::tools(), 'slug'),
                default => [null],
            };
            foreach ($params as $param) {
                $url = SiteUrl::find($key, $lang, $param);
                $this->assertNotNull($url, "{$lang} · {$key} · {$param}");
                $out[] = [$key, $param, $url];
            }
        }

        return $out;
    }

    #[Test]
    #[DataProvider('langs')]
    public function every_page_opens_in_its_own_language(string $lang): void
    {
        $sitemap = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $pages = $this->pages($lang);
        $this->assertGreaterThan(20, count($pages));
        $titles = [];

        foreach ($pages as [$key, $param, $url]) {
            $response = $this->get($url);
            $this->assertSame(200, $response->status(), $url);
            $html = (string) $response->getContent();

            $this->assertStringContainsString("<html lang=\"{$lang}\"", $html, $url);
            $this->assertStringContainsString('<link rel="canonical" href="'.$url.'">', $html, $url);
            $this->assertSame(1, preg_match('#<title>(.+?)</title>#s', $html, $title), $url);
            $this->assertSame(1, preg_match('#<meta name="description" content="[^"]{30,}"#', $html), $url);
            $this->assertStringContainsString("<loc>{$url}</loc>", $sitemap, $url);
            $alternates = SiteUrl::alternates($key, $param);
            if (count($alternates) === 1) {
                // Tek dilde yazılmış sayfa (araçlar, sözlük, bazı ikililer) karşılık İLAN ETMEZ.
                $this->assertStringNotContainsString('rel="alternate" hreflang=', $html, $url);
                $alternates = [];
            }
            foreach ($alternates as $other => $address) {
                $this->assertStringContainsString("hreflang=\"{$other}\" href=\"{$address}\"", $html, $url);
            }
            $titles[] = $title[1];
        }

        $this->assertSame($titles, array_values(array_unique($titles)), 'iki sayfa aynı başlığı taşıyor');
    }

    #[Test]
    #[DataProvider('langs')]
    public function the_switcher_leads_to_the_same_page(string $lang): void
    {
        foreach ($this->pages($lang) as [$key, $param, $url]) {
            $links = $this->switcher($url);

            foreach (SiteText::LANGS as $other) {
                $expected = SiteUrl::find($key, $other, $param) ?? SiteUrl::find('home', $other);
                $this->assertSame($expected, $links[$other], "{$url} → {$other}");
            }
        }
    }

    /** Adresler BEKLENEN METİNLE: eşleme tablosu kendisiyle sınanmaz. */
    #[Test]
    public function the_switcher_pairs_are_the_expected_addresses(): void
    {
        foreach ([
            ['/', '/en', '/de'],
            ['/fiyatlar', '/en/pricing', '/de/preise'],
            ['/cozumler/stok-senkronu', '/en/solutions/inventory-sync', '/de/loesungen/bestandssynchronisation'],
            ['/entegrasyonlar/trendyol', '/en/integrations/trendyol', '/de/integrationen/trendyol'],
            ['/iletisim', '/en/contact', '/de/kontakt'],
        ] as $urls) {
            foreach ($urls as $url) {
                $this->assertSame(array_map(url(...), $urls), array_values($this->switcher($url)), $url);
            }
        }

        // Karşılığı olmayan Türkçe sayfa o dilin ana sayfasına gider.
        $this->assertSame([url('/'), url('/en'), url('/de')], array_values($this->switcher('/blog')));
    }

    /** @return array<string, string> üst menüdeki seçicinin bağlantıları */
    private function switcher(string $url): array
    {
        $response = $this->get($url);
        $this->assertSame(200, $response->status(), $url);
        $html = (string) $response->getContent();
        $this->assertSame(3, preg_match_all('#<nav class="dil .*?</nav>#s', $html, $navs), "{$url}: üstte, telefonda ve altta");
        $this->assertSame(1, substr_count($navs[0][0], 'aria-current="true"'), $url);

        foreach ($navs[0] as $nav) {
            preg_match_all('#<a href="([^"]+)" lang="(\w+)" hreflang="\2"#', $nav, $m);
            $links = array_combine($m[2], $m[1]);
            $this->assertSame(SiteText::LANGS, array_keys($links));
            $first ??= $links;
            $this->assertSame($first, $links, $url);
        }

        return $first;
    }

    /**
     * Üst menüde bayraklı açılır liste; bağlantı adlarında "(İngilizce)",
     * "(Türkisch)" gibi dil etiketi yok (kullanıcı kararı, 1 Oca 2027).
     */
    #[Test]
    public function the_header_switcher_is_a_flag_dropdown_and_links_carry_no_language_label(): void
    {
        foreach (['/', '/en', '/de', '/iletisim', '/de/preise', '/en/docs', '/yasal/privacy'] as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();

            $this->assertSame(1, preg_match('#<nav class="dil dil--ust".*?</nav>#s', $html, $nav), $url);
            $this->assertStringContainsString('<details data-dil>', $nav[0]);
            $this->assertSame(4, substr_count($nav[0], 'class="bayrak"'), $url);
            $this->assertDoesNotMatchRegularExpression('#\((İngilizce|English|Englisch|Türkisch|Turkish)\)#u', $html, $url);
        }
    }

    #[Test]
    public function the_browser_language_never_redirects(): void
    {
        $this->get('/', ['Accept-Language' => 'de-DE,de;q=0.9'])->assertOk()->assertSee('<html lang="tr"', false);
        $this->get('/de', ['Accept-Language' => 'tr-TR'])->assertOk()->assertSee('<html lang="de"', false);
    }

    #[Test]
    public function german_and_english_pages_carry_no_turkish_interface_text(): void
    {
        $words = ['Özellikler', 'Entegrasyonlar', 'Fiyatlar', 'Çözümler', 'Hizmetler', 'İletişim', 'Hakkımızda', 'Giriş yap',
            'Ücretsiz', 'Demo paneli', 'Sık sorulanlar', 'Başlangıç', 'Kurumsal', 'Sınırsız', 'Künye<', 'Menüyü', 'Önceki', 'Sonraki'];

        foreach (['en', 'de'] as $lang) {
            foreach ($this->pages($lang) as [, , $url]) {
                // „Ücretsiz plana geç“ gibi tırnak içindeki adlar Türkçe paneldeki düğmelerdir.
                $html = (string) preg_replace('/[„“"][^„“”"<>]{1,40}[“”"] \((?=[^)]+\))/u', '(', (string) $this->get($url)->getContent());
                foreach ($words as $word) {
                    $this->assertFalse(str_contains($html, $word), "{$url}: {$word}");
                }
                // Türkçe blog ve yardım kılavuzuna sessizce bağlanmaz.
                $this->assertDoesNotMatchRegularExpression('#href="[^"]*/(blog|yardim)[/"]#', $html, $url);
            }
        }
    }

    /** Almancası unutulan metin İngilizceye düşer; menü, düğme ve alt bilgide bu olmamalı. */
    #[Test]
    public function german_pages_carry_no_english_interface_text(): void
    {
        foreach ($this->pages('de') as [, , $url]) {
            $html = (string) $this->get($url)->getContent();
            $text = html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', ' ', $html)));
            preg_match('/[^\n]*\b(the|your|you|and|with|Pricing|Features|Sign in|Try free|Learn more)\b[^\n]*/', $text, $m);
            $this->assertSame([], $m, $url);
        }
    }

    #[Test]
    public function a_closed_channel_has_no_page_in_any_language(): void
    {
        foreach (['/entegrasyonlar', '/en/integrations', '/de/integrationen'] as $base) {
            $this->get("{$base}/trendyol")->assertOk();
            $this->get("{$base}/etsy")->assertNotFound();
            $this->get($base)->assertOk()->assertDontSee("{$base}/etsy");
        }
        foreach (['/en/olmayan', '/de/olmayan', '/de/loesungen/stok-senkronu', '/en/solutions/bestandssynchronisation'] as $url) {
            $this->get($url)->assertNotFound();
        }
    }

    #[Test]
    public function numbers_and_plan_names_follow_the_language(): void
    {
        $this->get('/fiyatlar')->assertSee('1.499 ₺')->assertSee('Başlangıç');
        $this->get('/en/pricing')->assertSee('₺1,499')->assertSee('Professional')->assertDontSee('1.499');
        $this->get('/de/preise')->assertSee('1.499 ₺')->assertSee('Kostenlos')->assertDontSee('1,499');
        $this->assertSame(1, DB::table('plans')->where('name', 'Başlangıç')->count(), 'çeviri veritabanına yazılmaz');
    }

    #[Test]
    public function the_contact_form_answers_in_the_language_of_its_page(): void
    {
        $empty = fn (): array => $this->shieldedForm(ContactForm::FORM, ['email' => 'x', 'message' => 'kurz']);

        $this->from('/de/kontakt')->post('/de/kontakt', $empty())->assertRedirect('/de/kontakt')->assertSessionHasErrors([
            'name' => 'Bitte füllen Sie das Feld „Name“ aus.',
            'email' => 'Bitte geben Sie im Feld „E-Mail“ eine gültige E-Mail-Adresse ein.',
            'message' => 'Das Feld „Nachricht“ muss mindestens 10 Zeichen enthalten.',
        ]);
        $this->from('/en/contact')->post('/en/contact', $empty())->assertRedirect('/en/contact')->assertSessionHasErrors([
            'name' => 'The name field is required.',
        ]);

        // Çok hızlı gönderim: bot kalkanının mesajı da Almanca.
        $this->from('/de/kontakt')->post('/de/kontakt', [...$empty(), FormShield::STAMP => FormShield::stamp(ContactForm::FORM)]);
        $message = (string) session('errors')->first(FormShield::STAMP);
        $this->assertStringContainsString('Sie', $message);
    }
}
