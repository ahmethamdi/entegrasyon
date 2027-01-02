{{--
    /entegrasyonlar/{kod}: tek şablon, `$channel` ile sürülür. Kapalı kanalın
    sayfası 404'tür (SiteController), bu dosya yalnız açık kanal çizer.

    DURUM ELLE YAZILMAZ: etiket S15 sertifikasyon matrisinden
    (`$channel['status']`, `CertificationStatus::publicLabel()`); desteklenmeyen
    iş "kanalın panelinde" der, atlanmaz.

    BAĞLANTI METNİ ELLE YAZILMAZ: alanlar, ipuçları ve "nereden alınır"
    `ChannelConnectForm::present()`'ten, panelde satıcının gördüğünün aynısı
    (/yardim rehberiyle aynı kaynak). Girişteki ekran görüntüsü de kanalın
    gerçek formu: `images/site/fiyat-kanal/bagla/{kod}.webp`. Dosyası olmayan
    yeni kanalda sipariş ekranı gösterilir, giriş boş kalmaz.
--}}
@extends('site.layout')

@php
    $t = \App\Support\Site\SiteText::picker($lang);
    $code = $channel['code'];
    $name = $channel['name'];

    // Bulunma eki elle tutulur: yabancı marka adının okunuşu yazılışından
    // tahmin edilemez ("Shopify" i ile biter, a ile okunur). Sözlükte yoksa nötr kalıp.
    $locative = [
        'trendyol' => "Trendyol'da", 'shopify' => "Shopify'da", 'woocommerce' => "WooCommerce'te",
        'etsy' => "Etsy'de", 'ebay' => "eBay'de", 'hepsiburada' => "Hepsiburada'da",
        'kaufland' => "Kaufland'da", 'idefix' => "İdefix'te", 'jtl' => "JTL-Wawi'de",
        'amazon' => "Amazon'da", 'n11' => "N11'de", 'pazarama' => "Pazarama'da",
        'ciceksepeti' => "Çiçeksepeti'nde", 'ikas' => "ikas'ta", 'ticimax' => "Ticimax'ta", 'prestashop' => "PrestaShop'ta", 'wix' => "Wix'te",
        'peaksite' => "Peaksite'ta", 'otto' => "OTTO Market'te",
        'ideasoft' => "IdeaSoft'ta", 'tsoft' => "T-Soft'ta", 'temu' => "Temu'da", 'pttavm' => "PttAVM'de",
        'shopier' => "Shopier'de",
    ];
    $loc = $t($locative[$code] ?? "{$name} mağazanda", "on {$name}", "bei {$name}");

    // Giriş zemini katalogdaki grubun rengi: Türkiye kırmızı, mağaza yeşil, yurt dışı mavi.
    $turkey = ['trendyol', 'hepsiburada', 'n11', 'pazarama', 'ciceksepeti', 'idefix', 'pttavm'];
    $tone = match (true) {
        in_array($code, $turkey, true) => 'bg-tint-red',
        $channel['marketplace'] => 'bg-tint-blue',
        default => 'bg-tint-green',
    };

    $shotDir = 'images/site/fiyat-kanal/';
    $connectFile = "{$shotDir}bagla/{$code}.webp";
    // Yalnız birkaç satırlık formda (OTTO) giriş boş kalırdı; orada da sipariş ekranı.
    $hasConnectShot = is_file(public_path($connectFile)) && (getimagesize(public_path($connectFile))[1] ?? 0) >= 700;
    $heroFile = $hasConnectShot ? $connectFile : "{$shotDir}siparisler.webp";
    // Kanal başına form yalnız Türkçe çekildi; EN/DE'de panelin İngilizce kanal ekranı.
    if ($lang !== 'tr') {
        [$hasConnectShot, $heroFile] = [false, 'images/site/ozellik/kanal-en.webp'];
    }
    [$heroW, $heroH] = @getimagesize(public_path($heroFile)) ?: [1536, 1240];

    $w = $channel['works'] ?? [];
    $st = $channel['status'] ?? [];
    // [başlık, açıklama, durum]: açıklama kodda olanı anlatır, durum matristen.
    $stock = [$t('Stok', 'Stock', 'Bestand'), ($w['inventory'] ?? false)
        ? $t("Başka bir kanalda satış olunca {$loc}ki stok da düşer. Adedi panelde düzeltirsen yeni sayı buraya da gider.", "When you sell elsewhere, stock {$loc} goes down too. Correct a quantity in the panel and the new number is sent here as well.", "Verkaufen Sie auf einem anderen Kanal, sinkt auch der Bestand {$loc}. Korrigieren Sie die Menge im Panel, geht die neue Zahl ebenfalls hierher.")
        : $t("Stoğu {$loc}, kanalın kendi panelinde yönetirsin.", "You manage stock {$loc}, in the channel's own panel.", "Den Bestand {$loc} pflegen Sie im Panel des Kanals."), $st['inventory'] ?? null];
    $orders = [$t('Siparişler', 'Orders', 'Bestellungen'), ($w['order_import'] ?? false)
        ? $t("{$name} siparişleri diğer kanallarının siparişleriyle aynı listeye düşer.", "{$name} orders land in the same list as orders from your other channels.", "Bestellungen von {$name} landen in derselben Liste wie die Ihrer anderen Kanäle.")
        : $t("{$name} siparişlerini kanalın kendi panelinde görürsün.", "You see {$name} orders in the channel's own panel.", "Bestellungen von {$name} sehen Sie im Panel des Kanals."), $st['order_import'] ?? null];
    $more = [
        [$t('Fiyat', 'Prices', 'Preise'), ($w['price'] ?? false)
            ? $t("Panelde değiştirdiğin fiyat buraya da gider. Fiyatı {$loc} kendin değiştirirsen üzerine yazmayız; hangisinin geçerli olacağına sen karar verirsin.", "Prices you change in the panel are sent here. If you change one {$loc} yourself, we do not overwrite it; you decide which one counts.", "Preise, die Sie im Panel ändern, werden hierher gesendet. Ändern Sie einen Preis direkt {$loc}, überschreiben wir ihn nicht. Sie entscheiden, welcher gilt.")
            : $t("Fiyatı {$loc}, kanalın kendi panelinde değiştirirsin.", "You change prices {$loc}, in the channel's own panel.", "Preise {$loc} ändern Sie im Panel des Kanals."), $st['price'] ?? null],
        [$t('Ürün yayınlama', 'Publishing products', 'Produkte veröffentlichen'), ($w['publishing'] ?? false)
            ? $t('Ürünü panelden gönderirsin. Kanal reddederse sebebi panelde yazar; düzeltip tekrar gönderirsin.', 'You send products from the panel. If the channel rejects one, the panel shows why; fix it and send again.', 'Sie senden Produkte aus dem Panel. Lehnt der Kanal eines ab, steht dort der Grund. Sie korrigieren und senden erneut.')
            : $t("Yeni ürünü {$loc}, kanalın kendi panelinde açarsın. 34Pazar mevcut ilanlarının stok ve fiyatını yönetir.", "You create new products {$loc}, in the channel's own panel. 34Pazar manages stock and prices of your existing listings.", "Neue Produkte legen Sie {$loc} im Panel des Kanals an. 34Pazar verwaltet Bestand und Preise Ihrer vorhandenen Angebote."), $st['publishing'] ?? null],
        [$t('Kargo takip numarası', 'Tracking numbers', 'Sendungsnummern'), ($w['shipment'] ?? false)
            ? $t('Numarayı panelde siparişe yazarsın; numara bu kanala iletilir ve sipariş orada da kargolandı görünür.', 'Enter the number on the order in the panel; it is sent to the channel and the order shows as shipped there too.', 'Sie tragen die Nummer im Panel in der Bestellung ein. Sie geht an den Kanal, und die Bestellung gilt auch dort als versendet.')
            : (($w['order_import'] ?? false)
                ? $t("Numarayı {$loc}, kanalın kendi panelinde girersin. Sipariş 34Pazar listesinde yine görünür.", "You enter the number {$loc}, in the channel's own panel. The order still shows in your 34Pazar list.", "Die Nummer tragen Sie {$loc} im Panel des Kanals ein. In Ihrer Liste in 34Pazar bleibt die Bestellung sichtbar.")
                : $t("Numarayı {$loc}, kanalın kendi panelinde girersin.", "You enter the number {$loc}, in the channel's own panel.", "Die Nummer tragen Sie {$loc} im Panel des Kanals ein.")), $st['shipment'] ?? null],
    ];

    $fields = $form ? array_merge($form['secretFields'] ?? [], $form['identityFields'] ?? []) : [];
    $required = array_values(array_filter($fields, fn ($f) => ! ($f['optional'] ?? false)));
    $connectable = $form && ! ($form['appMissing'] ?? false) && ($form['connectable'] ?? true);

    // Kanala özgü sorular — cevaplar bağlantı formunun tanımından üretilir.
    $faqs = [];
    if ($required !== []) {
        $need = implode(', ', array_column($required, 'label'));
        $rest = count($fields) > count($required);
        $faqs[] = [
            'q' => $t("{$name} bağlamak için hangi bilgiler gerekiyor?", "Which details do I need to connect {$name}?", "Welche Angaben brauche ich, um {$name} zu verbinden?"),
            'a' => $t("Zorunlu olanlar: {$need}.", "Required: {$need}.", "Erforderlich sind: {$need}.")
                .($rest ? $t(' Diğer alanlar isteğe bağlıdır; boş bırakırsan varsayılan değer kullanılır.', ' The other fields are optional; the default value is used if you leave them empty.', ' Die übrigen Felder sind optional. Bleiben sie leer, gilt der Standardwert.') : ''),
        ];
    }
    if ($form['help'] ?? null) {
        $faqs[] = ['q' => $t("Bu bilgileri {$name} tarafında nerede bulurum?", "Where do I find these details on {$name}?", "Wo finde ich diese Angaben bei {$name}?"), 'a' => $form['help']];
    }
    if ($form) {
        $faqs[] = [
            'q' => $t('Bağlayınca kanaldaki ürünlerim hemen değişir mi?', 'Do my products on the channel change as soon as I connect?', 'Ändern sich meine Produkte auf dem Kanal sofort nach dem Verbinden?'),
            'a' => ($form['writesOnConnect'] ?? false)
                ? $t("{$name} bağlantısında stok ve fiyat gönderimi açık başlar; ürün yayını kapalı kalır. İzinleri Kanallar ekranında bağlantının kartından değiştirirsin.", "On a {$name} connection, stock and price sending start on and product publishing stays off. You change this on the connection's card on the Channels screen.", "Bei {$name} sind Bestand und Preise von Anfang an eingeschaltet, das Veröffentlichen von Produkten bleibt aus. Ändern können Sie das in der Kanalansicht auf der Karte der Verbindung.")
                : $t('Hayır. Yeni bağlantıda ürün yayını, fiyat ve stok gönderimi kapalı başlar; bağlantı kurmak kanala tek bir şey yazmaz. İzinleri hazır olduğunda kanal kanal sen açarsın.', 'No. On a new connection, product publishing, price and stock sending start off, so connecting changes nothing on the channel. You turn them on when you are ready.', 'Nein. Das Senden von Produkten, Preisen und Bestand ist bei einer neuen Verbindung ausgeschaltet, das Verbinden allein ändert auf dem Kanal nichts. Sie schalten es ein, wenn Sie so weit sind.'),
        ];
    }
    // Yurt dışı siparişi tanıma ayarı açıksa (`services.trendyol.export_orders`).
    if ($code === 'trendyol' && config('services.trendyol.export_orders')) {
        $faqs[] = [
            'q' => $t('Trendyol yurtdışı siparişlerim de gelir mi?', 'Do my Trendyol international orders arrive too?', 'Kommen auch meine Auslandsbestellungen von Trendyol an?'),
            'a' => $t("Evet. Türkiye hesabına gelen mikro ihracat ve yurt dışı aracılığı siparişleri aynı listeye düşer ve yurt dışı siparişi olarak işaretlenir. 34Pazar bu siparişlere yurt içi faturası kesmez; ihracat faturasını kendi e-fatura programından kesersin.", 'Yes. Micro export and international intermediary orders on your Turkish account land in the same list and are marked as international. 34Pazar does not issue a domestic invoice for them; you issue the export invoice in your own e-invoice software.', 'Ja. Mikroexport- und Auslandsvermittlungs-Bestellungen Ihres türkischen Kontos landen in derselben Liste und sind als Auslandsbestellung gekennzeichnet. 34Pazar stellt dafür keine Inlandsrechnung aus. Die Exportrechnung erstellen Sie in Ihrer eigenen Rechnungssoftware.'),
        ];
    }
    // Arama motoruna yalnız kanala özgü sorular işaretlenir; ortak sorular
    // (her kanal sayfasında aynı) /sss sayfasında işaretlidir.
    $ownFaqs = $faqs;
    $faqs = array_merge($faqs, $channelFaqs ?? []);

    $others = array_values(array_filter($channels, fn ($c) => $c['code'] !== $code && $c['available']));
    $description = ($w['order_import'] ?? false)
        ? $t("{$name} entegrasyonu: {$name} stoğunu, fiyatını ve siparişlerini diğer kanallarınla birlikte tek panelden yönet.", "{$name} integration: manage {$name} stock, prices and orders with your other channels from one panel.", "{$name}-Anbindung: Bestand, Preise und Bestellungen von {$name} zusammen mit Ihren anderen Kanälen in einem Panel verwalten.")
        : $t("{$name} entegrasyonu: {$name} stoğunu ve fiyatını diğer kanallarınla birlikte tek panelden yönet.", "{$name} integration: manage {$name} stock and prices with your other channels from one panel.", "{$name}-Anbindung: Bestand und Preise von {$name} zusammen mit Ihren anderen Kanälen in einem Panel verwalten.");
@endphp

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home', 'Startseite'), 'url' => $u('home')],
        ['name' => $t('Entegrasyonlar', 'Integrations', 'Integrationen'), 'url' => $u('channels')],
        ['name' => $name, 'url' => $u('channel', $code)],
    ]])
    @if (count($ownFaqs))
        @include('site.partials.seo.faq', ['faqs' => $ownFaqs])
    @endif
@endpush

@section('content')
    <section class="{{ $tone }} overflow-hidden" aria-labelledby="kanal-h1">
        <div class="wrap grid grid-cols-1 gap-10 pt-6 lg:grid-cols-12 lg:gap-12 lg:pt-8">
            <div class="lg:col-span-6 lg:pb-16">
                <nav aria-label="{{ $t('Konum', 'Breadcrumb', 'Seitenpfad') }}" class="text-sm text-ink-2">
                    <ol class="flex flex-wrap items-center gap-2">
                        <li><a href="{{ $u('channels') }}" class="link-u hover:text-ink">{{ $t('Entegrasyonlar', 'Integrations', 'Integrationen') }}</a></li>
                        <li aria-hidden="true">/</li>
                        <li aria-current="page" class="font-semibold text-ink">{{ $name }}</li>
                    </ol>
                </nav>
                <div class="mt-8 lg:mt-12">@include('site.partials.channel-icon', ['ch' => $channel, 'size' => 'xl'])</div>
                <h1 id="kanal-h1" class="h-page mt-6">{{ $t("{$name} entegrasyonu", "{$name} integration", "{$name}-Anbindung") }}</h1>
                <p class="lead mt-4 max-w-[46ch] !text-ink-2">{{ ($w['order_import'] ?? false) ? $t("{$name} mağazanı bağla; stok diğer kanallarınla birlikte düşsün, siparişlerin tek listede toplansın.", "Connect your {$name} store: stock moves together with your other channels and orders gather in one list.", "Verbinden Sie Ihren Shop bei {$name}: Der Bestand läuft mit Ihren anderen Kanälen zusammen, alle Bestellungen stehen in einer Liste.") : $t("{$name} mağazanı bağla; stok ve fiyatın diğer kanallarınla birlikte tek panelden yürüsün.", "Connect your {$name} store: stock and prices run from one panel with your other channels.", "Verbinden Sie Ihren Shop bei {$name}: Bestand und Preise laufen mit Ihren anderen Kanälen in einem Panel.") }}</p>
                <div class="mt-7 flex flex-wrap gap-3">
                    <a href="{{ $isLoggedIn ? url('/panel') : route('register') }}" class="btn btn-primary btn-lg">{{ $isLoggedIn ? $t('Panele git', 'Open panel', 'Panel öffnen') : $t('Ücretsiz dene', 'Try free', 'Kostenlos testen') }}</a>
                    <a href="#baglanti-h2" class="btn btn-secondary btn-lg">{{ $t('Nasıl bağlanır', 'How to connect', 'So verbinden Sie den Kanal') }}</a>
                </div>
                <ul class="fk-checks mt-8 font-semibold">
                    <li>{{ $t('Ücretsiz pakette kart bilgisi gerekmez', 'No card needed on the free plan', 'Im kostenlosen Tarif ist keine Karte nötig') }}</li>
                    <li>{{ $t('Bağlantı anahtarların şifreli saklanır', 'Your connection keys are stored encrypted', 'Ihre Schlüssel werden verschlüsselt gespeichert') }}</li>
                    <li><a href="{{ $u('service', 'kurulum-ve-veri-tasima') }}" class="underline underline-offset-4">{{ $t('Ücretli paketlerde kurulumu birlikte yaparız', 'On paid plans we set it up with you', 'In kostenpflichtigen Tarifen richten wir es gemeinsam ein') }}</a></li>
                </ul>
            </div>
            <div class="fk-peek lg:col-span-6">
                <img src="{{ asset($heroFile) }}" alt="{{ $hasConnectShot ? $t("34Pazar panelinde {$name} bağlama formu", "The {$name} connection form in the 34Pazar panel", "Das Formular für {$name} im 34Pazar-Panel") : $t('34Pazar panelinde sipariş listesi', 'Connected channels in the 34Pazar panel', 'Verbundene Kanäle im 34Pazar-Panel') }}" width="{{ intdiv($heroW, 2) }}" height="{{ intdiv($heroH, 2) }}" class="fk-screen w-full" decoding="async" fetchpriority="high">
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════ NE ÇALIŞIR (matristen) --}}
    <section class="section" aria-labelledby="calisan-h2">
        <div class="wrap">
            <h2 id="calisan-h2" class="heading-2">{{ $t("{$loc} neler çalışır.", "What works {$loc}.", "Was {$loc} funktioniert.") }}</h2>
            <div class="mt-8 grid grid-cols-1 gap-5 lg:grid-cols-2">
                @foreach ([[$stock, 'fk-trust', ...($lang === 'tr' ? ["{$shotDir}urunler", 2332, 1124] : ['images/site/ozellik/urunler-tablo-en', 2368, 1120]), $t('Panelde ürün listesi: stok, fiyat ve kanal durumu', 'Product list in the panel: stock, price and channel status', 'Produktliste im Panel: Bestand, Preis und Status je Kanal')], [$orders, 'fk-blue', ...($lang === 'tr' ? ["{$shotDir}siparisler", 1652, 1150] : ['images/site/ozellik/siparisler-tablo-en', 2368, 1200]), $t('Panelde bütün kanalların sipariş listesi', 'Orders from every channel in the panel', 'Bestellungen aller Kanäle im Panel')]] as [[$title, $body, $status], $box, $img, $iw, $ih, $alt])
                    <div class="fk-box {{ $box }} flex flex-col !pr-0 !pb-0">
                        <div class="pr-6 lg:pr-10">
                            <h3 class="heading-3">{{ $title }}</h3>
                            <p class="mt-2 max-w-[48ch]">{{ $body }}</p>
                            @if ($status)
                                <p class="mt-3 text-sm font-semibold" data-status="{{ $status->value }}">{{ $status->publicLabel($lang) }}</p>
                            @endif
                        </div>
                        <div class="fk-crop mt-7">
                            <img src="{{ asset("{$img}.webp") }}" alt="{{ $alt }}" width="{{ $iw / 2 }}" height="{{ $ih / 2 }}" class="fk-screen" loading="lazy" decoding="async">
                        </div>
                    </div>
                @endforeach
            </div>
            <dl class="mt-10 grid gap-x-10 gap-y-8 md:grid-cols-3">
                @foreach ($more as [$title, $body, $status])
                    <div class="border-t-2 border-ink pt-4">
                        <dt class="heading-3">{{ $title }}</dt>
                        @if ($status)
                            <dd class="mt-1 text-sm font-semibold {{ $status->publicTone() === 'live' ? 'text-ok' : 'muted' }}" data-status="{{ $status->value }}">{{ $status->publicLabel($lang) }}</dd>
                        @endif
                        <dd class="mt-2 muted">{{ $body }}</dd>
                    </div>
                @endforeach
            </dl>
            @include('site.partials.ilgili', ['links' => $relatedSolutions, 'class' => 'mt-10 flex flex-wrap gap-x-8 gap-y-3', 'bag' => 'fk-link'])
        </div>
    </section>

    {{-- ═══════════════════════════════════ BAĞLANTI (panelin gerçek formundan) --}}
    <section class="section bg-soft" aria-labelledby="baglanti-h2">
        <div class="wrap grid grid-cols-1 gap-10 lg:grid-cols-12 lg:gap-14">
            <div class="lg:col-span-6">
                <h2 id="baglanti-h2" class="heading-2 scroll-mt-24">{{ $t('Nasıl bağlanır?', 'How do you connect?', 'So stellen Sie die Verbindung her') }}</h2>

                @if ($installOnly ?? false)
                    <ol class="fk-steps mt-8">
                        <li>
                            <h3 class="heading-3">{{ $t("{$name} uygulamalarından Peaksite Pazaryeri'ni kur", "Install the Peaksite Pazaryeri app in your {$name} store", "Installieren Sie die App „Peaksite Pazaryeri“ in Ihrem {$name}-Shop") }}</h3>
                            <p class="mt-2 muted">{{ $form['help'] ?? $t("Kurulum bağlantısını bizden iste; adres ya da anahtar girmen gerekmez.", 'Ask us for the install link; you do not need to enter an address or a key.', 'Fragen Sie uns nach dem Installationslink. Adresse und Schlüssel brauchen Sie nicht einzugeben.') }}</p>
                        </li>
                        <li>
                            <h3 class="heading-3">{{ $t('İzinleri onayla', 'Approve the permissions', 'Berechtigungen bestätigen') }}</h3>
                            <p class="mt-2 muted">{{ $t('Onayladığında mağazan 34Pazar hesabına kendiliğinden bağlanır.', 'Once you approve, your store connects to your 34Pazar account by itself.', 'Nach Ihrer Bestätigung wird der Shop automatisch mit Ihrem 34Pazar-Konto verbunden.') }}</p>
                        </li>
                        <li>
                            <h3 class="heading-3">{{ $t('Gönderim izinlerini kontrol et', 'Check the sending permissions', 'Senderechte prüfen') }}</h3>
                            <p class="mt-2 muted">{{ $t('Stok, fiyat ve ürün gönderimini Kanallar ekranında ayrı ayrı açıp kapatırsın.', 'Turn stock, price and product sending on or off separately on the Channels screen.', 'In der Kanalansicht schalten Sie das Senden von Bestand, Preisen und Produkten einzeln ein und aus.') }}</p>
                        </li>
                    </ol>
                    <p class="mt-8"><a href="{{ $u('contact', null, ['konu' => 'destek']) }}#form" class="fk-link">{{ $t('Kurulumda yardım iste', 'Ask for help with the setup', 'Hilfe bei der Einrichtung anfragen') }}</a></p>
                @elseif (! $connectable)
                    <p class="lead mt-4">{{ $t("{$name} bağlantısını seninle birlikte kuruyoruz. Mağazanı yaz, adımları gönderelim.", "We set up the {$name} connection together with you. Tell us about your store and we will send the steps.", "Die Verbindung mit {$name} richten wir gemeinsam mit Ihnen ein. Schreiben Sie uns kurz zu Ihrem Shop, wir senden Ihnen die Schritte.") }}</p>
                    <a href="{{ $u('contact', null, ['konu' => 'destek']) }}#form" class="btn btn-primary mt-6">{{ $t('Bize yaz', 'Contact us', 'Schreiben Sie uns') }}</a>
                @else
                    <ol class="fk-steps mt-8">
                        <li>
                            <h3 class="heading-3">{{ $fields === [] ? $t("{$name} tarafında hazırlık", "Prepare on {$name}", "Vorbereitung bei {$name}") : $t("{$name} tarafında bilgileri al", "Get your details from {$name}", "Zugangsdaten bei {$name} abrufen") }}</h3>
                            <p class="mt-2 muted">{{ $form['help'] ?? $t("{$name} satıcı panelinden API bilgilerini al; panel aynı adlarla sorar.", "Get the API details from your {$name} seller panel; our panel asks for them by the same names.", "Die API-Daten finden Sie im Händlerbereich von {$name}. Unser Panel fragt sie unter denselben Namen ab.") }}</p>
                            @if (($form['steps'] ?? []) !== [])
                                <ol class="mt-3 list-decimal space-y-1 pl-5 muted [overflow-wrap:anywhere]">
                                    @foreach ($form['steps'] as $step)
                                        <li>{{ $step }}</li>
                                    @endforeach
                                </ol>
                            @endif
                        </li>
                        <li>
                            <h3 class="heading-3">{{ $t("34Pazar'da bağla", 'Connect in 34Pazar', 'In 34Pazar verbinden') }}</h3>
                            <p class="mt-2 muted">{{ $t("Panelde Kanallar ekranında Mağaza bağla'ya bas ve kanal olarak {$name} seç.", "In the panel open Channels, choose Connect store and pick {$name}.", "Öffnen Sie im Panel „Kanallar“ (Kanäle), klicken Sie auf „Mağaza bağla“ (Shop verbinden) und wählen Sie {$name}.") }}
                                @if ($form['oauth'] ?? false)
                                    {{ $t("Kaydedince {$name} izin ekranı açılır, izni orada verirsin.", "After saving, the {$name} permission screen opens and you approve it there.", "Nach dem Speichern öffnet sich die Freigabeseite von {$name}. Dort erteilen Sie die Berechtigung.") }}
                                @else
                                    {{ $t('Bilgileri kaydet; 34Pazar bağlantıyı dener ve sonucu aynı ekranda gösterir.', 'Save the details; 34Pazar tests the connection and shows the result on the same screen.', 'Speichern Sie die Angaben. 34Pazar testet die Verbindung und zeigt das Ergebnis direkt an.') }}
                                @endif
                            </p>
                        </li>
                        <li>
                            <h3 class="heading-3">{{ $t('Gönderim izinlerini aç', 'Turn on sending', 'Senden einschalten') }}</h3>
                            <p class="mt-2 muted">
                                @if ($form['writesOnConnect'] ?? false)
                                    {{ $t('Bu bağlantıda stok ve fiyat gönderimi açık başlar, ürün yayını kapalı kalır. İzinleri Kanallar ekranından değiştirirsin.', 'On this connection stock and price sending start on, product publishing stays off. Change permissions on the Channels screen.', 'Bei dieser Verbindung sind Bestand und Preise von Anfang an eingeschaltet, das Veröffentlichen von Produkten bleibt aus. Ändern können Sie das in der Kanalansicht.') }}
                                @else
                                    {{ $t('Ürün, fiyat ve stok gönderimi kapalı başlar; bağlantı kurmak mağazanda bir şey değiştirmez. Hazır olduğunda Kanallar ekranından açarsın.', 'Product, price and stock sending start off; connecting changes nothing in your store. Turn them on from the Channels screen when you are ready.', 'Das Senden von Produkten, Preisen und Bestand ist zunächst aus, durch das Verbinden ändert sich in Ihrem Shop nichts. Wenn Sie so weit sind, schalten Sie es in der Kanalansicht ein.') }}
                                @endif
                            </p>
                        </li>
                    </ol>
                    @if ($hasGuide && $lang === 'tr')
                        <p class="mt-8"><a href="{{ route('site.help.channel', $code) }}" class="fk-link">{{ $t("{$name} bağlama rehberini aç", '') }}</a></p>
                    @endif
                @endif
            </div>

            @if ($connectable && $fields !== [])
                <div class="lg:col-span-6">
                    <div class="rounded-2xl bg-white p-6 lg:p-8">
                        <h3 class="heading-3">{{ $t('Panelde istenen bilgiler', 'What the panel asks for', 'Diese Angaben fragt das Panel ab') }}</h3>
                        <dl class="mt-4 divide-y divide-line">
                            @foreach ($fields as $field)
                                <div class="py-4 last:pb-0">
                                    <dt class="flex flex-wrap items-baseline justify-between gap-x-4 font-semibold text-ink">
                                        {{ $field['label'] }}
                                        @if ($field['masked'] ?? false)
                                            <span class="text-sm fk-text-trust">{{ $t('şifreli saklanır', 'stored encrypted', 'wird verschlüsselt gespeichert') }}</span>
                                        @elseif (($field['optional'] ?? false) && ! str_contains($field['label'], $t('isteğe bağlı', 'optional', 'optional')))
                                            <span class="text-sm font-normal muted">{{ $t('isteğe bağlı', 'optional', 'optional') }}</span>
                                        @endif
                                    </dt>
                                    @if (($field['hint'] ?? '') !== '')
                                        <dd class="mt-1 text-sm muted [overflow-wrap:anywhere]">{{ $field['hint'] }}</dd>
                                    @endif
                                </div>
                            @endforeach
                        </dl>
                    </div>
                    <p class="fk-trust mt-4 rounded-2xl px-6 py-5">{{ $t('Gizli anahtarlar kaydedildikten sonra panelde bir daha gösterilmez.', 'Secret keys are never shown in the panel again after saving.', 'Geheime Schlüssel werden nach dem Speichern nicht mehr angezeigt.') }}
                        <a href="{{ $u('security') }}" class="font-semibold underline underline-offset-4">{{ $t('Verini nasıl koruyoruz', 'How we protect your data', 'So schützen wir Ihre Daten') }}</a></p>
                </div>
            @else
                <div class="lg:col-span-6 lg:pt-2">
                    <div class="fk-box fk-trust !pr-0 !pb-0">
                        <p class="heading-3 pr-6">{{ $t('Kanala ne gideceğine sen karar verirsin', 'You decide what is sent to the channel', 'Sie entscheiden, was an den Kanal geht') }}</p>
                        <p class="mt-2 max-w-[44ch] pr-6">{{ $t('Her bağlantının kendi izinleri var; istediğin an kapatırsın.', 'Every connection has its own permissions; turn them off whenever you like.', 'Jede Verbindung hat eigene Rechte, die Sie jederzeit ausschalten können.') }}</p>
                        <div class="fk-crop mt-7 !h-[13rem]">
                            <img src="{{ asset($lang === 'tr' ? "{$shotDir}izinler.webp" : 'images/site/ana/izin-en.webp') }}" alt="{{ $t('Panelde kanala yazma izinleri', 'Channel write permissions in the panel', 'Schreibrechte für Kanäle im Panel') }}" width="{{ $lang === 'tr' ? 1067 : 764 }}" height="{{ $lang === 'tr' ? 347 : 361 }}" class="fk-screen !h-[18rem]" loading="lazy" decoding="async">
                        </div>
                    </div>
                </div>
            @endif
        </div>
    </section>

    {{-- ═══════════════════════════════════ SSS --}}
    @if (count($faqs))
        <section class="section" aria-labelledby="kanal-sss-h2">
            <div class="wrap grid gap-8 lg:grid-cols-12 lg:gap-14">
                <div class="lg:col-span-4">
                    <h2 id="kanal-sss-h2" class="heading-2">{{ $t("{$name} hakkında sık sorulanlar", "Questions about {$name}", "Häufige Fragen zu {$name}") }}</h2>
                    <p class="mt-4 muted">{{ $t('Cevabı burada yoksa', 'Not answered here?', 'Ihre Frage ist nicht dabei?') }} <a href="{{ $u('contact') }}" class="fk-link">{{ $t('bize yaz', 'Contact us', 'Schreiben Sie uns') }}</a></p>
                    @include('site.partials.ilgili', ['links' => $relatedArticles, 'class' => 'mt-6 grid gap-3', 'bag' => 'fk-link'])
                </div>
                <div class="fk-faq lg:col-span-8">
                    @include('site.partials.faq', ['faqs' => $faqs, 'openFirst' => true])
                </div>
            </div>
        </section>
    @endif

    {{-- ═══════════════════════════════════ DİĞER KANALLAR --}}
    @if (count($others))
        <section class="wrap pb-16 lg:pb-20" aria-labelledby="diger-kanal-h2">
            <h2 id="diger-kanal-h2" class="heading-2">{{ $t("{$name} ile birlikte bağlayabileceğin kanallar", "Channels you can connect alongside {$name}", "Kanäle, die Sie zusammen mit {$name} verbinden können") }}</h2>
            <div class="mt-7">
                @include('site.partials.channel-list', ['channels' => $others, 'mini' => true])
            </div>
            @include('site.partials.ilgili', ['links' => $pairLinks, 'class' => 'mt-8 flex flex-wrap gap-x-8 gap-y-3', 'bag' => 'fk-link'])
        </section>
    @endif

    @include('site.partials.cta')
@endsection
