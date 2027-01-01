{{--
    34pazar.com ana sayfası. TR (/) ve EN (/en) aynı şablon; `$lang` metni seçer.

    1 Oca 2027 yeniden tasarım (kullanıcı kararı: "daha renkli ve güvenilir").
    Giriş güven mavisi bir kutuda, panelin GERÇEK ekranı kutunun altından
    taşar. Dolu renk yalnız yuvarlak kutuda, kenardan kenara koyu bant yok.
    Gölge, parıltı, cam, kayan yazı yok. Kırmızı eylem, mavi güven ve ürün,
    yeşil olumlu, sarı tek vurgu.

    Akış: giriş → kanal logoları → koşullar (güven) → stok → siparişler →
    fiyat → kargo ve fatura → güvenlik → bütün özellikler → 3 adım →
    paketler → SSS; kapanış cümlesi alt bilginin başında.

    DEĞİŞMEZ KURAL — SAYFA VERİ UYDURMAZ (SiteController ile aynı kural):
      Fiyat ve kanal listesi denetleyiciden, iade süresi config'den,
      güvenlik cümleleri /guvenlik sayfasındaki kaynaklardan. Müşteri
      sayısı, yorum, puan yok. Ekranlar demo hesabından gerçek görüntü
      (public/images/site/ana); sorun gösteren ekran kullanılmaz.

    "HİÇ FAZLA SATMAZSIN" DENMEZ: iki kanalda neredeyse aynı anda satış
      olursa ya da kanal satışı geç bildirirse fazla satış yine olabilir.
--}}
@extends('site.layout')

@php
    $en = ($lang ?? 'tr') !== 'tr';
    $t = \App\Support\Site\SiteText::picker($lang ?? 'tr');
    $img = fn (string $name): string => asset('images/site/ana/'.$name.($en ? '-en' : '').'.webp');

    $available = array_values(array_filter($channels, fn ($c) => $c['available']));
    // Resmî logosu olmayan kanal için boş kutu çizilmez; Entegrasyonlar sayfasında listelenir.
    $logos = array_values(array_filter($available, fn ($c) => $c['icon'] ?? null));

    $names = array_column($available, 'name');
    $availableNames = count($names) > 1
        ? implode(', ', array_slice($names, 0, -1)).$t(' ve ', ' and ').$names[count($names) - 1]
        : implode('', $names);

    $freePlan = collect($plans)->first(fn ($p) => (float) $p['priceMonthly'] === 0.0);
    $refundDays = (int) config('site.refund_days');

    // Koşullar: her biri bir kaynağa dayanır (plans tablosu, config, güvenlik sayfası).
    $terms = array_values(array_filter([
        $freePlan ? ['0 ₺', $t('Ücretsiz paketle başlarsın', 'Start on the free plan'), $t('Kart bilgisi istenmez. Süresi yoktur, istediğin kadar kalırsın.', 'No card required. It has no end date, stay as long as you like.')] : null,
        [$t('Aylık', 'Monthly'), $t('Taahhüt yok', 'No contract'), $t('Ay ay ödersin. Paketini istediğin zaman değiştirir ya da iptal edersin.', 'You pay month by month and change or cancel your plan whenever you like.')],
        [$t("{$refundDays} gün", "{$refundDays} days"), $t('Tam iade', 'Full refund'), $t('Ücretli pakete geçtin ve olmadı mı? İlk ödemeden sonra paranı geri alırsın.', 'Moved to a paid plan and it is not for you? Get your first payment back.')],
    ]));

    $security = [
        [$t('Anahtarların şifreli saklanır', 'Your keys are stored encrypted'), $t('API bilgilerin AES-256 ile şifrelenir ve panelde bir daha gösterilmez.', 'API credentials are encrypted with AES-256 and never shown again in the panel.')],
        [$t('Her gece şifreli yedek', 'Encrypted backup every night'), $t('Yedek ayrı bir veri merkezinde durur ve her hafta geri açılarak denenir.', 'Backups sit in a separate data centre and are test-restored every week.')],
        [$t('Alıcı bilgisi tutulmaz', 'No buyer details kept'), $t('Alıcının adı, telefonu ve adresi sipariş kaydında saklanmaz.', 'Buyer names, phone numbers and addresses are not stored on the order.')],
    ];

    $steps = [
        [$t('Kanallarını bağla', 'Connect your channels'), $t('Bağlantı formu, satıcı panelinden hangi bilgiyi alacağını tek tek gösterir.', 'The form shows exactly which details to copy from each seller panel.')],
        [$t('Ürünlerini eşle', 'Match your products'), $t('Ürünlerini kanaldan ya da CSV dosyasıyla al. Aynı stok kodu tek üründe birleşir.', 'Import from a channel or a CSV file. The same SKU becomes one product.')],
        [$t('Tek yerden yönet', 'Manage from one place'), $t('Siparişler tek listeye düşer, stok her satışta bağlı kanallarda güncellenir.', 'Orders land in one list and every sale updates stock on connected channels.')],
    ];

    // Adım görselleri panelden gerçek ekran. Üçüncüsü kârlılık tablosu: siparişler kanal logolarıyla.
    $stepShots = \App\Support\Site\StepShots::row(['kanal-bagla', 'ice-aktar'], 2, $en ? 'en' : 'tr');
    $stepShots = $stepShots
        ? [...$stepShots, ['src' => 'images/site/ana/adim-siparis'.($en ? '-en' : '').'.webp', 'w' => 960, 'h' => 720, 'mx' => 36, 'my' => 9]]
        : null;
    $stepAlts = [
        $t('Panelde kanal bağlama ekranı: kanal seçimi ve bağlantı bilgileri formu', 'Panel screen for connecting a channel: channel picker and credentials form'),
        $t('Panelde içe aktarma ekranı: kanaldan ürün çekme ve geçmiş aktarımlar', 'Panel import screen: pulling products from a channel and past imports'),
        $t('Panelde farklı kanallardan gelen siparişler tek tabloda', 'Orders from different channels in one table in the panel'),
    ];

    // SSS — tek kaynak (`Faq`); ana sayfada ilk beşi, tamamı /sss'te.
    $allFaqs = \App\Support\Site\Faq::general($plans, $channels, $en ? 'en' : 'tr');
    $faqs = array_slice($allFaqs, 0, 5);

    $description = $en
        ? 'Manage your marketplace and online store stock, orders and prices from one panel. A sale on one channel reduces stock on all the others.'
        : ($availableNames
            ? "{$availableNames} mağazalarını tek panelden yönet. Bir kanalda satılan ürünün stoğu diğerlerinde de düşer; siparişler tek listede."
            : 'Bütün satış kanallarını tek panelden yönet. Bir kanalda satılan ürünün stoğu diğerlerinde de düşer; siparişler tek listede.');

    $signupUrl = $isLoggedIn ? url('/panel') : route('register');
    $signupLabel = $isLoggedIn ? $t('Panele git', 'Open panel') : $t('Ücretsiz dene', 'Try free');
@endphp

@section('lang', $en ? 'en' : 'tr')
@section('og_locale', $en ? 'en_US' : 'tr_TR')
@section('title', $t('Pazaryeri entegrasyonu: stok, sipariş ve kargo tek panelde', 'Marketplace integration: stock, orders and shipping in one panel'))
@section('description', \Illuminate\Support\Str::limit($description, 157))

@push('jsonld')
    <link rel="alternate" hreflang="tr" href="{{ route('home') }}">
    <link rel="alternate" hreflang="en" href="{{ route('site.en.home') }}">
    <link rel="alternate" hreflang="x-default" href="{{ route('home') }}">
    @include('site.partials.seo.software', ['plans' => $plans])
@endpush

@section('content')
    {{-- ═══════════════════════ GİRİŞ: kenardan kenara video --}}
    {{-- Video süstür (bir siparişin raftan kargoya yolu); anlam metinde. Kare
         <picture> ile ilk boyamada gelir, video site.js'te eklenir: hareket
         azaltma ya da veri tasarrufu açıksa hiç inmez, durdurma düğmesi var. --}}
    <section aria-labelledby="hero-baslik" class="ana-acilis" data-acilis>
        <picture class="ana-acilis__kare">
            <source media="(max-width: 47.99rem)" srcset="{{ asset('images/site/ana/acilis-mobil.webp') }}" width="720" height="1280">
            <img src="{{ asset('images/site/ana/acilis.webp') }}" width="1920" height="1080" fetchpriority="high" alt="">
        </picture>
        <video class="ana-acilis__video" muted loop playsinline preload="none" aria-hidden="true" tabindex="-1" data-genis="{{ asset('videos/acilis.mp4') }}" data-dar="{{ asset('videos/acilis-mobil.mp4') }}"></video>
        <div class="ana-acilis__ic">
            <h1 id="hero-baslik">{{ $t('Bütün mağazaların,', 'All your stores,') }}<br> {{ $t('tek panel.', 'one panel.') }}</h1>
            <div class="ana-acilis__alt">
                <p>{{ $t('Pazaryerlerini ve e-ticaret siteni bağla. Stok, sipariş, fiyat, kargo ve fatura 34Pazar\'dan yürüsün.', 'Connect your marketplaces and online store. Run stock, orders, prices, shipping and invoices from 34Pazar.') }}</p>
                <div class="ana-acilis__dugme">
                    <a href="{{ $signupUrl }}" class="btn btn-primary btn-lg">{{ $signupLabel }}</a>
                    @if ($demoAvailable ?? false)
                        <a href="{{ route('demo') }}" class="btn btn-ghost-light btn-lg" rel="nofollow">{{ $t('Demo paneli gör', 'See the demo panel') }}</a>
                    @else
                        <a href="#kanallar" class="btn btn-ghost-light btn-lg">{{ $t('Kanalları gör', 'See the channels') }}</a>
                    @endif
                    <button type="button" class="ana-acilis__dur" data-acilis-dur data-durdur="{{ $t('Videoyu durdur', 'Pause video') }}" data-oynat="{{ $t('Videoyu oynat', 'Play video') }}" aria-label="{{ $t('Videoyu durdur', 'Pause video') }}" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="currentColor"><path data-dur d="M7 5h3.5v14H7zM13.5 5H17v14h-3.5z"/><path data-oyna d="M8 5l11 7-11 7z"/></svg>
                    </button>
                </div>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════ KANAL LOGOLARI --}}
    @if (count($logos))
        <section id="kanallar" aria-labelledby="kanal-baslik" class="ana-kanallar">
            <div class="wrap">
                <div class="ana-kanallar__ust">
                    <h2 id="kanal-baslik" class="ana-h2">{{ $t('Sattığın her yer burada.', 'Everywhere you sell is here.') }}</h2>
                    <p>{{ $t('34Pazar her kanala kendi resmî API\'siyle bağlanır.', '34Pazar connects to each channel through its own official API.') }}</p>
                </div>
                <ul class="home-logos ana-logolar" style="--adet: {{ count($logos) }}">
                    @foreach ($logos as $ch)
                        <li>
                            <a href="{{ route('site.channel', $ch['code']) }}">
                                <img src="{{ $ch['icon'] }}" alt="" width="56" height="56" decoding="async">
                                <span>{{ $ch['name'] }}</span>
                            </a>
                        </li>
                    @endforeach
                    <li class="ana-logolar__hepsi">
                        <a href="{{ route('site.channels') }}"><span>{{ $t('Bütün entegrasyonlar', 'All integrations') }}</span> <span aria-hidden="true">→</span></a>
                    </li>
                </ul>
            </div>
        </section>
    @endif

    {{-- ═══════════════════════ PANEL: gerçek ekran, tam genişlik renkli zemin --}}
    <section aria-labelledby="panel-baslik" class="ana-panel">
        <div class="wrap">
            <div class="ana-ikili">
                <h2 id="panel-baslik" class="ana-h2">{{ $t('Gün sonunda ne kazandığını gör.', 'See what you really earned today.') }}</h2>
                <p>{{ $t('Satıştan komisyon, kargo ve alış maliyeti düşülür; her siparişin katkısı ayrı satırda yazar.', 'Commission, shipping and purchase cost come off each sale, so every order shows its own contribution.') }}</p>
            </div>
        </div>
        <picture class="ana-panel__ekran">
            <source media="(max-width: 47.99rem)" srcset="{{ $img('heromob') }}" width="780" height="1560">
            <img src="{{ $img('hero') }}" width="{{ $en ? 2840 : 2560 }}" height="{{ $en ? 1540 : 1490 }}" loading="lazy" decoding="async" alt="{{ $t('34Pazar panelinden gerçek ekran: günün satışı, kesintiler, katkı ve Hepsiburada, Shopify, Trendyol siparişleri tek tabloda', 'Real 34Pazar panel screen: the day\'s sales, fees, contribution and orders from Hepsiburada, Shopify and Trendyol in one table') }}">
        </picture>
    </section>

    {{-- ═══════════════════════ KOŞULLAR (güven) --}}
    <section aria-labelledby="kosul-baslik" class="ana-bolum">
        <div class="wrap">
            <h2 id="kosul-baslik" class="ana-h2 ana-h2--dar">{{ $t('Denemek kolay, ayrılmak da.', 'Easy to try, easy to leave.') }}</h2>
            <ul class="ana-kosul">
                @foreach ($terms as [$big, $title, $text])
                    <li>
                        <p class="ana-kosul__buyuk">{{ $big }}</p>
                        <h3>{{ $title }}</h3>
                        <p>{{ $text }}</p>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>

    {{-- ═══════════════════════ STOK --}}
    <section aria-labelledby="stok-baslik" class="ana-bolum ana-bolum--bitisik">
        <div class="wrap">
            <div class="ana-kutu ana-kutu--yesil ana-stok">
                <div class="ana-stok__ekran">
                    <img src="{{ $img('stok') }}" width="{{ $en ? 1850 : 1870 }}" height="558" loading="lazy" decoding="async" alt="{{ $t('Panelde ürün listesi: her ürünün rafta ve satılabilir adedi, yanında bağlı olduğu kanallar', 'Product list in the panel: stock on the shelf and available, with the channels each product is on') }}">
                </div>
                <div class="ana-stok__yazi">
                    <h2 id="stok-baslik" class="ana-h2">{{ $t('Bir yerde satılır, her yerde düşer.', 'Sold in one place, updated everywhere.') }}</h2>
                    <p>{{ $t('Stoğunu bir kez girersin. Her satış bir kez düşülür, kalan adet bağlı kanallarına gönderilir.', 'Enter your stock once. Each sale is deducted once and the remaining count goes to your connected channels.') }}</p>
                </div>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════ SİPARİŞ --}}
    <section aria-labelledby="siparis-baslik" class="ana-bolum">
        <div class="wrap">
            <div class="ana-ikili">
                <h2 id="siparis-baslik" class="ana-h2">{{ $t('Bütün siparişler tek listede.', 'Every order in one list.') }}</h2>
                <p>{{ $t('Hangi kanaldan gelirse gelsin; ürünü, tutarı, kargosu ve faturasıyla aynı satırda. Sabah tek ekran açarsın.', 'Whichever channel it comes from, each order sits on one line with its items, total, shipping and invoice. One screen to open in the morning.') }}</p>
            </div>
            <div class="ana-serit">
                <img src="{{ $img('siparis') }}" width="{{ $en ? 2396 : 2508 }}" height="462" loading="lazy" decoding="async" alt="{{ $t('Panelde sipariş listesi: Trendyol, Hepsiburada ve Shopify siparişleri, ürün, tutar ve durumlarıyla', 'Order list in the panel: Trendyol, Hepsiburada and Shopify orders with items, totals and status') }}">
            </div>
        </div>
    </section>

    {{-- ═══════════════════════ FİYAT --}}
    <section aria-labelledby="fiyat-kural-baslik" class="ana-bolum ana-bolum--bitisik">
        <div class="wrap ana-fiyat">
            <div class="ana-kutu ana-kutu--sari ana-fiyat__kural">
                <h2 id="fiyat-kural-baslik" class="ana-h2">{{ $t('Her kanala kendi fiyatı.', 'The right price for each channel.') }}</h2>
                <p>{{ $t('Komisyonu yüzde olarak ekle, kuruşu yuvarla. Kanala gidecek fiyatı kaydetmeden önce görürsün.', 'Add the commission as a percentage and round the cents. You see the final price before you save.') }}</p>
                <div class="ana-fiyat__ekran">
                    <img src="{{ $img('kural') }}" width="1900" height="800" loading="lazy" decoding="async" alt="{{ $t('Panelde fiyat kuralı: yüzde 15 kanal farkı ve ,90 yuvarlama ile 100 liralık ürün kanala 115,90 olarak gider', 'Price rule in the panel: a 15 percent markup and .90 rounding turn 100 into 115.90 on the channel') }}">
                </div>
            </div>
            <div class="ana-kutu ana-kutu--kirmizi ana-fiyat__yan">
                <h3>{{ $t('Zararına satma.', 'Don\'t sell at a loss.') }}</h3>
                <p>{{ $t('Alış fiyatını gir, korumayı aç. Maliyetin altında kalan fiyat kanala gönderilmez.', 'Enter your purchase cost and switch on loss protection. A price below cost is not sent to the channel.') }}</p>
                <h3>{{ $t('Kampanyanı önceden kur.', 'Schedule your campaign.') }}</h3>
                <p>{{ $t('Başlangıç ve bitiş saatini seç. Süre dolunca eski fiyat kendiliğinden döner.', 'Pick a start and an end. When time is up, the old price comes back by itself.') }}</p>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════ KARGO VE FATURA --}}
    <section aria-labelledby="kargo-baslik" class="ana-bolum">
        <div class="wrap ana-kargo">
            <div class="ana-kargo__yazi">
                <h2 id="kargo-baslik" class="ana-h2">{{ $t('Kargo ve fatura, siparişin içinde.', 'Shipping and invoice, inside the order.') }}</h2>
                <p>{{ $t('Siparişi açtığında kalemler, kargo gönderisi ve fatura aynı ekranda. Takip numarası, bildirimi destekleyen kanallara kendiliğinden iletilir.', 'Open an order and its items, shipment and invoice are on the same screen. Tracking numbers go to the channels that accept them.') }}</p>
                <p><a class="ana-bag" href="{{ $en ? route('site.features') : route('site.solution', 'kargo-bildirimi') }}">{{ $t('Kargo bildirimi nasıl çalışır', 'How it works') }} <span aria-hidden="true">→</span></a></p>
            </div>
            <div class="ana-kargo__ekran">
                <img class="ana-kargo__a" src="{{ $img('kalemler') }}" width="1248" height="{{ $en ? 798 : 722 }}" loading="lazy" decoding="async" alt="{{ $t('Siparişin kalemleri ve toplamı', 'Order items and total') }}">
                <img class="ana-kargo__b" src="{{ $img('kargo') }}" width="608" height="412" loading="lazy" decoding="async" alt="{{ $t('Aynı siparişin kargo gönderisi: takip numarası ve hazır etiket', 'Shipment of the same order: tracking number and label ready') }}">
                <img class="ana-kargo__c" src="{{ $img('fatura') }}" width="608" height="308" loading="lazy" decoding="async" alt="{{ $t('Aynı siparişin fatura kutusu ve Fatura kes düğmesi', 'Invoice box of the same order') }}">
            </div>
        </div>
    </section>

    {{-- ═══════════════════════ GÜVENLİK --}}
    <section aria-labelledby="guven-baslik" class="ana-bolum ana-bolum--bitisik">
        <div class="wrap">
            <div class="ana-kutu ana-kutu--mavi ana-guven">
                <div class="ana-guven__yazi">
                    <h2 id="guven-baslik" class="ana-h2">{{ $t('Mağazanda son söz senin.', 'You have the last word in your store.') }}</h2>
                    <p>{{ $t('Yeni bağladığın kanala hiçbir şey yazılmaz. Ürün, fiyat ve stok gönderimini kanal kanal sen açarsın.', 'Nothing is written to a newly connected channel. You switch on products, prices and stock, channel by channel.') }}</p>
                </div>
                <div class="ana-guven__ekran"><img src="{{ $img('izin') }}" width="1528" height="722" loading="lazy" decoding="async" alt="{{ $t('Panelde kanal kartı: ürün, fiyat ve stok gönderimi izinleri tek tek açılıp kapanıyor', 'Channel card in the panel: write permissions for products, prices and stock with individual switches') }}"></div>
                <ul>
                    @foreach ($security as [$title, $text])
                        <li>
                            <h3>{{ $title }}</h3>
                            <p>{{ $text }}</p>
                        </li>
                    @endforeach
                </ul>
                @unless ($en)
                    <p class="ana-guven__son"><a class="ana-bag" href="{{ route('site.security') }}">Güvenlik ve KVKK ayrıntıları <span aria-hidden="true">→</span></a></p>
                @endunless
            </div>
        </div>
    </section>

    {{-- ═══════════════════════ BÜTÜN ÖZELLİKLER --}}
    @if (count($solutionMenu ?? []))
        <section aria-labelledby="ozellik-baslik" class="ana-bolum">
            <div class="wrap">
                <h2 id="ozellik-baslik" class="ana-ozellik__baslik">{{ $t('Hepsi her pakette', 'All of it, in every plan') }}</h2>
                <ul class="ana-ozellik">
                    @foreach ($solutionMenu as $item)
                        <li><a href="{{ $item['url'] }}">{{ $item['label'] }}</a></li>
                    @endforeach
                </ul>
                <p class="mt-8"><a class="ana-bag" href="{{ route('site.features') }}">{{ $t('Bütün özellikler', 'All features') }} <span aria-hidden="true">→</span></a></p>
            </div>
        </section>
    @endif

    {{-- ═══════════════════════ ADIMLAR --}}
    <section id="nasil-calisir" aria-labelledby="nasil-baslik" class="ana-bolum ana-bolum--bitisik">
        <div class="wrap">
            <div class="ana-ikili">
                <h2 id="nasil-baslik" class="ana-h2">{{ $t('Üç adımda kurulur.', 'Set up in three steps.') }}</h2>
                <p>{{ $t('Kod yazmazsın. Ücretli pakette kurulumu ve ilk ürün aktarımını birlikte yaparız.', 'No code. On paid plans we do the setup and first import with you.') }}
                    @unless ($en)
                        <a class="ana-bag" href="{{ route('site.services') }}">Kurulum ve hizmetler <span aria-hidden="true">→</span></a>
                    @endunless
                </p>
            </div>
            <ol class="ana-adim">
                @foreach ($steps as [$title, $body])
                    <li>
                        @if ($stepShots)
                            @include('site.partials.step-shot', ['shot' => $stepShots[$loop->index], 'n' => $loop->iteration, 'alt' => $stepAlts[$loop->index]])
                        @endif
                        <h3 class="heading-3">{{ $title }}</h3>
                        <p class="muted">{{ $body }}</p>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    {{-- ═══════════════════════ PAKETLER (sayfanın tek gri bölümü) --}}
    @if (count($plans))
        <section id="fiyatlar" aria-labelledby="fiyat-baslik" class="ana-bolum bg-soft">
            <div class="wrap">
                <div class="ana-ikili">
                    <h2 id="fiyat-baslik" class="ana-h2">{{ $t('İşinin büyüklüğüne göre paket.', 'A plan for the size of your business.') }}</h2>
                    <p>{{ $t('Fiyatlar aylık ve Türk lirası. Özellikler her pakette aynı; ürün, kanal, kullanıcı ve fatura sayısı değişir.', 'Prices are monthly, in Turkish lira. Features are the same in every plan; products, channels, users and invoices differ.') }}
                        <a class="ana-bag" href="{{ $en ? route('site.en.pricing') : route('site.pricing') }}">{{ $t('Paketleri karşılaştır', 'Compare plans') }} <span aria-hidden="true">→</span></a>
                    </p>
                </div>
                <div class="mt-10">
                    @include('site.partials.plans', ['plans' => $plans, 'isLoggedIn' => $isLoggedIn, 'lang' => $lang ?? 'tr'])
                </div>
            </div>
        </section>
    @endif

    {{-- ═══════════════════════ SSS (kısa; tamamı /sss) --}}
    <section id="sss" aria-labelledby="sss-baslik" class="ana-bolum">
        <div class="wrap ana-sss">
            <div>
                <h2 id="sss-baslik" class="ana-h2">{{ $t('Sık sorulanlar', 'Frequently asked questions') }}</h2>
                <p>{{ $t('Aradığın cevap burada yoksa bize yaz.', 'Can\'t find your answer? Write to us.') }}</p>
                <p class="ana-sss__bag">
                    <a class="ana-bag" href="{{ $en ? route('site.en', 'faq') : route('site.faq') }}">{{ $t('Bütün sorular', 'All questions') }} <span aria-hidden="true">→</span></a>
                    <a class="ana-bag" href="{{ route('site.contact') }}">{{ $t('Bize yaz', 'Write to us') }} <span aria-hidden="true">→</span></a>
                </p>
            </div>
            @include('site.partials.faq', ['faqs' => $faqs, 'openFirst' => true])
        </div>
    </section>

    @include('site.partials.cta', ['lang' => $lang ?? 'tr'])
@endsection
