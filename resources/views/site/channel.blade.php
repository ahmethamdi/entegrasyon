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
    $t = \App\Support\Site\SiteText::picker($lang ?? 'tr');
    $code = $channel['code'];
    $name = $channel['name'];

    // Bulunma eki elle tutulur: yabancı marka adının okunuşu yazılışından
    // tahmin edilemez ("Shopify" i ile biter, a ile okunur). Sözlükte yoksa nötr kalıp.
    $locative = [
        'trendyol' => "Trendyol'da", 'shopify' => "Shopify'da", 'woocommerce' => "WooCommerce'te",
        'etsy' => "Etsy'de", 'ebay' => "eBay'de", 'hepsiburada' => "Hepsiburada'da",
        'kaufland' => "Kaufland'da", 'idefix' => "İdefix'te", 'jtl' => "JTL-Wawi'de",
        'amazon' => "Amazon'da", 'n11' => "N11'de", 'pazarama' => "Pazarama'da",
        'ciceksepeti' => "Çiçeksepeti'nde", 'ikas' => "ikas'ta", 'ticimax' => "Ticimax'ta",
        'peaksite' => "Peaksite'ta", 'otto' => "OTTO Market'te",
    ];
    $loc = $t($locative[$code] ?? "{$name} mağazanda", "on {$name}");

    // Giriş zemini katalogdaki grubun rengi: Türkiye kırmızı, mağaza yeşil, yurt dışı mavi.
    $turkey = ['trendyol', 'hepsiburada', 'n11', 'pazarama', 'ciceksepeti', 'idefix'];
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
    [$heroW, $heroH] = @getimagesize(public_path($heroFile)) ?: [1536, 1240];

    $w = $channel['works'] ?? [];
    $st = $channel['status'] ?? [];
    // [başlık, açıklama, durum]: açıklama kodda olanı anlatır, durum matristen.
    $stock = [$t('Stok', 'Stock'), ($w['inventory'] ?? false)
        ? $t("Başka bir kanalda satış olunca {$loc}ki stok da düşer. Adedi panelde düzeltirsen yeni sayı buraya da gider.", "When you sell elsewhere, stock {$loc} goes down too. Correct a quantity in the panel and the new number is sent here as well.")
        : $t("Stoğu {$loc}, kanalın kendi panelinde yönetirsin.", "You manage stock {$loc}, in the channel's own panel."), $st['inventory'] ?? null];
    $orders = [$t('Siparişler', 'Orders'), ($w['order_import'] ?? false)
        ? $t("{$name} siparişleri diğer kanallarının siparişleriyle aynı listeye düşer.", "{$name} orders land in the same list as orders from your other channels.")
        : $t("{$name} siparişlerini kanalın kendi panelinde görürsün.", "You see {$name} orders in the channel's own panel."), $st['order_import'] ?? null];
    $more = [
        [$t('Fiyat', 'Prices'), ($w['price'] ?? false)
            ? $t("Panelde değiştirdiğin fiyat buraya da gider. Fiyatı {$loc} kendin değiştirirsen üzerine yazmayız; hangisinin geçerli olacağına sen karar verirsin.", "Prices you change in the panel are sent here. If you change one {$loc} yourself, we do not overwrite it; you decide which one counts.")
            : $t("Fiyatı {$loc}, kanalın kendi panelinde değiştirirsin.", "You change prices {$loc}, in the channel's own panel."), $st['price'] ?? null],
        [$t('Ürün yayınlama', 'Publishing products'), ($w['publishing'] ?? false)
            ? $t('Ürünü panelden gönderirsin. Kanal reddederse sebebi panelde yazar; düzeltip tekrar gönderirsin.', 'You send products from the panel. If the channel rejects one, the panel shows why; fix it and send again.')
            : $t("Yeni ürünü {$loc}, kanalın kendi panelinde açarsın. 34Pazar mevcut ilanlarının stok ve fiyatını yönetir.", "You create new products {$loc}, in the channel's own panel. 34Pazar manages stock and prices of your existing listings."), $st['publishing'] ?? null],
        [$t('Kargo takip numarası', 'Tracking numbers'), ($w['shipment'] ?? false)
            ? $t('Numarayı panelde siparişe yazarsın; numara bu kanala iletilir ve sipariş orada da kargolandı görünür.', 'Enter the number on the order in the panel; it is sent to the channel and the order shows as shipped there too.')
            : $t("Numarayı {$loc}, kanalın kendi panelinde girersin. Sipariş 34Pazar listesinde yine görünür.", "You enter the number {$loc}, in the channel's own panel. The order still shows in your 34Pazar list."), $st['shipment'] ?? null],
    ];

    $fields = $form ? array_merge($form['secretFields'] ?? [], $form['identityFields'] ?? []) : [];
    $required = array_values(array_filter($fields, fn ($f) => ! ($f['optional'] ?? false)));
    $connectable = $form && ! ($form['appMissing'] ?? false) && ($form['connectable'] ?? true);

    // Kanala özgü sorular — cevaplar bağlantı formunun tanımından üretilir.
    $faqs = [];
    if ($required !== []) {
        $faqs[] = ['q' => "{$name} bağlamak için hangi bilgiler gerekiyor?", 'a' => 'Zorunlu olanlar: '.implode(', ', array_column($required, 'label')).'.'.(count($fields) > count($required) ? ' Diğer alanlar isteğe bağlıdır; boş bırakırsan varsayılan değer kullanılır.' : '')];
    }
    if ($form['help'] ?? null) {
        $faqs[] = ['q' => "Bu bilgileri {$name} tarafında nerede bulurum?", 'a' => $form['help']];
    }
    if ($form) {
        $faqs[] = ['q' => 'Bağlayınca kanaldaki ürünlerim hemen değişir mi?', 'a' => ($form['writesOnConnect'] ?? false)
            ? "{$name} bağlantısında stok ve fiyat gönderimi açık başlar; ürün yayını kapalı kalır. İzinleri Kanallar ekranında bağlantının kartından değiştirirsin."
            : 'Hayır. Yeni bağlantıda ürün yayını, fiyat ve stok gönderimi kapalı başlar; bağlantı kurmak kanala tek bir şey yazmaz. İzinleri hazır olduğunda kanal kanal sen açarsın.'];
    }
    $faqs = array_merge($faqs, $channelFaqs ?? []);

    $others = array_values(array_filter($channels, fn ($c) => $c['code'] !== $code && $c['available']));
    $description = $t("{$name} entegrasyonu: {$name} stoğunu, fiyatını ve siparişlerini diğer kanallarınla birlikte tek panelden yönet.", "{$name} integration: manage {$name} stock, prices and orders with your other channels from one panel.");
@endphp

@section('title', $t("{$name} entegrasyonu: stok, sipariş ve fiyat tek panelde", "{$name} integration: stock, orders and prices in one panel"))
@section('description', \Illuminate\Support\Str::limit($description, 157))

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home'), 'url' => route('home')],
        ['name' => $t('Entegrasyonlar', 'Integrations'), 'url' => route('site.channels')],
        ['name' => $name, 'url' => route('site.channel', $code)],
    ]])
    @if (count($faqs))
        @include('site.partials.seo.faq', ['faqs' => $faqs])
    @endif
@endpush

@section('content')
    <section class="{{ $tone }} overflow-hidden" aria-labelledby="kanal-h1">
        <div class="wrap grid grid-cols-1 gap-10 pt-6 lg:grid-cols-12 lg:gap-12 lg:pt-8">
            <div class="lg:col-span-6 lg:pb-16">
                <nav aria-label="{{ $t('Konum', 'Breadcrumb') }}" class="text-sm text-ink-2">
                    <ol class="flex flex-wrap items-center gap-2">
                        <li><a href="{{ route('site.channels') }}" class="link-u hover:text-ink">{{ $t('Entegrasyonlar', 'Integrations') }}</a></li>
                        <li aria-hidden="true">/</li>
                        <li aria-current="page" class="font-semibold text-ink">{{ $name }}</li>
                    </ol>
                </nav>
                <div class="mt-8 lg:mt-12">@include('site.partials.channel-icon', ['ch' => $channel, 'size' => 'xl'])</div>
                <h1 id="kanal-h1" class="h-page mt-6">{{ $t("{$name} entegrasyonu", "{$name} integration") }}</h1>
                <p class="lead mt-4 max-w-[46ch] !text-ink-2">{{ $t("{$name} mağazanı bağla; stok diğer kanallarınla birlikte düşsün, siparişlerin tek listede toplansın.", "Connect your {$name} store: stock moves together with your other channels and orders gather in one list.") }}</p>
                <div class="mt-7 flex flex-wrap gap-3">
                    <a href="{{ $isLoggedIn ? url('/panel') : route('register') }}" class="btn btn-primary btn-lg">{{ $isLoggedIn ? $t('Panele git', 'Open panel') : $t('Ücretsiz dene', 'Try free') }}</a>
                    <a href="#baglanti-h2" class="btn btn-secondary btn-lg">{{ $t('Nasıl bağlanır', 'How to connect') }}</a>
                </div>
                <ul class="fk-checks mt-8 font-semibold">
                    <li>{{ $t('Ücretsiz pakette kart bilgisi gerekmez', 'No card needed on the free plan') }}</li>
                    <li>{{ $t('Bağlantı anahtarların şifreli saklanır', 'Your connection keys are stored encrypted') }}</li>
                    <li>{{ $t('Ücretli paketlerde kurulumu birlikte yaparız', 'On paid plans we set it up with you') }}</li>
                </ul>
            </div>
            <div class="fk-peek lg:col-span-6">
                <img src="{{ asset($heroFile) }}" alt="{{ $hasConnectShot ? $t("34Pazar panelinde {$name} bağlama formu", "The {$name} connection form in the 34Pazar panel") : $t('34Pazar panelinde sipariş listesi', 'Order list in the 34Pazar panel') }}" width="{{ intdiv($heroW, 2) }}" height="{{ intdiv($heroH, 2) }}" class="fk-screen w-full" decoding="async" fetchpriority="high">
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════ NE ÇALIŞIR (matristen) --}}
    <section class="section" aria-labelledby="calisan-h2">
        <div class="wrap">
            <h2 id="calisan-h2" class="heading-2">{{ $t("{$loc} neler çalışır.", "What works {$loc}.") }}</h2>
            <div class="mt-8 grid grid-cols-1 gap-5 lg:grid-cols-2">
                @foreach ([[$stock, 'fk-trust', 'urunler', 2332, 1124, $t('Panelde ürün listesi: stok, fiyat ve kanal durumu', 'Product list in the panel: stock, price and channel status')], [$orders, 'fk-blue', 'siparisler', 1652, 1150, $t('Panelde bütün kanalların sipariş listesi', 'Orders from every channel in the panel')]] as [[$title, $body, $status], $box, $img, $iw, $ih, $alt])
                    <div class="fk-box {{ $box }} flex flex-col !pr-0 !pb-0">
                        <div class="pr-6 lg:pr-10">
                            <h3 class="heading-3">{{ $title }}</h3>
                            <p class="mt-2 max-w-[48ch]">{{ $body }}</p>
                            @if ($status)
                                <p class="mt-3 text-sm font-semibold" data-status="{{ $status->value }}">{{ $status->publicLabel() }}</p>
                            @endif
                        </div>
                        <div class="fk-crop mt-7">
                            <img src="{{ asset("{$shotDir}{$img}.webp") }}" alt="{{ $alt }}" width="{{ $iw / 2 }}" height="{{ $ih / 2 }}" class="fk-screen" loading="lazy" decoding="async">
                        </div>
                    </div>
                @endforeach
            </div>
            <dl class="mt-10 grid gap-x-10 gap-y-8 md:grid-cols-3">
                @foreach ($more as [$title, $body, $status])
                    <div class="border-t-2 border-ink pt-4">
                        <dt class="heading-3">{{ $title }}</dt>
                        @if ($status)
                            <dd class="mt-1 text-sm font-semibold {{ $status->publicTone() === 'live' ? 'text-ok' : 'muted' }}" data-status="{{ $status->value }}">{{ $status->publicLabel() }}</dd>
                        @endif
                        <dd class="mt-2 muted">{{ $body }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>
    </section>

    {{-- ═══════════════════════════════════ BAĞLANTI (panelin gerçek formundan) --}}
    <section class="section bg-soft" aria-labelledby="baglanti-h2">
        <div class="wrap grid grid-cols-1 gap-10 lg:grid-cols-12 lg:gap-14">
            <div class="lg:col-span-6">
                <h2 id="baglanti-h2" class="heading-2 scroll-mt-24">{{ $t('Nasıl bağlanır?', 'How do you connect?') }}</h2>

                @if ($installOnly ?? false)
                    <ol class="fk-steps mt-8">
                        <li>
                            <h3 class="heading-3">{{ $t("34Pazar uygulamasını {$name} mağazana kur", "Install the 34Pazar app in your {$name} store") }}</h3>
                            <p class="mt-2 muted">{{ $form['help'] ?? $t("Kurulum bağlantısını bizden iste; adres ya da anahtar girmen gerekmez.", 'Ask us for the install link; you do not need to enter an address or a key.') }}</p>
                        </li>
                        <li>
                            <h3 class="heading-3">{{ $t('İzinleri onayla', 'Approve the permissions') }}</h3>
                            <p class="mt-2 muted">{{ $t('Onayladığında mağazan 34Pazar hesabına kendiliğinden bağlanır.', 'Once you approve, your store connects to your 34Pazar account by itself.') }}</p>
                        </li>
                        <li>
                            <h3 class="heading-3">{{ $t('Gönderim izinlerini kontrol et', 'Check the sending permissions') }}</h3>
                            <p class="mt-2 muted">{{ $t('Stok, fiyat ve ürün gönderimini Kanallar ekranında ayrı ayrı açıp kapatırsın.', 'Turn stock, price and product sending on or off separately on the Channels screen.') }}</p>
                        </li>
                    </ol>
                    <p class="mt-8"><a href="{{ route('site.contact', ['konu' => 'destek']) }}#form" class="fk-link">{{ $t('Kurulumda yardım iste', 'Ask for help with the setup') }}</a></p>
                @elseif (! $connectable)
                    <p class="lead mt-4">{{ $t("{$name} bağlantısını seninle birlikte kuruyoruz. Mağazanı yaz, adımları gönderelim.", "We set up the {$name} connection together with you. Tell us about your store and we will send the steps.") }}</p>
                    <a href="{{ route('site.contact', ['konu' => 'destek']) }}#form" class="btn btn-primary mt-6">{{ $t('Bize yaz', 'Contact us') }}</a>
                @else
                    <ol class="fk-steps mt-8">
                        <li>
                            <h3 class="heading-3">{{ $fields === [] ? $t("{$name} tarafında hazırlık", "Prepare on {$name}") : $t("{$name} tarafında bilgileri al", "Get your details from {$name}") }}</h3>
                            <p class="mt-2 muted">{{ $form['help'] ?? $t("{$name} satıcı panelinden API bilgilerini al; panel aynı adlarla sorar.", "Get the API details from your {$name} seller panel; our panel asks for them by the same names.") }}</p>
                            @if (($form['steps'] ?? []) !== [])
                                <ol class="mt-3 list-decimal space-y-1 pl-5 muted [overflow-wrap:anywhere]">
                                    @foreach ($form['steps'] as $step)
                                        <li>{{ $step }}</li>
                                    @endforeach
                                </ol>
                            @endif
                        </li>
                        <li>
                            <h3 class="heading-3">{{ $t("34Pazar'da bağla", 'Connect in 34Pazar') }}</h3>
                            <p class="mt-2 muted">{{ $t("Panelde Kanallar ekranında Mağaza bağla'ya bas ve kanal olarak {$name} seç.", "In the panel open Channels, choose Connect store and pick {$name}.") }}
                                @if ($form['oauth'] ?? false)
                                    {{ $t("Kaydedince {$name} izin ekranı açılır, izni orada verirsin.", "After saving, the {$name} permission screen opens and you approve it there.") }}
                                @else
                                    {{ $t('Bilgileri kaydet; 34Pazar bağlantıyı dener ve sonucu aynı ekranda gösterir.', 'Save the details; 34Pazar tests the connection and shows the result on the same screen.') }}
                                @endif
                            </p>
                        </li>
                        <li>
                            <h3 class="heading-3">{{ $t('Gönderim izinlerini aç', 'Turn on sending') }}</h3>
                            <p class="mt-2 muted">
                                @if ($form['writesOnConnect'] ?? false)
                                    {{ $t('Bu bağlantıda stok ve fiyat gönderimi açık başlar, ürün yayını kapalı kalır. İzinleri Kanallar ekranından değiştirirsin.', 'On this connection stock and price sending start on, product publishing stays off. Change permissions on the Channels screen.') }}
                                @else
                                    {{ $t('Ürün, fiyat ve stok gönderimi kapalı başlar; bağlantı kurmak mağazanda bir şey değiştirmez. Hazır olduğunda Kanallar ekranından açarsın.', 'Product, price and stock sending start off; connecting changes nothing in your store. Turn them on from the Channels screen when you are ready.') }}
                                @endif
                            </p>
                        </li>
                    </ol>
                    @if ($hasGuide)
                        <p class="mt-8"><a href="{{ route('site.help.channel', $code) }}" class="fk-link">{{ $t("{$name} bağlama rehberini aç", "Open the {$name} connection guide") }}</a></p>
                    @endif
                @endif
            </div>

            @if ($connectable && $fields !== [])
                <div class="lg:col-span-6">
                    <div class="rounded-2xl bg-white p-6 lg:p-8">
                        <h3 class="heading-3">{{ $t('Panelde istenen bilgiler', 'What the panel asks for') }}</h3>
                        <dl class="mt-4 divide-y divide-line">
                            @foreach ($fields as $field)
                                <div class="py-4 last:pb-0">
                                    <dt class="flex flex-wrap items-baseline justify-between gap-x-4 font-semibold text-ink">
                                        {{ $field['label'] }}
                                        @if ($field['masked'] ?? false)
                                            <span class="text-sm fk-text-trust">{{ $t('şifreli saklanır', 'stored encrypted') }}</span>
                                        @elseif (($field['optional'] ?? false) && ! str_contains($field['label'], 'isteğe bağlı'))
                                            <span class="text-sm font-normal muted">{{ $t('isteğe bağlı', 'optional') }}</span>
                                        @endif
                                    </dt>
                                    @if (($field['hint'] ?? '') !== '')
                                        <dd class="mt-1 text-sm muted [overflow-wrap:anywhere]">{{ $field['hint'] }}</dd>
                                    @endif
                                </div>
                            @endforeach
                        </dl>
                    </div>
                    <p class="fk-trust mt-4 rounded-2xl px-6 py-5">{{ $t('Gizli anahtarlar kaydedildikten sonra panelde bir daha gösterilmez.', 'Secret keys are never shown in the panel again after saving.') }}
                        <a href="{{ route('site.security') }}" class="font-semibold underline underline-offset-4">{{ $t('Verini nasıl koruyoruz', 'How we protect your data') }}</a></p>
                </div>
            @else
                <div class="lg:col-span-6 lg:pt-2">
                    <div class="fk-box fk-trust !pr-0 !pb-0">
                        <p class="heading-3 pr-6">{{ $t('Kanala ne gideceğine sen karar verirsin', 'You decide what is sent to the channel') }}</p>
                        <p class="mt-2 max-w-[44ch] pr-6">{{ $t('Her bağlantının kendi izinleri var; istediğin an kapatırsın.', 'Every connection has its own permissions; turn them off whenever you like.') }}</p>
                        <div class="fk-crop mt-7 !h-[13rem]">
                            <img src="{{ asset("{$shotDir}izinler.webp") }}" alt="{{ $t('Panelde kanala yazma izinleri', 'Channel write permissions in the panel') }}" width="1067" height="347" class="fk-screen !h-[18rem]" loading="lazy" decoding="async">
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
                    <h2 id="kanal-sss-h2" class="heading-2">{{ $t("{$name} hakkında sık sorulanlar", "Questions about {$name}") }}</h2>
                    <p class="mt-4 muted">{{ $t('Cevabı burada yoksa', 'Not answered here?') }} <a href="{{ route('site.contact') }}" class="fk-link">{{ $t('bize yaz', 'Contact us') }}</a></p>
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
            <h2 id="diger-kanal-h2" class="heading-2">{{ $t("{$name} ile birlikte bağlayabileceğin kanallar", "Channels you can connect alongside {$name}") }}</h2>
            <div class="mt-7">
                @include('site.partials.channel-list', ['channels' => $others, 'mini' => true, 'lang' => $lang ?? 'tr'])
            </div>
        </section>
    @endif

    @include('site.partials.cta', ['lang' => $lang ?? 'tr'])
@endsection
