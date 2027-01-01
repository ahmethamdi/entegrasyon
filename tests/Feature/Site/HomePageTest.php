<?php

declare(strict_types=1);

namespace Tests\Feature\Site;

use App\Domain\Billing\Models\Plan;
use App\Domain\Channels\Adapters\Trendyol\TrendyolAdapter;
use App\Domain\Channels\Adapters\WooCommerce\WooCommerceAdapter;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\ChannelLogo;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\DemoAccount;
use App\Support\Site\Seo;
use App\Support\Site\Solutions;
use Database\Seeders\ChannelTypeSeeder;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tanıtım sitesi (Blade) — herkese açık sayfalar.
 *
 * DEĞİŞMEZ KURAL — SİTE VERİ UYDURMAZ (SiteController):
 *   Fiyatlar `plans` tablosundan, kanallar `channel_types`'tan gelir.
 *   Testler sayfanın SABİT bir metin değil veritabanını yansıttığını
 *   doğrular: gizli plan sitede görünmemeli, kapalı kanal "Yakında"
 *   olarak durmalı, tanımsız kanalın sayfası hiç açılmamalı.
 */
final class HomePageTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: string}> */
    public static function marketingPages(): array
    {
        return [
            'ana sayfa' => ['/', 'Sık sorulanlar'],
            'özellikler' => ['/ozellikler', 'Tek stok, bütün kanallar.'],
            'fiyatlar' => ['/fiyatlar', 'Aylık paketler. Bütün kanallar her pakette.'],
            'entegrasyonlar' => ['/entegrasyonlar', 'Bir panel, bütün satış kanalların.'],
            'hakkımızda' => ['/hakkimizda', "34Pazar'ı 34Devs yapıyor."],
            'iletişim' => ['/iletisim', 'Bize'],
        ];
    }

    /** Her tanıtım sayfası misafire açılır ve kendi içeriğini taşır. */
    #[Test]
    #[DataProvider('marketingPages')]
    public function marketing_page_renders_for_guest(string $url, string $text): void
    {
        $this->seedChannels();

        $this->get($url)
            ->assertOk()
            // Kaçışsız karşılaştırma: şablondaki düz kesme işareti (34Pazar'ı) birebir aranır.
            ->assertSee($text, false)
            // Misafire kayıt çağrısı gider, "Panele git" değil.
            ->assertSee('Ücretsiz dene')
            ->assertDontSee('Panele git');
    }

    /**
     * Fiyatlar veritabanından gelir, Türk biçimiyle yazılır ve YALNIZ
     * herkese açık planlar listelenir.
     *
     * Gizli plan (ör. tek müşteriye özel fiyat) sitede görünseydi her
     * ziyaretçi o fiyatı isterdi.
     */
    #[Test]
    public function home_shows_public_plan_prices_from_the_database(): void
    {
        (new PlanSeeder)->run();

        Plan::query()->create([
            'code' => 'gizli-ozel',
            'name' => 'Gizli Özel Teklif',
            'price_monthly' => 77,
            'limits' => [],
            'is_public' => false,
        ]);

        $response = $this->get('/')->assertOk();

        // Seed değerleri: 499 / 1499 / 3999 → "1.499 ₺" biçimi; 0 → "Ücretsiz".
        $response->assertSee('499 ₺')
            ->assertSee('1.499 ₺')
            ->assertSee('3.999 ₺')
            ->assertSee('Ücretsiz')
            // null limit = sınırsız (Kurumsal).
            ->assertSee('Sınırsız')
            ->assertDontSee('Gizli Özel Teklif')
            ->assertDontSee('77 ₺');
    }

    /**
     * Ana sayfa kenardan kenara videoyla açılır (kullanıcı kararı, 1 Oca 2027).
     * Kare ilk boyamada <picture> ile gelir; video adresi `data-`dadır, yani
     * hareket azaltan ya da JS'siz ziyaretçiye hiç inmez ve durdurulabilir
     * (WCAG 2.2.2). Panelin GERÇEK ekranı kendi bölümünde durur (telefonda
     * panelin mobil görüntüsü). Üst şerit ve telefon numarası YOK.
     */
    #[Test]
    public function home_opens_with_a_pausable_video_and_shows_the_real_panel(): void
    {
        $this->seedChannels();

        $html = $this->get('/')->assertOk()->getContent();

        $files = ['videos/acilis.mp4', 'videos/acilis-mobil.mp4', 'images/site/ana/acilis.webp', 'images/site/ana/acilis-mobil.webp', 'images/site/ana/hero.webp', 'images/site/ana/heromob.webp', 'images/site/ana/kapanis.webp', 'images/site/ana/34pazar-isaret-beyaz.svg'];
        foreach ($files as $file) {
            $this->assertStringContainsString($file, $html);
            $this->assertFileExists(public_path($file));
        }

        $this->assertSame(1, preg_match('#<video[^>]*>#', $html, $video));
        $this->assertStringContainsString(' muted', $video[0]);
        $this->assertStringNotContainsString('autoplay', $video[0]);
        $this->assertDoesNotMatchRegularExpression('#\ssrc=#', $video[0]);
        $this->assertStringContainsString('data-acilis-dur', $html);
        $this->assertStringNotContainsString('class="dg', $html);
        $this->assertStringNotContainsString('Nilvera ile e-fatura', $html);
        $this->assertStringNotContainsString('on-navy', $html);
        // 1 Oca 2027: kişisel numaralı üst şerit kaldırıldı (kullanıcı kararı).
        $this->assertStringNotContainsString('class="topbar"', $html);
        $this->assertStringNotContainsString(config('site.whatsapp_display'), $html);
        $this->assertStringNotContainsString('tel:', $html);
    }

    /**
     * En üst şeridin tamamı demo panele gider; demo kapalıysa şerit ve
     * menüdeki demo kartı hiç çizilmez (404'e bağlantı verilmez).
     */
    #[Test]
    public function the_top_strip_opens_the_demo_panel_only_when_the_demo_is_on(): void
    {
        $this->seed([ChannelTypeSeeder::class, PlanSeeder::class]);
        DemoAccount::forget();
        config(['entegrasyon.demo.enabled' => true]);
        $this->artisan('demo:install')->assertSuccessful();

        foreach (['/' => 'Demo paneli aç', '/en/pricing' => 'Open the demo panel', '/de' => 'Demo-Panel öffnen'] as $url => $label) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertSame(1, preg_match('#<a href="([^"]+)" class="ust-serit".*?</a>#s', $html, $strip), $url);
            $this->assertSame(route('demo'), $strip[1]);
            $this->assertStringContainsString($label, $strip[0]);
        }

        config(['entegrasyon.demo.enabled' => false]);
        $html = (string) $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('ust-serit', $html);
        $this->assertStringNotContainsString(route('demo'), $html);
    }

    /**
     * Ürün tek kaydırıcıda anlatılır: her slaytta iş fotoğrafı ve panelin
     * gerçek ekranı. Bölüm zemini yalnız beyaz ve açık gri; dört zemin adı
     * aynı tona bağlı (kullanıcı kararı, 1 Oca 2027: "farklı renklerde
     * bölüm yapma"). Oklar JS'siz gizli, şerit yine kaydırılır.
     */
    #[Test]
    public function home_tells_the_product_in_one_slider_on_a_single_ground_colour(): void
    {
        $this->seedChannels();

        $html = $this->get('/')->assertOk()->getContent();

        foreach (['stok' => 'stok', 'siparis' => 'siparis', 'fiyat' => 'kural', 'kargo' => 'kargo', 'kazanc' => 'hero'] as $scene => $shot) {
            foreach (["images/site/ana/sahne-{$scene}.webp", "images/site/ana/{$shot}.webp"] as $file) {
                $this->assertStringContainsString($file, $html);
                $this->assertFileExists(public_path($file));
            }
        }
        $this->assertSame(5, substr_count($html, 'data-kaydir-git='));
        $this->assertSame(2, substr_count($html, 'data-kaydir-oklar hidden'));
        $this->assertDoesNotMatchRegularExpression('#class="[^"]*(ana-kutu|bg-tint-)#', $html);

        preg_match_all('/--color-tint-\w+:\s*([^;]+);/', (string) file_get_contents(resource_path('css/site.css')), $tints);
        $this->assertCount(4, $tints[1]);
        $this->assertCount(1, array_unique($tints[1]));
    }

    /**
     * Alt bilgi: kapanış cümlesi TEK yerde (çağrı bandı ayrıca çizilmez),
     * sayfanın verdiği başlık genel cümlenin yerine geçer; e-posta var,
     * adres ve şehir yok (kullanıcı kararı, 1 Oca 2027).
     */
    #[Test]
    public function footer_carries_the_closing_call_and_only_the_email(): void
    {
        $this->seedChannels();

        $footer = fn (string $url): string => strstr($this->get($url)->assertOk()->getContent(), '<footer');

        $home = $footer('/');
        $this->assertStringContainsString('Mağazalarını bugün tek panele topla.', $home);
        $this->assertStringContainsString('mailto:'.config('site.contact_email'), $home);
        $this->assertStringContainsString('Künye', $home);
        // Ekran genişliğinde dev logo yok; logo bağlantı boyunda bir kez.
        $this->assertStringNotContainsString('alt__isaret', $home);
        $this->assertSame(1, substr_count($home, '34pazar-isaret-beyaz.svg'));
        foreach (['street', 'postal_code', 'city', 'country'] as $key) {
            $this->assertStringNotContainsString((string) config("site.{$key}"), $home, $key);
        }

        $services = $footer('/hizmetler/kurulum-ve-veri-tasima');
        $this->assertStringContainsString('Geçişi birlikte planlayalım.', $services);
        $this->assertStringNotContainsString('Mağazalarını bugün tek panele topla.', $services);
        $this->assertSame(1, substr_count($services, '<h2'));
        // Çağrı partial'ı olmayan sayfada da kapanış genel cümleyle durur.
        $this->assertStringContainsString('Mağazalarını bugün tek panele topla.', $footer('/iletisim'));
    }

    /**
     * "Üç adımda kurulur" adımları panelden gerçek
     * görsel taşır: webp, genişlik/yükseklik öznitelikli (CLS 0), lazy.
     * Çözüm sayfalarının görselleri: SiteSprintOneTest.
     */
    #[Test]
    public function step_rows_show_real_panel_shots_all_or_nothing(): void
    {
        $this->seedChannels();

        foreach (require resource_path('content/step-shots.php') as $name => $shot) {
            $this->assertFileExists(public_path("images/site/adim/{$name}.webp"));
        }

        $home = $this->get('/')->assertOk()->getContent();
        $this->assertSame(3, substr_count($home, 'class="step-shot"'));
        $this->assertMatchesRegularExpression('#<img src="[^"]+/images/site/adim/kanal-bagla\.webp" alt="[^"]+" width="\d+" height="\d+" loading="lazy"#', $home);
        $this->assertStringContainsString('/images/site/adim/ice-aktar-en.webp', $this->get('/en')->getContent());
    }

    /** /en ana sayfası İngilizce, hreflang ile TR'ye bağlı ve site haritasında. */
    #[Test]
    public function english_home_renders_and_links_back(): void
    {
        $this->seedChannels();
        (new PlanSeeder)->run();

        $this->get('/en')
            ->assertOk()
            ->assertSee('<html lang="en">', false)
            ->assertSeeText('All your stores, one panel.')
            ->assertSee('E-invoices / month')
            ->assertSee('hreflang="tr"', false);

        $this->get('/')->assertSee('E-fatura / ay')->assertSee('hreflang="en"', false);
        $this->assertStringContainsString('/en</loc>', $this->get('/sitemap.xml')->getContent());
    }

    /** Fiyat sayfası da aynı tabloyu okur ve aylık olduğunu söyler. */
    #[Test]
    public function pricing_page_lists_plans_from_the_database(): void
    {
        (new PlanSeeder)->run();

        $this->get('/fiyatlar')
            ->assertOk()
            ->assertSee('Başlangıç')
            ->assertSee('Profesyonel')
            ->assertSee('Kurumsal')
            ->assertSee('1.499 ₺')
            ->assertSee('Kart bilgisi gerekmez')
            ->assertSee('Aylık ödeme, yıllık peşin yok');
    }

    /**
     * Paketler kullanıcı ve e-fatura sayısıyla da ayrılır (S6, S7) — tablo
     * bunu söyler; "yalnız ürün ve kanal" cümlesi geri gelmesin. AI öneri
     * hakkı yalnız özellik açıkken satılır: anahtarsız kapalı bir özelliği
     * pakette göstermek yanlış vaat olurdu.
     */
    #[Test]
    public function pricing_shows_user_and_invoice_limits_and_ai_only_when_enabled(): void
    {
        (new PlanSeeder)->run();
        config(['entegrasyon.ai.enabled' => true, 'entegrasyon.ai.api_key' => '']);

        $this->get('/fiyatlar')
            ->assertOk()
            ->assertSee('<th scope="row">Kullanıcı</th>', false)
            ->assertSee('E-fatura / ay (Nilvera)')
            ->assertDontSee('AI önerisi / ay')
            ->assertDontSee('yalnız ürün ve kanal sayısıyla');

        config(['entegrasyon.ai.api_key' => 'sk-test']);

        $this->get('/fiyatlar')->assertSee('AI önerisi / ay')->assertSee('10.000');
    }

    /**
     * Kapalı kanal listede kalır ama "Yakında" diye durur.
     *
     * Bayrak yanlış okunsaydı desteklemediğimiz bir kanalı satmış olurduk.
     */
    #[Test]
    public function inactive_channel_is_not_listed(): void
    {
        // 1 Oca 2027 kullanıcı kararı: sitede "Yakında" yok, kapalı kanal görünmez.
        $this->seedChannels();

        $this->get('/entegrasyonlar')
            ->assertOk()
            ->assertSee('WooCommerce')
            ->assertDontSee('Kapalı Kanal')
            ->assertDontSee('Yakında')
            // Açık kanalda "Aktif" rozeti gösterilmez (24 Eki kullanıcı kararı).
            ->assertDontSee('<span class="badge badge--active">Aktif</span>', false);
    }

    /**
     * Kanal kartı yerel logoyu taşır (CDN yok) ve alt metni markayı adlandırır;
     * yazı-logosunda ad ikinci kez görünmez (yalnız ekran okuyucuya).
     */
    #[Test]
    public function channel_cards_show_local_brand_logos(): void
    {
        $this->seedChannels();

        $html = $this->get('/entegrasyonlar')->assertOk()->getContent();

        // Kartlarda AYNI boyutlu kare ikon kutusu; ad her zaman yazı.
        $this->assertStringContainsString('/images/channels/icon/woocommerce.svg', $html);
        $this->assertStringContainsString('channel-icon size-10', $html);
        $this->assertStringNotContainsString('logo-strip', $this->get('/')->getContent());
        $this->assertStringNotContainsString('cdn.jsdelivr', $html);
        $this->assertTrue(ChannelLogo::isWordmark('hepsiburada'));
        $this->assertFalse(ChannelLogo::isWordmark('woocommerce'));
        $this->assertNull(ChannelLogo::url('../etc/passwd'));
    }

    /**
     * Çözüm sayfaları TR ve EN açılır, birbirine hreflang ile bağlanır, SSS
     * JSON-LD taşır ve site haritasında durur; bilinmeyen çözüm 404.
     */
    #[Test]
    public function solution_pages_render_in_both_languages_and_are_in_the_sitemap(): void
    {
        $this->seedChannels();

        foreach (Solutions::all() as $slug => $solution) {
            $this->get("/cozumler/{$slug}")
                ->assertOk()
                ->assertSee($solution['tr']['h1'])
                ->assertSee('hreflang="en"', false)
                ->assertSee('"@type":"FAQPage"', false);

            $this->get("/en/solutions/{$solution['en_slug']}")
                ->assertOk()
                ->assertSee('<html lang="en">', false)
                ->assertSee(Seo::fullTitle(Seo::text("solution:{$slug}", 'en')['title']));
        }

        $this->get('/cozumler/muhasebe')->assertNotFound();

        $sitemap = $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('/cozumler/stok-senkronu', $sitemap);
        $this->assertStringContainsString('/en/solutions/inventory-sync', $sitemap);
    }

    /** Kanal listesi yetenekten gelir: kargo çözümü yalnız SupportsFulfillment kanallarını sayar. */
    #[Test]
    public function solution_channels_come_from_adapter_capabilities(): void
    {
        $this->seedChannels();

        $codes = array_column(Solutions::channels(Solutions::find('kargo-bildirimi', 'tr')), 'code');

        foreach ($codes as $code) {
            $class = ChannelType::query()->whereKey($code)->value('adapter_class');
            $this->assertTrue(is_a($class, SupportsFulfillment::class, true), $code);
        }
    }

    /** Menü ve sayfalar olmayan özelliği vaat etmez. */
    #[Test]
    public function no_unbuilt_feature_is_promised(): void
    {
        $this->seedChannels();

        foreach (['/', '/ozellikler', '/cozumler/kargo-bildirimi'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('Muhasebe modülü', $html, $url);
            $this->assertStringNotContainsString('Yurtiçi', $html, $url);
            $this->assertStringNotContainsString('Aras', $html, $url);
        }
    }

    /** Açık kanalın sayfası neyin çalıştığını yazar; kargo notu kanala göre. */
    #[Test]
    public function active_channel_page_describes_what_works(): void
    {
        $this->seedChannels();

        $this->get('/entegrasyonlar/woocommerce')
            ->assertOk()
            ->assertSee('WooCommerce')
            ->assertSee('neler çalışır.')
            // WooCommerce takip numarasını kanala geri gönderebilen kanallardan.
            ->assertSee('numara bu kanala iletilir')
            // Bağlantı alanları panelin formundan (ChannelConnectForm), elle değil.
            ->assertSee('Consumer key');
    }

    /**
     * Kargo bildirimi adaptörün YETENEĞİNDEN okunur (SupportsFulfillment),
     * elle tutulan listeden değil: uygulamayan adaptörün kanal sayfası
     * "kanala iletilir" DEMEZ.
     */
    #[Test]
    public function cargo_note_follows_adapter_capability(): void
    {
        $this->asSystem(function (): void {
            ChannelType::query()->firstOrCreate(
                ['code' => 'site-test-kargosuz'],
                [
                    'name' => 'Kargosuz Kanal',
                    'kind' => 'marketplace',
                    'adapter_class' => TrendyolAdapter::class,
                    'is_active' => true,
                ],
            );
        });

        $this->get('/entegrasyonlar/site-test-kargosuz')
            ->assertOk()
            ->assertSee('neler çalışır.')
            ->assertSee('kanalın kendi panelinde girersin')
            ->assertDontSee('numara bu kanala iletilir');
    }

    /** Kapalı kanalın sayfası açılır ama hiçbir yetenek iddia etmez. */
    #[Test]
    public function inactive_channel_page_is_404(): void
    {
        $this->seedChannels();

        $this->get('/entegrasyonlar/site-test-kapali')->assertNotFound();
    }

    /**
     * Sistemde tanımlı olmayan kanalın sayfası YOKTUR.
     *
     * Açılsaydı desteklemediğimiz bir kanal arama sonucunda
     * "entegrasyon" diye görünürdü.
     */
    #[Test]
    public function undefined_channel_page_is_404(): void
    {
        $this->seedChannels();

        $this->get('/entegrasyonlar/amazon')->assertNotFound();
    }

    /** Giriş yapmış kullanıcı da siteyi görür; başlıkta "Panele git" durur. */
    #[Test]
    public function logged_in_user_sees_go_to_panel(): void
    {
        $user = User::factory()->create();
        (new CreateTenant)->run(name: 'Site '.uniqid(), owner: $user);

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertSee('Panele git')
            ->assertDontSee('Ücretsiz dene');
    }

    /** Bir açık, bir kapalı kanal tanımlar. */
    private function seedChannels(): void
    {
        $this->asSystem(function (): void {
            ChannelType::query()->firstOrCreate(
                ['code' => 'woocommerce'],
                [
                    'name' => 'WooCommerce',
                    'kind' => 'storefront',
                    'adapter_class' => WooCommerceAdapter::class,
                    'is_active' => true,
                ],
            );
            ChannelType::query()->firstOrCreate(
                ['code' => 'site-test-kapali'],
                [
                    'name' => 'Kapalı Kanal',
                    'kind' => 'marketplace',
                    // Kapalı kanal hiç çağrılmaz; adaptör yalnız sütun dolsun diye.
                    'adapter_class' => WooCommerceAdapter::class,
                    'is_active' => false,
                ],
            );
        });
    }
}
