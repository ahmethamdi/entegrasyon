{{--
    34pazar.com ana sayfası. TR (/), EN (/en) ve DE (/de) aynı şablon; `$lang` metni seçer.

    1 Oca 2027 (kullanıcı kararı): kenardan kenara videoyla açılır, ürün tek
    kaydırıcıda anlatılır. ZEMİN YALNIZ BEYAZ VE AÇIK GRİ, sırayla; renk
    fotoğraftan, panel ekranından ve kırmızı düğmeden gelir. Renkli kutu,
    gölge, cam ve kendiliğinden kayan yazı yok.

    Akış: video → kanal logoları → ürün turu (stok, sipariş, fiyat, kargo,
    kazanç) → güvenlik → 3 adım → paketler ve koşullar → SSS → alt bilgi.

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
    // Panel ekranının İngilizcesi hem EN hem DE sayfada kullanılır; Almanca panel yok.
    $en = $lang !== 'tr';
    $t = \App\Support\Site\SiteText::picker($lang);
    $img = fn (string $name): string => asset('images/site/ana/'.$name.($en ? '-en' : '').'.webp');

    $available = array_values(array_filter($channels, fn ($c) => $c['available']));
    // Resmî logosu olmayan kanal için boş kutu çizilmez; Entegrasyonlar sayfasında listelenir.
    $logos = array_values(array_filter($available, fn ($c) => $c['icon'] ?? null));

    $availableNames = \App\Support\Site\SiteText::join(array_column($available, 'name'), $lang);

    $freePlan = collect($plans)->first(fn ($p) => (float) $p['priceMonthly'] === 0.0);
    $refundDays = (int) config('site.refund_days');

    // Koşullar: her biri bir kaynağa dayanır (plans tablosu, config, güvenlik sayfası).
    $terms = array_values(array_filter([
        $freePlan ? [\App\Support\Site\SiteText::money('0', 'TRY', $lang), $t('Ücretsiz paketle başlarsın', 'Start on the free plan', 'Sie starten im kostenlosen Tarif'), $t('Kart bilgisi istenmez. Süresi yoktur, istediğin kadar kalırsın.', 'No card required. It has no end date, stay as long as you like.', 'Ohne Kreditkarte und ohne Ablaufdatum. Sie bleiben, so lange Sie möchten.')] : null,
        [$t('Aylık', 'Monthly', 'Monatlich'), $t('Taahhüt yok', 'No contract', 'Keine Vertragsbindung'), $t('Ay ay ödersin. Paketini istediğin zaman değiştirir ya da iptal edersin.', 'You pay month by month and change or cancel your plan whenever you like.', 'Sie zahlen Monat für Monat und wechseln oder kündigen, wann Sie möchten.')],
        [$t("{$refundDays} gün", "{$refundDays} days", "{$refundDays} Tage"), $t('Tam iade', 'Full refund', 'Volle Erstattung'), $t('Ücretli pakete geçtin ve olmadı mı? İlk ödemeden sonra paranı geri alırsın.', 'Moved to a paid plan and it is not for you? Get your first payment back.', 'Bezahlter Tarif und doch nicht das Richtige? Sie erhalten Ihre erste Zahlung zurück.')],
    ]));

    // Tur: her slayt bir iş anı (fotoğraf) ve önünde panelin GERÇEK ekranı.
    $tour = [
        ['stok', $t('Stok', 'Stock', 'Bestand'), $t('Bir yerde satılır, her yerde düşer.', 'Sold in one place, updated everywhere.', 'Einmal verkauft, überall abgezogen.'), $t('Stoğunu bir kez girersin. Her satış bir kez düşülür, kalan adet bağlı kanallarına gönderilir.', 'Enter your stock once. Each sale is deducted once and the remaining count goes to your connected channels.', 'Sie geben den Bestand einmal ein. Jeder Verkauf wird einmal abgezogen, die restliche Menge geht an Ihre verbundenen Kanäle.'), [['stok', $en ? 1850 : 1870, 558, $t('Panelde ürün listesi: her ürünün rafta ve satılabilir adedi, yanında bağlı olduğu kanallar', 'Product list in the panel: stock on the shelf and available, with the channels each product is on', 'Produktliste im Panel: Lagerbestand und verfügbare Menge, daneben die Kanäle je Produkt')]]],
        ['siparis', $t('Siparişler', 'Orders', 'Bestellungen'), $t('Bütün siparişler tek listede.', 'Every order in one list.', 'Alle Bestellungen in einer Liste.'), $t('Hangi kanaldan gelirse gelsin; ürünü, tutarı, kargosu ve faturasıyla aynı satırda. Sabah tek ekran açarsın.', 'Whichever channel it comes from, each order sits on one line with its items, total, shipping and invoice. One screen to open in the morning.', 'Egal von welchem Kanal: Produkt, Betrag, Versand und Rechnung stehen in einer Zeile. Morgens öffnen Sie nur noch eine Ansicht.'), [['siparis', $en ? 2396 : 2508, 462, $t('Panelde sipariş listesi: Trendyol, Hepsiburada ve Shopify siparişleri, ürün, tutar ve durumlarıyla', 'Order list in the panel: Trendyol, Hepsiburada and Shopify orders with items, totals and status', 'Bestellliste im Panel: Bestellungen von Trendyol, Hepsiburada und Shopify mit Produkt, Betrag und Status')]]],
        ['fiyat', $t('Fiyat', 'Pricing', 'Preise'), $t('Her kanala kendi fiyatı.', 'The right price for each channel.', 'Für jeden Kanal der passende Preis.'), $t('Komisyonu yüzde olarak ekle, kuruşu yuvarla. Maliyetin altında kalan fiyat kanala gönderilmez, kampanya süresi dolunca eski fiyat döner.', 'Add the commission as a percentage and round the cents. A price below cost is not sent, and the old price returns when a campaign ends.', 'Provision als Prozentsatz aufschlagen, Nachkommastellen runden. Mit Verlustschutz geht kein Preis unter dem Einkaufspreis an den Kanal. Nach einer Aktion gilt wieder der alte Preis.'), [['kural', 1900, 800, $t('Panelde fiyat kuralı: yüzde 15 kanal farkı ve ,90 yuvarlama ile 100 liralık ürün kanala 115,90 olarak gider', 'Price rule in the panel: a 15 percent markup and .90 rounding turn 100 into 115.90 on the channel', 'Preisregel im Panel: 15 Prozent Aufschlag und Rundung auf ,90 machen aus 100 auf dem Kanal 115,90')]]],
        ['kargo', $t('Kargo ve fatura', 'Shipping and invoice', 'Versand & Rechnung'), $t('Kargo ve fatura, siparişin içinde.', 'Shipping and invoice, inside the order.', 'Versand und Rechnung direkt in der Bestellung.'), $t('Kalemler, kargo gönderisi ve fatura aynı ekranda. Takip numarası, bildirimi destekleyen kanallara kendiliğinden iletilir.', 'Items, shipment and invoice are on the same screen. Tracking numbers go to the channels that accept them.', 'Positionen, Sendung und Rechnung stehen in einer Ansicht. Die Sendungsnummer geht automatisch an Kanäle, die das unterstützen.'), [['kargo', 608, 412, $t('Siparişin kargo gönderisi: takip numarası ve hazır etiket', 'Shipment of the order: tracking number and label ready', 'Sendung der Bestellung: Sendungsnummer und fertiges Etikett')], ['fatura', 608, 308, $t('Aynı siparişin fatura kutusu ve Fatura kes düğmesi', 'Invoice box of the same order', 'Rechnungsbereich derselben Bestellung')]]],
        ['kazanc', $t('Kazanç', 'Earnings', 'Gewinn'), $t('Gün sonunda ne kazandığını gör.', 'See what you really earned today.', 'Sehen Sie, was heute wirklich übrig bleibt.'), $t('Satıştan komisyon, kargo ve alış maliyeti düşülür; her siparişin katkısı ayrı satırda yazar.', 'Commission, shipping and purchase cost come off each sale, so every order shows its own contribution.', 'Provision, Versand und Einkaufspreis werden abgezogen. So sehen Sie den Deckungsbeitrag jeder Bestellung.'), [['hero', $en ? 2840 : 2560, $en ? 1540 : 1490, $t('34Pazar panelinden gerçek ekran: günün satışı, kesintiler, katkı ve Hepsiburada, Shopify, Trendyol siparişleri tek tabloda', 'Real 34Pazar panel screen: the day\'s sales, fees, contribution and orders from Hepsiburada, Shopify and Trendyol in one table', 'Echte Ansicht aus dem 34Pazar-Panel: Tagesumsatz, Abzüge, Deckungsbeitrag und Bestellungen von Hepsiburada, Shopify und Trendyol in einer Tabelle')]]],
    ];

    $security = [
        [$t('Anahtarların şifreli saklanır', 'Your keys are stored encrypted', 'Ihre Schlüssel werden verschlüsselt gespeichert'), $t('API bilgilerin AES-256 ile şifrelenir ve panelde bir daha gösterilmez.', 'API credentials are encrypted with AES-256 and never shown again in the panel.', 'Ihre API-Daten werden mit AES-256 verschlüsselt und im Panel nicht wieder angezeigt.')],
        [$t('Her gece şifreli yedek', 'Encrypted backup every night', 'Jede Nacht ein verschlüsseltes Backup'), $t('Yedek ayrı bir veri merkezinde durur ve her hafta geri açılarak denenir.', 'Backups sit in a separate data centre and are test-restored every week.', 'Die Backups liegen in einem anderen Rechenzentrum und werden jede Woche testweise wiederhergestellt.')],
        [$t('Alıcı bilgisi tutulmaz', 'No buyer details kept', 'Keine Käuferdaten'), $t('Alıcının adı, telefonu ve adresi sipariş kaydında saklanmaz.', 'Buyer names, phone numbers and addresses are not stored on the order.', 'Name, Telefonnummer und Adresse des Käufers werden nicht in der Bestellung gespeichert.')],
    ];

    $steps = [
        [$t('Kanallarını bağla', 'Connect your channels', 'Kanäle verbinden'), $t('Bağlantı formu, satıcı panelinden hangi bilgiyi alacağını tek tek gösterir.', 'The form shows exactly which details to copy from each seller panel.', 'Das Formular zeigt genau, welche Angaben Sie aus dem Händlerbereich brauchen.')],
        [$t('Ürünlerini eşle', 'Match your products', 'Produkte zuordnen'), $t('Ürünlerini kanaldan ya da CSV dosyasıyla al. Aynı stok kodu tek üründe birleşir.', 'Import from a channel or a CSV file. The same SKU becomes one product.', 'Import aus einem Kanal oder per CSV-Datei. Gleiche SKU, ein Produkt.')],
        [$t('Tek yerden yönet', 'Manage from one place', 'Alles an einer Stelle verwalten'), $t('Siparişler tek listeye düşer, stok her satışta bağlı kanallarda güncellenir.', 'Orders land in one list and every sale updates stock on connected channels.', 'Bestellungen landen in einer Liste, jeder Verkauf aktualisiert den Bestand auf den verbundenen Kanälen.')],
    ];

    // Adım görselleri panelden gerçek ekran. Üçüncüsü kârlılık tablosu: siparişler kanal logolarıyla.
    $stepShots = \App\Support\Site\StepShots::row(['kanal-bagla', 'ice-aktar'], 2, $lang);
    $stepShots = $stepShots
        ? [...$stepShots, ['src' => 'images/site/ana/adim-siparis'.($en ? '-en' : '').'.webp', 'w' => 960, 'h' => 720, 'mx' => 36, 'my' => 9]]
        : null;
    $stepAlts = [
        $t('Panelde kanal bağlama ekranı: kanal seçimi ve bağlantı bilgileri formu', 'Panel screen for connecting a channel: channel picker and credentials form', 'Kanal im Panel verbinden: Kanalauswahl und Zugangsdaten'),
        $t('Panelde içe aktarma ekranı: kanaldan ürün çekme ve geçmiş aktarımlar', 'Panel import screen: pulling products from a channel and past imports', 'Importansicht im Panel: Produkte aus einem Kanal übernehmen und frühere Importe'),
        $t('Panelde farklı kanallardan gelen siparişler tek tabloda', 'Orders from different channels in one table in the panel', 'Bestellungen verschiedener Kanäle in einer Tabelle im Panel'),
    ];

    // SSS — tek kaynak (`Faq`); ana sayfada ilk beşi, tamamı /sss'te.
    $allFaqs = \App\Support\Site\Faq::general($plans, $channels, $lang);
    $faqs = array_slice($allFaqs, 0, 5);

    $description = $lang !== 'tr'
        ? $t('', 'Manage stock, orders and prices of your marketplaces and online store in one panel. A sale on one channel lowers stock on all the others.', 'Bestand, Bestellungen und Preise Ihrer Marktplätze und Ihres Onlineshops in einem Panel. Ein Verkauf senkt den Bestand auf allen Kanälen.')
        : ($availableNames
            ? "{$availableNames} mağazalarını tek panelden yönet. Bir kanalda satılan ürünün stoğu diğerlerinde de düşer; siparişler tek listede."
            : 'Bütün satış kanallarını tek panelden yönet. Bir kanalda satılan ürünün stoğu diğerlerinde de düşer; siparişler tek listede.');

    $signupUrl = $isLoggedIn ? url('/panel') : route('register');
    $signupLabel = $isLoggedIn ? $t('Panele git', 'Open panel', 'Panel öffnen') : $t('Ücretsiz dene', 'Try free', 'Kostenlos testen');
@endphp

@section('title', $t('Pazaryeri entegrasyonu: stok, sipariş ve kargo tek panelde', 'Marketplace integration: stock, orders and shipping in one panel', 'Marktplatz-Anbindung: Bestand, Bestellungen und Versand in einem Panel'))
@section('description', \Illuminate\Support\Str::limit($description, 157))

@push('jsonld')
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
            <h1 id="hero-baslik">{{ $t('Bütün mağazaların,', 'All your stores,', 'Alle Ihre Shops,') }}<br> {{ $t('tek panel.', 'one panel.', 'ein Panel.') }}</h1>
            <div class="ana-acilis__alt">
                <p>{{ $t('Pazaryerlerini ve e-ticaret siteni bağla. Stok, sipariş, fiyat, kargo ve fatura 34Pazar\'dan yürüsün.', 'Connect your marketplaces and online store. Run stock, orders, prices, shipping and invoices from 34Pazar.', 'Verbinden Sie Marktplätze und Onlineshop. Bestand, Bestellungen, Preise, Versand und Rechnungen laufen über 34Pazar.') }}</p>
                <div class="ana-acilis__dugme">
                    <a href="{{ $signupUrl }}" class="btn btn-primary btn-lg">{{ $signupLabel }}</a>
                    @if ($demoAvailable ?? false)
                        <a href="{{ route('demo') }}" class="btn btn-ghost-light btn-lg" rel="nofollow">{{ $t('Demo paneli gör', 'See the demo panel', 'Demo-Panel ansehen') }}</a>
                    @else
                        <a href="#kanallar" class="btn btn-ghost-light btn-lg">{{ $t('Kanalları gör', 'See the channels', 'Kanäle ansehen') }}</a>
                    @endif
                    <button type="button" class="ana-acilis__dur" data-acilis-dur data-durdur="{{ $t('Videoyu durdur', 'Pause video', 'Video anhalten') }}" data-oynat="{{ $t('Videoyu oynat', 'Play video', 'Video abspielen') }}" aria-label="{{ $t('Videoyu durdur', 'Pause video', 'Video anhalten') }}" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="currentColor"><path data-dur d="M7 5h3.5v14H7zM13.5 5H17v14h-3.5z"/><path data-oyna d="M8 5l11 7-11 7z"/></svg>
                    </button>
                </div>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════ KANAL LOGOLARI: tek sıra, kaydırılır --}}
    @if (count($logos))
        <section id="kanallar" aria-labelledby="kanal-baslik" class="ana-bolum kaydir" data-kaydir>
            <div class="wrap kaydir__ust">
                <div>
                    <h2 id="kanal-baslik" class="ana-h2">{{ $t('Sattığın her yer burada.', 'Everywhere you sell is here.', 'Überall, wo Sie verkaufen.') }}</h2>
                    <p>{{ $t('34Pazar her kanala kendi resmî API\'siyle bağlanır.', '34Pazar connects to each channel through its own official API.', '34Pazar verbindet sich über die offizielle API jedes Kanals.') }}
                        <a class="ana-bag" href="{{ $u('channels') }}">{{ $t('Bütün entegrasyonlar', 'All integrations', 'Alle Integrationen') }} <span aria-hidden="true">→</span></a></p>
                </div>
                <div class="kaydir__oklar" data-kaydir-oklar hidden>
                        <button type="button" data-kaydir-geri aria-label="{{ $t('Önceki', 'Previous', 'Zurück') }}"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
                        <button type="button" data-kaydir-ileri aria-label="{{ $t('Sonraki', 'Next', 'Weiter') }}"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
                    </div>
            </div>
            <ul class="home-logos kaydir__iz ana-logolar" data-kaydir-iz>
                @foreach ($logos as $ch)
                    <li>
                        <a href="{{ $u('channel', $ch['code']) }}">
                            <img src="{{ $ch['icon'] }}" alt="" width="56" height="56" decoding="async">
                            <span>{{ $ch['name'] }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    {{-- ═══════════════════════ ÜRÜN TURU: beş iş anı, tek kaydırıcı --}}
    <section aria-labelledby="tur-baslik" class="ana-bolum bg-soft kaydir" data-kaydir>
        <div class="wrap kaydir__ust">
            <h2 id="tur-baslik" class="ana-h2">{{ $t('Raftan kargoya, tek panelden.', 'From shelf to courier, in one panel.', 'Vom Regal bis zum Versand, in einem Panel.') }}</h2>
            <div class="kaydir__oklar" data-kaydir-oklar hidden>
                        <button type="button" data-kaydir-geri aria-label="{{ $t('Önceki', 'Previous', 'Zurück') }}"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
                        <button type="button" data-kaydir-ileri aria-label="{{ $t('Sonraki', 'Next', 'Weiter') }}"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
                    </div>
        </div>
        <div class="wrap ana-tur__sekme" data-kaydir-sekmeler hidden>
            @foreach ($tour as [$key, $tab])
                <button type="button" data-kaydir-git="{{ $loop->index }}" @if ($loop->first) aria-current="true" @endif>{{ $tab }}</button>
            @endforeach
        </div>
        <ul class="kaydir__iz ana-tur" data-kaydir-iz>
            @foreach ($tour as [$key, $tab, $title, $text, $shots])
                <li>
                    <div class="ana-tur__sahne ana-tur__sahne--{{ $key }}">
                        <img class="ana-tur__foto" src="{{ asset("images/site/ana/sahne-{$key}.webp") }}" width="1800" height="1004" loading="lazy" decoding="async" alt="">
                        <div class="ana-tur__ekran">
                            @foreach ($shots as [$shot, $w, $h, $alt])
                                <picture>
                                    @if ($shot === 'hero')
                                        <source media="(max-width: 47.99rem)" srcset="{{ $img('heromob') }}" width="780" height="1560">
                                    @endif
                                    <img src="{{ $img($shot) }}" width="{{ $w }}" height="{{ $h }}" loading="lazy" decoding="async" alt="{{ $alt }}">
                                </picture>
                            @endforeach
                        </div>
                    </div>
                    <div class="ana-tur__yazi">
                        <h3>{{ $title }}</h3>
                        <p>{{ $text }}</p>
                    </div>
                </li>
            @endforeach
        </ul>
        @if (count($solutionMenu ?? []))
            <div class="wrap ana-ozellik">
                <h3>{{ $t('Hepsi her pakette', 'All of it, in every plan', 'Alles in jedem Tarif') }}</h3>
                <ul>
                    @foreach ($solutionMenu as $item)
                        <li><a href="{{ $item['url'] }}">{{ $item['label'] }}</a></li>
                    @endforeach
                    <li><a class="ana-bag" href="{{ $u('features') }}">{{ $t('Bütün özellikler', 'All features', 'Alle Funktionen') }} <span aria-hidden="true">→</span></a></li>
                </ul>
            </div>
        @endif
    </section>

    {{-- ═══════════════════════ GÜVENLİK --}}
    <section aria-labelledby="guven-baslik" class="ana-bolum">
        <div class="wrap ana-guven">
            <div class="ana-guven__yazi">
                <h2 id="guven-baslik" class="ana-h2">{{ $t('Mağazanda son söz senin.', 'You have the last word in your store.', 'In Ihrem Shop entscheiden Sie.') }}</h2>
                <p>{{ $t('Ürün, fiyat ve stok gönderimini kanal kanal sen açar, istediğin zaman kapatırsın. Ürünlerin sen göndermeden kanalda yayınlanmaz.', 'You switch sending of products, prices and stock on or off for each channel, whenever you like. No product is published until you send it.', 'Ob Produkte, Preise und Bestand an einen Kanal gehen, schalten Sie einzeln ein und aus. Kein Produkt wird veröffentlicht, bevor Sie es senden.') }}</p>
                <p><a class="ana-bag" href="{{ $u('security') }}">{{ $t('Güvenlik ve KVKK ayrıntıları', 'Security and privacy in detail', 'Sicherheit und Datenschutz') }} <span aria-hidden="true">→</span></a></p>
            </div>
            <div class="ana-guven__ekran"><img src="{{ $img('izin') }}" width="1528" height="722" loading="lazy" decoding="async" alt="{{ $t('Panelde kanal kartı: ürün, fiyat ve stok gönderimi izinleri tek tek açılıp kapanıyor', 'Channel card in the panel: write permissions for products, prices and stock with individual switches', 'Kanalkarte im Panel: einzelne Schalter für Produkte, Preise und Bestand') }}"></div>
            <ul class="ana-uclu">
                @foreach ($security as [$title, $text])
                    <li>
                        <h3>{{ $title }}</h3>
                        <p>{{ $text }}</p>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>

    {{-- ═══════════════════════ ADIMLAR --}}
    <section id="nasil-calisir" aria-labelledby="nasil-baslik" class="ana-bolum bg-soft">
        <div class="wrap">
            <div class="ana-ikili">
                <h2 id="nasil-baslik" class="ana-h2">{{ $t('Üç adımda kurulur.', 'Set up in three steps.', 'In drei Schritten eingerichtet.') }}</h2>
                <p>{{ $t('Kod yazmazsın. Ücretli pakette kurulumu ve ilk ürün aktarımını birlikte yaparız.', 'No code. On paid plans we do the setup and first import with you.', 'Ohne Programmieren. In kostenpflichtigen Tarifen übernehmen wir Einrichtung und ersten Produktimport gemeinsam mit Ihnen.') }}
                    <a class="ana-bag" href="{{ $u('services') }}">{{ $t('Kurulum ve hizmetler', 'Setup and services', 'Einrichtung und Leistungen') }} <span aria-hidden="true">→</span></a>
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

    {{-- ═══════════════════════ PAKETLER ve koşullar --}}
    @if (count($plans))
        <section id="fiyatlar" aria-labelledby="fiyat-baslik" class="ana-bolum">
            <div class="wrap">
                <div class="ana-ikili">
                    <h2 id="fiyat-baslik" class="ana-h2">{{ $t('İşinin büyüklüğüne göre paket.', 'A plan for the size of your business.', 'Ein Tarif, der zu Ihrem Geschäft passt.') }}</h2>
                    <p>{{ $t('Fiyatlar aylık ve Türk lirası. Özellikler her pakette aynı; ürün, kanal, kullanıcı ve fatura sayısı değişir.', 'Prices are monthly, in Turkish lira. Features are the same in every plan; products, channels, users and invoices differ.', 'Preise pro Monat in türkischer Lira. Die Funktionen sind überall gleich, unterschiedlich sind Produkte, Kanäle, Benutzer und Rechnungen.') }}
                        <a class="ana-bag" href="{{ $u('pricing') }}">{{ $t('Paketleri karşılaştır', 'Compare plans', 'Tarife vergleichen') }} <span aria-hidden="true">→</span></a>
                    </p>
                </div>
                <div class="mt-10">
                    @include('site.partials.plans', ['plans' => $plans, 'isLoggedIn' => $isLoggedIn])
                </div>
                <h3 class="ana-kosul__baslik">{{ $t('Denemek kolay, ayrılmak da.', 'Easy to try, easy to leave.', 'Leicht getestet, leicht gekündigt.') }}</h3>
                <ul class="ana-uclu">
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
    @endif

    {{-- ═══════════════════════ SSS (kısa; tamamı /sss) --}}
    <section id="sss" aria-labelledby="sss-baslik" class="ana-bolum bg-soft">
        <div class="wrap ana-sss">
            <div>
                <h2 id="sss-baslik" class="ana-h2">{{ $t('Sık sorulanlar', 'Frequently asked questions', 'Häufige Fragen') }}</h2>
                <p>{{ $t('Aradığın cevap burada yoksa bize yaz.', 'Can\'t find your answer? Write to us.', 'Ihre Frage ist nicht dabei? Schreiben Sie uns.') }}</p>
                <p class="ana-sss__bag">
                    <a class="ana-bag" href="{{ $u('faq') }}">{{ $t('Bütün sorular', 'All questions', 'Alle Fragen') }} <span aria-hidden="true">→</span></a>
                    <a class="ana-bag" href="{{ $u('contact') }}">{{ $t('Bize yaz', 'Write to us', 'Schreiben Sie uns') }} <span aria-hidden="true">→</span></a>
                </p>
            </div>
            @include('site.partials.faq', ['faqs' => $faqs, 'openFirst' => true])
        </div>
    </section>

    @include('site.partials.cta')
@endsection
