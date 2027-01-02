<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Ai\Support\AiFeature;
use App\Domain\Billing\Enums\QuotaMetric;
use App\Domain\Billing\Models\Plan;
use App\Domain\Channels\Certification\CertificationStatus;
use App\Domain\Channels\Certification\ChannelCapability;
use App\Domain\Channels\Certification\ChannelCertification;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\ChannelConnectForm;
use App\Domain\Channels\Support\ChannelLogo;
use App\Domain\Identity\Support\DemoAccount;
use App\Support\Security\FormShield;
use App\Support\Site\Blog;
use App\Support\Site\ContactForm;
use App\Support\Site\Faq;
use App\Support\Site\Landing;
use App\Support\Site\Pairs;
use App\Support\Site\Related;
use App\Support\Site\Seo;
use App\Support\Site\Services;
use App\Support\Site\SiteProof;
use App\Support\Site\SiteText;
use App\Support\Site\SiteUrl;
use App\Support\Site\Solutions;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Tanıtım sitesi — 34pazar.com, herkese açık, Blade ile sunucuda üretilir.
 *
 * DEĞİŞMEZ KURAL — SİTE VERİ UYDURMAZ:
 *   Fiyatlar `plans` tablosundan, kanallar `channel_types`'tan okunur.
 *   Sayfaya elle fiyat yazılsaydı panel ile site ayrışır ve satıcı
 *   sitede gördüğünden farklı bir fiyatla karşılaşırdı. Kapalı kanal
 *   "yakında" diye gösterilir, "destekleniyor" diye değil.
 *
 * Görünüm sözleşmesi: her sayfa `site.layout`'u genişletir ve şu
 * bölümleri doldurur: (isteğe bağlı) `canonical`, `og_image`, `jsonld`
 * ve `content`. Başlık ile açıklama `Seo`'dan gelir. Ortak veriler
 * (`$plans`, `$channels`, `$isLoggedIn`) her görünüme bu sınıftan gider.
 */
final class SiteController extends Controller
{
    /** Yasal sayfalar — izin listesi; listede olmayan adres 404. */
    public const LEGAL_PAGES = [
        'kunye' => 'Künye',
        'gizlilik' => 'Gizlilik ve KVKK aydınlatma metni',
        'cerez' => 'Çerez politikası',
        'kullanim-kosullari' => 'Kullanım koşulları',
        'mesafeli-satis' => 'Mesafeli hizmet sözleşmesi',
        // Gizlilik metninin İngilizce çevirisi — Shopify App Store
        // incelemesi ve İngilizce panel kullanıcıları için.
        'privacy' => 'Privacy Policy',
        // Künyenin Almancası — DE alt bilgisi buraya gider.
        'impressum' => 'Impressum',
    ];

    /**
     * EN/DE alt bilgisindeki yasal bağlantılar. Metinler Türkçedir (gizlilik
     * İngilizce de var) ve hukuk metni burada ÇEVRİLMEZ. Yanına "(Türkisch)"
     * gibi dil etiketi yazılmaz (kullanıcı kararı, 1 Oca 2027).
     */
    private const LEGAL_LINKS = [
        'en' => [
            'kunye' => 'Legal notice',
            'privacy' => 'Privacy Policy',
            'cerez' => 'Cookie policy',
            'kullanim-kosullari' => 'Terms of use',
            'mesafeli-satis' => 'Distance service contract',
        ],
        'de' => [
            'impressum' => 'Impressum',
            'privacy' => 'Datenschutz',
            'cerez' => 'Cookies',
            'kullanim-kosullari' => 'Nutzungsbedingungen',
            'mesafeli-satis' => 'Fernabsatzvertrag',
        ],
    ];

    /** Türkçe olmayan yasal sayfalar kendi dillerinin menüsüyle açılır. */
    private const LEGAL_PAGE_LANG = ['privacy' => 'en', 'impressum' => 'de'];

    public function home(Request $request, string $lang = 'tr'): View
    {
        return $this->page('site.home', $request, $lang, 'home');
    }

    public function features(Request $request, string $lang = 'tr'): View
    {
        return $this->page('site.features', $request, $lang, 'features');
    }

    public function pricing(Request $request, string $lang = 'tr'): View
    {
        return $this->page('site.pricing', $request, $lang, 'pricing');
    }

    public function channels(Request $request, string $lang = 'tr'): View
    {
        return $this->page('site.channels', $request, $lang, 'channels', ['pairLinks' => Pairs::links($this->channelList(), $lang)]);
    }

    /**
     * Kanal ikilisi sayfası ("Shopify + Trendyol"). İki kanaldan biri kapalıysa
     * ya da metin bu dilde yazılmadıysa 404: bağlanamayan ikili vaat edilmez.
     */
    public function pair(Request $request, string $slug, string $lang = 'tr'): View
    {
        $channels = $this->channelList();
        $pair = Pairs::find($slug, $lang, $channels);

        abort_if($pair === null, 404);

        return $this->page('site.pair', $request, $lang, ['pair', $slug], [
            'seo' => ['title' => $pair['seo'][0], 'description' => $pair['seo'][1]],
            'pair' => $pair,
            'otherPairs' => Pairs::related($slug, $channels, $lang),
            'guideLink' => $lang === 'tr' && $pair['guide'] !== null ? $this->helpArticles()->find($pair['guide']) : null,
        ]);
    }

    /** Hesaplama araçları: tarayıcıda çalışır, sunucuya veri gelmez. */
    public function tools(Request $request, string $lang = 'tr'): View
    {
        return $this->page('site.tools.index', $request, $lang, 'tools', ['tools' => Landing::tools()]);
    }

    public function tool(Request $request, string $slug, string $lang = 'tr'): View
    {
        $tool = Landing::tool($slug);

        abort_if($tool === null, 404);

        return $this->page("site.tools.{$slug}", $request, $lang, ['tool', $slug], [
            'tool' => $tool,
            'otherTools' => array_values(array_filter(Landing::tools(), fn (array $t): bool => $t['slug'] !== $slug)),
        ]);
    }

    public function glossary(Request $request, string $lang = 'tr'): View
    {
        return $this->page('site.glossary', $request, $lang, 'glossary', ['terms' => Landing::glossary()]);
    }

    /**
     * Kanal sayfası — yalnız sistemde TANIMLI kanal için açılır.
     *
     * Tanımsız bir adres ("/entegrasyonlar/amazon") 404 verir: o kanal
     * için sayfa açmak desteklemediğimiz bir şeyi destekliyormuş gibi
     * arama sonucuna çıkarırdı.
     */
    public function channel(Request $request, string $channel, string $lang = 'tr'): View
    {
        $type = ChannelType::query()->where('code', $channel)->first(['code', 'name', 'kind', 'adapter_class', 'is_active']);

        // Uygulama kaydı eksik kanal (`isOffered`) vitrinde YOK: sayfası
        // olsaydı satıcı bağlanamayacağı bir kanalı arayıp bulurdu.
        abort_if($type === null || ! $type->isListed(), 404);

        // Site sprint 1 · bağlantı adımları panelin GERÇEK formundan
        // (`ChannelConnectForm`, /yardim rehberiyle aynı kaynak); ortak
        // sorular panel yardımından. Ayrı metin yazılmaz.
        // Panelden bağlanamayan (isteğe bağlı kurulan) kanalda form gösterilmez.
        $defined = $type->isOffered() && ChannelConnectForm::isDefined($type->code);
        // Form ve yardım metni `__()` ile çevrilir; dil metinden ÖNCE kurulmalı.
        app()->setLocale($lang);

        $presented = $this->presentChannel($type);

        return $this->page('site.channel', $request, $lang, ['channel', $type->code], [
            'seo' => Seo::channel($presented, $lang),
            'channel' => $presented,
            'form' => $defined ? ChannelConnectForm::present($type->code) : null,
            'installOnly' => $defined && ChannelConnectForm::installOnly($type->code),
            'hasGuide' => $this->hasGuide($type->code),
            'relatedSolutions' => Related::channelSolutions($presented, $lang),
            'relatedArticles' => $this->related()->channelArticles($type->code, $lang),
            'pairLinks' => Pairs::links($this->channelList(), $lang, $type->code),
            'channelFaqs' => SiteText::panelNames(HelpController::channelQuestions(), $lang),
        ]);
    }

    public function about(Request $request, string $lang = 'tr'): View
    {
        return $this->page('site.about', $request, $lang, 'about');
    }

    /**
     * İletişim: bilgiler + form (site sprint 1). `?konu=` ve `?hizmet=`
     * formu ön seçili açar ("Görüşme planla", hizmetlerin "Teklif al"ı);
     * tanınmayan değer sessizce yok sayılır.
     */
    public function contact(Request $request, string $lang = 'tr'): View
    {
        $topic = (string) $request->query('konu', '');
        $service = (string) $request->query('hizmet', '');

        return $this->page('site.contact', $request, $lang, 'contact', [
            'topics' => ContactForm::topics($lang),
            'services' => Services::all($lang),
            'presetTopic' => array_key_exists($topic, ContactForm::TOPICS) ? $topic : null,
            'presetService' => array_key_exists($service, Services::all()) ? $service : null,
            'formStamp' => FormShield::stamp(ContactForm::FORM),
        ]);
    }

    /** Hizmetler: 34Devs'in 34Pazar çevresinde verdiği işler. */
    public function services(Request $request, string $lang = 'tr'): View
    {
        return $this->page('site.services.index', $request, $lang, 'services', ['services' => Services::all($lang)]);
    }

    /** Yalnız ayrı sayfası olan hizmet; diğerleri 404. */
    public function service(Request $request, string $slug, string $lang = 'tr'): View
    {
        $service = Services::find($slug, $lang);

        abort_if($service === null || ! $service['detail'], 404);

        return $this->page("site.services.{$service['slug']}", $request, $lang, ['service', $service['slug']], ['service' => $service]);
    }

    /** Genel sorular (ana sayfadaki kısa listenin tamamı, `Faq`). */
    public function faq(Request $request, string $lang = 'tr'): View
    {
        app()->setLocale($lang);

        return $this->page('site.faq', $request, $lang, 'faq', [
            'faqs' => Faq::general($this->planList($lang), $this->channelList(), $lang),
            'channelFaqs' => SiteText::panelNames(HelpController::channelQuestions(), $lang),
        ]);
    }

    /** Yalnız kodda/altyapıda doğrulanan güvenlik ve kişisel veri olguları. */
    public function security(Request $request, string $lang = 'tr'): View
    {
        return $this->page('site.security', $request, $lang, 'security');
    }

    public function blogIndex(Request $request, Blog $blog): View
    {
        return $this->page('site.blog.index', $request, 'tr', null, ['seo' => Seo::text('blog', 'tr'), 'posts' => $blog->all()]);
    }

    public function blogShow(Request $request, Blog $blog, string $slug): View
    {
        $post = $blog->find($slug);

        abort_if($post === null, 404);

        return $this->page('site.blog.show', $request, 'tr', null, ['seo' => Seo::post($post), 'post' => $post, 'related' => $blog->related($post, 3), 'relatedPages' => Related::postPages($post, $this->channelList())]);
    }

    /**
     * Kullanım sayfaları (EN · DE): başlangıç, belgeler, sürüm notları.
     * Türkçe karşılıkları /yardim altında ayrı içeriktir.
     */
    public const GUIDE_PAGES = [
        'getting-started' => ['en' => 'Getting started', 'de' => 'Erste Schritte'],
        'docs' => ['en' => 'Documentation', 'de' => 'Dokumentation'],
        'changelog' => ['en' => 'Changelog', 'de' => 'Neuerungen'],
    ];

    /** Çözüm sayfası: özellik (`solutions.php`) ya da iş sorunu (`problems.php`). */
    public function solution(Request $request, string $slug, string $lang = 'tr'): View
    {
        $problem = Solutions::findProblem($slug, $lang);
        if ($problem !== null) {
            return $this->page('site.problem', $request, $lang, ['solution', $problem['slug']], [
                'problem' => $problem,
                'relatedArticles' => $this->related()->solutionArticles($problem['slug'], $lang),
                'proofRows' => $this->proofRows($problem['proof']),
                'proofServices' => array_values(array_filter(
                    app(SiteProof::class)->services(),
                    fn (array $s): bool => in_array($s['name'], $problem['proof']['services'], true),
                )),
            ]);
        }

        $solution = Solutions::find($slug, $lang);

        abort_if($solution === null, 404);

        return $this->page('site.solution', $request, $lang, ['solution', $solution['slug']], [
            'solution' => $solution,
            'relatedArticles' => $this->related()->solutionArticles($solution['slug'], $lang),
            'copy' => $solution[$lang],
            'solutionChannels' => Solutions::channels($solution),
        ]);
    }

    public function guide(Request $request, string $lang = 'en', string $guide = 'docs'): View
    {
        return $this->page("site.guide.{$guide}", $request, $lang, $guide, [
            'pageTitle' => self::GUIDE_PAGES[$guide][$lang],
            'ekran' => fn (string $tr, string $en, string $de): string => SiteText::screen($tr, $en, $de, $lang),
            'guidePages' => array_map(fn (array $titles): string => $titles[$lang], self::GUIDE_PAGES),
        ]);
    }

    public function legal(Request $request, string $page): View
    {
        abort_unless(array_key_exists($page, self::LEGAL_PAGES), 404);

        $lang = self::LEGAL_PAGE_LANG[$page] ?? 'tr';

        return $this->page("site.legal.{$page}", $request, $lang, null, [
            'seo' => Seo::text("legal:{$page}", $lang),
            'legalTitle' => self::LEGAL_PAGES[$page],
            'alternates' => self::legalAlternates($page),
        ]);
    }

    /**
     * Yasal metinlerin dil karşılığı: gizlilik metninin İngilizcesi,
     * künyenin Almancası (Impressum) var.
     *
     * @return array<string, string>
     */
    private static function legalAlternates(string $page): array
    {
        return match ($page) {
            'gizlilik', 'privacy' => ['tr' => route('site.legal', 'gizlilik'), 'en' => route('site.legal', 'privacy')],
            'kunye', 'impressum' => ['tr' => route('site.legal', 'kunye'), 'de' => route('site.legal', 'impressum')],
            default => [],
        };
    }

    /**
     * S12 · /yardim — kanal bağlama rehberleri.
     *
     * İÇERİK İKİNCİ KEZ YAZILMAZ: "neler istenir, nereden alınır" metni
     * bağlanma formunun tanımından (`ChannelConnectForm`) okunur — panelde
     * satıcının gördüğü alanların ve ipuçlarının AYNISI. Ayrı yazılsaydı
     * form değişince rehber sessizce eski kalırdı. Ortak sorular panel
     * yardımından (`HelpController`, "kanallar") gelir.
     */
    public function helpIndex(Request $request): View
    {
        return $this->page('site.help.index', $request, 'tr', null, [
            'seo' => Seo::text('help', 'tr'),
            'articles' => $this->helpArticles()->all(),
            'guides' => array_values(array_filter($this->channelList(), fn (array $c): bool => $this->hasGuide($c['code']))),
        ]);
    }

    public function helpChannel(Request $request, string $channel): View
    {
        $type = ChannelType::query()->where('code', $channel)->first(['code', 'name', 'kind', 'adapter_class', 'is_active']);

        if ($type === null || ! $this->hasGuide($type->code)) {
            // Kanal rehberi değilse aynı adres alanındaki yardım yazısı
            // (/yardim/{slug}). Kapalı bir kanalın kodu yazı adı olamaz:
            // yazı adları kanal kodlarıyla çakışmayacak biçimde seçilir.
            $articles = $this->helpArticles();
            $article = $articles->find($channel);

            abort_if($article === null, 404);

            return $this->page('site.help.article', $request, 'tr', null, [
                'seo' => Seo::post($article),
                'post' => $article,
                'related' => $articles->related($article, 3),
                'relatedPages' => Related::postPages($article, $this->channelList()),
            ]);
        }

        $presented = $this->presentChannel($type);
        $form = ChannelConnectForm::present($type->code);
        $installOnly = ChannelConnectForm::installOnly($type->code);

        return $this->page('site.help.channel', $request, 'tr', null, [
            'seo' => Seo::channelGuide($presented, $form, $installOnly),
            'channel' => $presented,
            'form' => $form,
            'installOnly' => $installOnly,
            'relatedArticles' => $this->related()->channelArticles($type->code, 'tr'),
            'installPublic' => (bool) config("services.{$type->code}.listing_public", false),
            'faqs' => HelpController::channelQuestions(),
        ]);
    }

    private function related(): Related
    {
        return new Related(app(Blog::class), $this->helpArticles());
    }

    private function helpArticles(): Blog
    {
        return new Blog((string) config('site.help_path', resource_path('content/help')));
    }

    /** Rehber yalnız AÇIK ve panelden bağlanma tanımı olan kanal için. */
    private function hasGuide(string $code): bool
    {
        return ChannelConnectForm::isDefined($code)
            && (bool) ChannelType::query()->where('code', $code)->value('is_active')
            && ! ChannelType::isWithheld($code);
    }

    /**
     * Site haritası: yalnız herkese açık, dizine girmesi istenen adresler.
     * Panel ve giriş sayfaları BİLEREK yoktur. Dil karşılıkları sayfadaki
     * hreflang ile aynı kaynaktan (`SiteUrl::alternates`) yazılır; `lastmod`
     * yalnız gerçek bir tarih varsa (yazıların tarihi) yazılır.
     */
    public function sitemap(Blog $blog): Response
    {
        // Üç dilde var olan her sayfa `SiteUrl`'den; yeni sayfa kendiliğinden girer.
        $pages = [];
        foreach (array_keys(SiteUrl::PAGES) as $page) {
            $pages = [...$pages, ...match ($page) {
                'channel' => array_map(fn (array $c): array => [$page, $c['code']], $this->channelList()),
                'solution' => array_map(fn (string $slug): array => [$page, $slug], [...array_keys(Solutions::all()), ...array_keys(Solutions::problems())]),
                'service' => array_map(fn (string $slug): array => [$page, $slug], array_keys(array_filter(Services::all(), fn (array $s): bool => $s['detail']))),
                'pair' => array_map(fn (string $slug): array => [$page, $slug], Pairs::open($this->channelList())),
                'tool' => array_map(fn (array $t): array => [$page, $t['slug']], Landing::tools()),
                default => [[$page, null]],
            }];
        }

        $urls = [];
        foreach ($pages as [$page, $param]) {
            $alternates = SiteUrl::alternates($page, $param);
            foreach ($alternates as $url) {
                $urls[] = ['loc' => $url, 'lastmod' => null, 'alternates' => $alternates];
            }
        }

        $urls[] = ['loc' => route('site.blog'), 'lastmod' => null];
        $urls[] = ['loc' => route('site.help'), 'lastmod' => null];
        foreach ($this->channelList() as $channel) {
            if ($this->hasGuide($channel['code'])) {
                $urls[] = ['loc' => route('site.help.channel', $channel['code']), 'lastmod' => null];
            }
        }
        foreach ($this->helpArticles()->all() as $article) {
            $urls[] = ['loc' => route('site.help.channel', $article->slug), 'lastmod' => $article->updatedAt ?? $article->publishedAt];
        }

        foreach ($blog->all() as $post) {
            $urls[] = ['loc' => route('site.blog.show', $post->slug), 'lastmod' => $post->updatedAt ?? $post->publishedAt];
        }

        foreach (array_keys(self::LEGAL_PAGES) as $legal) {
            $urls[] = ['loc' => route('site.legal', $legal), 'lastmod' => null, 'alternates' => self::legalAlternates($legal)];
        }

        return response()
            ->view('site.sitemap', ['urls' => $urls])
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    /**
     * Çözüm sayfasının "kanıt" tablosu: kanal × yetenek, matristen.
     *
     * @param  array{capabilities: list<string>, channels: list<string>|null}  $proof
     * @return list<array{code: string, name: string, available: bool, cells: array<string, CertificationStatus>}>
     */
    private function proofRows(array $proof): array
    {
        $proofSource = app(SiteProof::class);
        $channels = collect($this->channelList())->keyBy('code');
        $codes = $proof['channels'] ?? $channels->where('available', true)->keys()->all();

        $rows = [];
        foreach ($codes as $code) {
            $channel = $channels->get($code);
            if ($channel === null) {
                continue;
            }
            $cells = [];
            foreach ($proof['capabilities'] as $capability) {
                $cells[$capability] = $proofSource->cell($code, ChannelCapability::from($capability));
            }
            $rows[] = ['code' => $code, 'name' => $channel['name'], 'available' => $channel['available'], 'cells' => $cells];
        }

        // En güçlü kanıt üstte; eşitlikte ada göre.
        usort($rows, function (array $a, array $b): int {
            $rank = fn (array $r): int => min(array_map(fn (CertificationStatus $s): int => $s->evidenceRank(), $r['cells']));

            return [$rank($b), $a['available'] ? 0 : 1, $a['name']] <=> [$rank($a), $b['available'] ? 0 : 1, $b['name']];
        });

        return $rows;
    }

    // ─────────────────────────────────────────────────── ortak veri

    /**
     * @param  string|array{0: string, 1: string}|null  $sayfa  `SiteUrl` sayfa anahtarı (ya da [anahtar, parametre]); yalnız Türkçe olan sayfada null
     * @param  array<string, mixed>  $data
     */
    private function page(string $view, Request $request, string $lang, string|array|null $sayfa, array $data = []): View
    {
        // `__()` metinleri (bağlantı formu, yardım soruları) ve tarih biçimi sayfanın dilinde.
        app()->setLocale($lang);

        [$key, $param] = [...(array) ($sayfa ?? [null]), null];
        $alternates = $data['alternates'] ?? SiteUrl::alternates($key, $param);

        return view($view, [
            'seo' => $data['seo'] ?? Seo::text($param === null ? (string) $key : "{$key}:{$param}", $lang),
            'plans' => $this->planList($lang),
            'channels' => $this->channelList(),
            'isLoggedIn' => $request->user() !== null,
            // S12 · "Demoyu incele" yalnız demo kuruluysa (bağlantı 404 vermesin).
            'demoAvailable' => (bool) config('entegrasyon.demo.enabled')
                && Cache::remember(DemoAccount::SITE_CACHE_KEY, 600, fn (): bool => DemoAccount::user() !== null),
            'legalPages' => self::LEGAL_LINKS[$lang] ?? self::LEGAL_PAGES,
            'lang' => $lang,
            'u' => SiteUrl::picker($lang),
            'sitePage' => $key,
            'alternates' => $alternates,
            'languages' => SiteUrl::switcher($alternates),
            'solutionMenu' => Solutions::menu($lang),
            'problemMenu' => Solutions::problemMenu($lang),
            'serviceMenu' => Services::menu($lang),
            ...$data,
        ]);
    }

    /**
     * Paket satırları. Bir limit satırı ancak planın limitlerinde o anahtar
     * VARSA basılır — eksik veri "Sınırsız" okunmasın. AI öneri hakkı
     * yalnız özellik açıkken (S8, anahtar girilmiş) gösterilir: kapalı bir
     * özelliği pakette satmak yanlış vaat olurdu.
     *
     * @return list<array{code: string, name: string, priceMonthly: string, currency: string, productLimit: int|null, channelLimit: int|null, hasInvoiceLimit: bool, invoiceLimit: int|null, hasUserLimit: bool, userLimit: int|null, showAi: bool, aiLimit: int|null}>
     */
    private function planList(string $lang): array
    {
        $ai = AiFeature::enabled();

        return Plan::query()
            ->where('is_public', true)
            ->orderBy('price_monthly')
            ->get(['code', 'name', 'price_monthly', 'currency', 'limits'])
            ->map(fn (Plan $plan): array => [
                'code' => $plan->code,
                'name' => SiteText::planName($plan->code, $plan->name, $lang),
                'priceMonthly' => (string) $plan->price_monthly,
                'currency' => $plan->currency ?? 'TRY',
                'productLimit' => $plan->limits['products'] ?? null,
                'channelLimit' => $plan->limits['channels'] ?? null,
                // Anahtar yoksa satır hiç basılmaz: eksik veri "Sınırsız" okunmasın.
                'hasInvoiceLimit' => array_key_exists(QuotaMetric::INVOICES->value, $plan->limits ?? []),
                'invoiceLimit' => $plan->limits[QuotaMetric::INVOICES->value] ?? null,
                'hasUserLimit' => array_key_exists(QuotaMetric::USERS->value, $plan->limits ?? []),
                'userLimit' => $plan->limits[QuotaMetric::USERS->value] ?? null,
                'showAi' => $ai && array_key_exists(QuotaMetric::AI_SUGGESTIONS->value, $plan->limits ?? []),
                'aiLimit' => $plan->limits[QuotaMetric::AI_SUGGESTIONS->value] ?? null,
            ])
            ->all();
    }

    /** @return list<array{code: string, name: string, available: bool, logo: ?string, marketplace: bool, cargoPush: bool}> */
    private function channelList(): array
    {
        return ChannelType::query()
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get(['code', 'name', 'kind', 'adapter_class', 'is_active'])
            // Açık ama sunulamayan kanal listede "Yakında" da görünmez:
            // tamamen çıkar (24 Eki kararı: "yakında" denmez).
            ->filter(fn (ChannelType $type): bool => $type->isListed())
            // Alfabetik sıra Trendyol'u sona atıyordu; öne çıkanlar başta, kalanı ada göre.
            ->sortBy(fn (ChannelType $type): int => array_flip(self::FEATURED_CHANNELS)[$type->code] ?? 99)
            ->map(fn (ChannelType $type): array => $this->presentChannel($type))
            ->values()
            ->all();
    }

    /** Sitede kanal başına gösterilen yetenek satırları (kanal sayfası, ana sayfa tablosu). */
    public const SITE_CAPABILITIES = [
        ChannelCapability::INVENTORY,
        ChannelCapability::ORDER_IMPORT,
        ChannelCapability::PUBLISHING,
        ChannelCapability::PRICE,
        ChannelCapability::SHIPMENT,
    ];

    /** Logo sıralarında önce gösterilen kanallar. */
    private const FEATURED_CHANNELS = ['trendyol', 'hepsiburada', 'n11', 'shopify', 'woocommerce', 'ikas', 'ticimax'];

    /**
     * Kanalın sitede gösterilen hâli.
     *
     * `cargoPush` ADAPTÖRÜN YETENEĞİNDEN okunur (SupportsFulfillment):
     * takip numarasını kanala geri gönderebilen kanallar listesi daha önce
     * üç görünümde elle tutuluyordu ve Etsy desteği eklendiğinde üçü de eskide kaldı.
     * Adaptör örneklenmez (bağlantı bilgisi gerekmez); yalnız sınıfın
     * arayüzü uygulayıp uygulamadığına bakılır.
     *
     * @return array{code: string, name: string, available: bool, logo: ?string, marketplace: bool, cargoPush: bool}
     */
    private function presentChannel(ChannelType $type): array
    {
        $certification = app(ChannelCertification::class);
        $works = [];
        $status = [];
        foreach (self::SITE_CAPABILITIES as $capability) {
            $cell = $certification->cell($type->code, $capability)['status'];
            $works[$capability->value] = $cell->works();
            $status[$capability->value] = $cell;
        }

        return [
            'code' => $type->code,
            'name' => $type->name,
            'available' => $type->isListed(),
            'logo' => ChannelLogo::url($type->code),
            'wordmark' => ChannelLogo::isWordmark($type->code),
            'icon' => ChannelLogo::icon($type->code),
            'marketplace' => $type->kind === 'marketplace',
            'erp' => $type->kind === 'erp',
            // S15 · sitede "çalışır" denen her satır sertifikasyon matrisinden
            // (adaptör arayüzü + test + kanıt); elle yazılmaz.
            'cargoPush' => $works[ChannelCapability::SHIPMENT->value],
            'works' => $works,
            // Site sprint 1 · "çalışır" yerine doğrulama düzeyi (SiteProof):
            // hücre başına durum ve kanalın özeti (stok + siparişin zayıfı).
            'status' => $status,
            'level' => app(SiteProof::class)->channelLevel($type->code),
        ];
    }
}
