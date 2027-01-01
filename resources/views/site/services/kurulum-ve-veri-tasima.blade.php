{{--
    /hizmetler/kurulum-ve-veri-tasima (6 Kas 2026 · site sprint 1).

    Anlatılan her adım panelde VAR olan ekrana dayanır: CSV içe aktarma
    (ProductImportController), kanaldan ürün içe aktarma (SupportsCatalogImport;
    durumu kanal sayfasında), stok koduyla eşleme, bağlantıdaki yazma
    izinleri (ADR-010: yeni bağlantıda kapalı başlar). "Rakip sistemden tek
    tıkla taşıma" gibi olmayan bir araç YAZILMAZ: eski sistemin dışa
    aktardığı dosya uyarlanır. Fiyat yok → Teklif al.
--}}
@extends('site.layout')

@php
    $t = \App\Support\Site\SiteText::picker($lang);
    $steps = [
        [$t('Ön görüşme', 'First call', 'Erstgespräch'), $t('Hangi kanallarda sattığını, kaç ürünün olduğunu, stok kodlarını (SKU) nasıl tuttuğunu ve şu an hangi sistemi kullandığını konuşuruz. Taşınacak verinin listesini ve sırasını birlikte çıkarırız.', 'We talk about where you sell, how many products you have, how you keep your SKUs and which system you use today. Together we list what needs to move and in which order.', 'Wir sprechen darüber, wo Sie verkaufen, wie viele Produkte Sie haben, wie Ihre Artikelnummern aufgebaut sind und welches System Sie heute nutzen. Gemeinsam legen wir fest, welche Daten in welcher Reihenfolge übernommen werden.')],
        [$t('Ürün verisinin taşınması', 'Moving your product data', 'Übernahme der Produktdaten'), $t('Ürünlerin kanallarda zaten açıksa onları kanaldan içe aktarırız. Başka bir entegratörden ya da Excel tablosundan geliyorsan, eski sisteminden aldığın dosyayı 34Pazar\'ın içe aktarma şablonuna uyarlarız. Ürünler stok koduyla eşleşir; aynı ürün iki kez açılmaz.', 'If your products are already on your channels, we import them from there. If you come from another tool or an Excel sheet, we fit the file from your old system into 34Pazar\'s import template. Products are matched by SKU, so nothing is created twice.', 'Sind Ihre Produkte bereits auf den Kanälen, importieren wir sie von dort. Kommen Sie aus einem anderen System oder einer Excel-Tabelle, passen wir die Datei an die Importvorlage von 34Pazar an. Die Zuordnung läuft über die SKU, kein Produkt wird doppelt angelegt.')],
        [$t('Kanalları birlikte bağlama', 'Connecting channels together', 'Kanäle gemeinsam verbinden'), $t('Her kanalın satıcı panelinden alınacak bilgileri ekran başında birlikte buluruz; anahtarları kendi hesabından sen girersin, şifreni bizimle paylaşman gerekmez. Bağlantının çalıştığını Kanallar ekranında birlikte kontrol ederiz.', 'We find the details in each channel\'s seller panel together on screen. You enter the keys from your own account and never share a password with us. Then we check the connection together on the Channels screen.', 'Die nötigen Angaben suchen wir gemeinsam am Bildschirm im Händlerbereich des Kanals. Die Schlüssel geben Sie selbst ein, Ihr Passwort brauchen wir nicht. Danach prüfen wir die Verbindung zusammen in der Kanalansicht.')],
        [$t('Gönderimi kontrollü açma', 'Turning on sync step by step', 'Senden schrittweise einschalten'), $t('Stok sayılarını birlikte kontrol ettikten sonra gönderim izinlerini kanal kanal açarız. Böylece yanlış bir sayı kanala gitmez.', 'Once we have checked the stock counts together, we turn on sending channel by channel, so a wrong number does not reach a channel.', 'Erst prüfen wir gemeinsam die Bestandszahlen, dann schalten wir das Senden Kanal für Kanal ein. So geht keine falsche Zahl raus.')],
        [$t('İlk siparişe kadar eşlik', 'With you until the first order', 'Begleitung bis zur ersten Bestellung'), $t('İlk sipariş panele düşene, stok diğer kanallarda düşene ve takip numarası girilene kadar seninle birlikte izleriz. Takıldığın yerde WhatsApp ve e-postayla yanındayız.', 'We watch with you until the first order arrives, stock goes down on the other channels and the tracking number is entered. If you get stuck, reach us on WhatsApp or by email.', 'Wir begleiten Sie, bis die erste Bestellung eingeht, der Bestand auf den anderen Kanälen sinkt und die Sendungsnummer eingetragen ist. Wenn es hakt, erreichen Sie uns per WhatsApp und E-Mail.')],
    ];
    // Adımın kadrajı; ön görüşmenin ekranı yok.
    $ekranlar = [null, 'ice-aktar', 'trendyol-bagla', 'kanal', 'siparisler-tablo'];
    $needs = [
        $t('Satış yaptığın kanalların satıcı paneline erişim', 'Access to the seller panels of your channels', 'Zugang zu den Händlerbereichen Ihrer Kanäle'),
        $t('Varsa eski sisteminden ya da Excel\'den ürün listesi (stok kodu, barkod, fiyat, stok)', 'A product list from your old system or Excel, if you have one (SKU, barcode, price, stock)', 'Falls vorhanden, eine Produktliste aus dem alten System oder aus Excel (SKU, Barcode, Preis, Bestand)'),
        $t('Ürünlerin stok kodlarının (SKU) kanallarda aynı olup olmadığı bilgisi', 'Whether your SKUs are the same on all channels', 'Die Information, ob Ihre Artikelnummern auf allen Kanälen gleich sind'),
    ];
    $faqs = [
        ['q' => $t('Başka bir entegratörden geçersem ürünlerim kaybolur mu?', 'Will I lose products if I switch from another tool?', 'Gehen beim Umstieg von einem anderen System Produkte verloren?'), 'a' => $t('Hayır. Ürünlerin kanallarda olduğu gibi durur; 34Pazar onları kanaldan okur ya da eski sisteminden aldığın dosyadan içe aktarır. Eski sistemi kapatmadan önce stok sayılarını birlikte karşılaştırırız.', 'No. Your products stay on the channels as they are; 34Pazar reads them from there or imports the file from your old system. Before you shut the old system down, we compare the stock counts together.', 'Nein. Ihre Produkte bleiben auf den Kanälen, wie sie sind. 34Pazar liest sie von dort oder importiert die Datei aus Ihrem alten System. Bevor Sie das alte System abschalten, vergleichen wir gemeinsam die Bestandszahlen.')],
        ['q' => $t('Excel\'de tuttuğum stok listesi yeterli mi?', 'Is my Excel stock list enough?', 'Reicht meine Bestandsliste in Excel?'), 'a' => $t('Çoğu zaman evet. Dosyayı 34Pazar\'ın içe aktarma şablonuna uyarlarız; eksik sütun (ör. barkod) varsa önceden söyleriz.', 'Usually, yes. We fit the file into 34Pazar\'s import template and tell you in advance if a column such as the barcode is missing.', 'Meistens ja. Wir passen die Datei an die Importvorlage von 34Pazar an und sagen Ihnen vorab, wenn eine Spalte wie der Barcode fehlt.')],
        ['q' => $t('Ücretsiz kurulum desteğinden farkı ne?', 'How is this different from the free setup help?', 'Worin unterscheidet sich das von der kostenlosen Starthilfe?'), 'a' => $t('Ücretli paketlerde ilk kanalı bağlamak ve ilk ürün aktarımı zaten ücretsiz. Bu hizmet; bütün kanalların bağlanmasını, eski sistemden tam veri taşımayı ve ilk siparişe kadar eşliği kapsar.', 'On paid plans, connecting the first channel and the first product import are already free. This service covers connecting all your channels, a full data migration from your old system and support until the first order.', 'In kostenpflichtigen Tarifen sind das Verbinden des ersten Kanals und der erste Produktimport bereits enthalten. Diese Leistung umfasst alle Kanäle, die vollständige Datenübernahme und die Begleitung bis zur ersten Bestellung.')],
        ['q' => $t('Ne kadar tutar?', 'What does it cost?', 'Was kostet das?'), 'a' => $t('Ürün sayısına, kanal sayısına ve eski verinin düzenine göre değişir. Ön görüşmeden sonra yazılı teklif veririz.', 'It depends on the number of products and channels and the state of your old data. You get a written quote after the first call.', 'Das hängt von der Zahl der Produkte und Kanäle und vom Zustand Ihrer bisherigen Daten ab. Nach dem Erstgespräch erhalten Sie ein schriftliches Angebot.')],
    ];
@endphp

@section('title', $t('Kurulum ve veri taşıma: Excel\'den ya da başka entegratörden 34Pazar\'a', 'Setup and data migration to 34Pazar', 'Einrichtung und Datenübernahme für 34Pazar'))
@section('description', $t('Ürünlerini, stok kodlarını ve kanal bağlantılarını 34Pazar\'a birlikte taşıyalım: Excel ya da başka entegratörden geçiş, kanalları birlikte bağlama, ilk siparişe kadar eşlik.', 'We move your products, SKUs and channel connections to 34Pazar with you: from Excel or another tool, connecting channels together, with you until the first order.', 'Wir übernehmen Produkte, Artikelnummern und Kanalverbindungen gemeinsam mit Ihnen: Umstieg von Excel oder einem anderen System, Begleitung bis zur ersten Bestellung.'))

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home', 'Startseite'), 'url' => $u('home')],
        ['name' => $t('Hizmetler', 'Services', 'Leistungen'), 'url' => $u('services')],
        ['name' => $service['title'], 'url' => $u('service', $service['slug'])],
    ]])
    @include('site.partials.seo.faq', ['faqs' => $faqs])
@endpush

@section('content')
    <section class="oz-giris zemin-mavi" aria-labelledby="kurulum-h1">
        <div class="wrap pt-8 lg:pt-10">
            @include('site.partials.yol', ['yol' => [[$t('Ana sayfa', 'Home', 'Startseite'), $u('home')], [$t('Hizmetler', 'Services', 'Leistungen'), $u('services')], [$service['title'], null]]])
            <div class="grid gap-10 pt-8 lg:grid-cols-12 lg:gap-12 lg:pt-12">
                <div class="lg:col-span-6 lg:pb-20">
                    <h1 id="kurulum-h1" class="oz-baslik oz-baslik--orta">{{ $t('Excel\'den ya da eski entegratöründen, birlikte geçelim.', 'Moving from Excel or another tool? We do it with you.', 'Von Excel oder einem anderen System: Wir steigen gemeinsam um.') }}</h1>
                    <p class="lead mt-5 max-w-[52ch]">{{ $service['summary'] }}</p>
                    <div class="mt-8 flex flex-wrap gap-3">
                        <a href="{{ \App\Support\Site\Services::offerUrl($service['slug'], $lang) }}" class="btn btn-primary btn-lg">{{ $t('Teklif al', 'Get a quote', 'Angebot anfragen') }}</a>
                        <a href="{{ $u('contact', null, ['konu' => 'gorusme']) }}#form" class="btn btn-secondary btn-lg">{{ $t('Görüşme planla', 'Book a call', 'Gespräch vereinbaren') }}</a>
                    </div>
                </div>
                <div class="oz-giris__ekran lg:col-span-6">
                    @include('site.partials.kadraj', ['ad' => 'urunler-tablo', 'eager' => true, 'alt' => $t('Ürün listesi: taşınan ürünlerin stok kodu, fiyatı, adedi ve kanalları', 'Product list: SKU, price, quantity and channels of the migrated products', 'Produktliste: SKU, Preis, Menge und Kanäle der übernommenen Produkte')])
                </div>
            </div>
        </div>
    </section>

    @include('site.partials.guven-satiri')

    <section class="section" aria-labelledby="adim-h2">
        <div class="wrap">
            <h2 id="adim-h2" class="heading-2">{{ $t('Nasıl ilerliyoruz?', 'How we work', 'So gehen wir vor') }}</h2>
            <ol class="mt-8 grid">
                @foreach ($steps as [$title, $body])
                    @php $ekran = $ekranlar[$loop->index] ?? null; @endphp
                    <li class="grid gap-6 border-t border-line py-10 lg:grid-cols-12 lg:items-center lg:gap-12">
                        <div class="flex gap-5 {{ $ekran ? 'lg:col-span-6' : 'lg:col-span-9' }}">
                            <span class="adim-no w-8 shrink-0" aria-hidden="true">{{ $loop->iteration }}</span>
                            <div>
                                <h3 class="heading-3">{{ $title }}</h3>
                                <p class="mt-2 muted">{{ $body }}</p>
                            </div>
                        </div>
                        @if ($ekran)
                            <div class="sahne sahne--alt {{ $ekran === 'ice-aktar' ? 'sahne--dar' : 'sahne--sag' }} zemin-{{ $loop->even ? 'yesil' : 'mavi' }} lg:col-span-6">
                                @include('site.partials.kadraj', ['ad' => $ekran, 'class' => 'max-h-[16rem]', 'alt' => $t('Panelden ekran: ', 'Panel screen: ', 'Ansicht aus dem Panel: ').$title])
                            </div>
                        @endif
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    <section class="pb-16 lg:pb-24" aria-labelledby="gerek-h2">
        <div class="wrap">
            <div class="kutu-mavi kutu-ic grid gap-8 lg:grid-cols-12 lg:gap-12">
                <h2 id="gerek-h2" class="heading-2 lg:col-span-4">{{ $t('Senden ne gerekir?', 'What we need from you', 'Was wir von Ihnen brauchen') }}</h2>
                <ul class="onay-liste gap-5 text-lg leading-snug lg:col-span-8">
                    @foreach ($needs as $need)
                        <li>{{ $need }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    <section class="section zemin zemin-yesil" aria-labelledby="sss-h2">
        <div class="wrap grid gap-8 lg:grid-cols-12 lg:gap-12">
            <h2 id="sss-h2" class="heading-2 lg:col-span-4">{{ $t('Sık sorulanlar', 'Frequently asked questions', 'Häufige Fragen') }}</h2>
            <div class="sss-kutu lg:col-span-8">
                @include('site.partials.faq', ['faqs' => $faqs, 'openFirst' => true])
            </div>
        </div>
    </section>

    @include('site.partials.cta', [
        'ctaTitle' => $t('Geçişi birlikte planlayalım.', 'Let us plan the move together.', 'Planen wir den Umstieg gemeinsam.'),
        'ctaText' => $t('Kanallarını ve ürün sayını yaz; kapsamı ve fiyatı yazılı teklifle gönderelim.', 'Send us your channels and number of products. You get scope and price in a written quote.', 'Nennen Sie uns Ihre Kanäle und die Zahl Ihrer Produkte. Umfang und Preis erhalten Sie als schriftliches Angebot.'),
    ])
@endsection
