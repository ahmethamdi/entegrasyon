{{--
    /entegrasyonlar: bütün kanallar `$channels`'tan (channel_types).
    Yalnız açık kanallar listelenir; kapalı kanal burada görünmez, sayfası 404.

    "Hangi kanalda ne yönetilir" tablosu ve kart yazıları `works` alanından
    (sertifikasyon matrisi), elle yazılmaz. Kargo ve fatura bölümü de koddan:
    yalnız satıcıya SUNULAN firmalar (`Carriers::offered()`), Paraşüt yalnız
    uygulama anahtarı tanımlıysa (`ParasutApp::configured()`).
--}}
@extends('site.layout')

@php
    $t = \App\Support\Site\SiteText::picker($lang);
    $available = array_values(array_filter($channels, fn ($c) => $c['available']));
    $names = array_column($available, 'name');
    $list = \App\Support\Site\SiteText::join($names, $lang);
    $description = $list
        ? $t("{$list} entegrasyonu: stok, fiyat, sipariş ve ürün tek panelden.", "{$list}: stock, prices, orders and products from one panel.", "{$list}: Bestand, Preise, Bestellungen und Produkte in einem Panel.")
        : $t('Pazaryeri ve e-ticaret entegrasyonları: stok, fiyat, sipariş ve ürün tek panelden.', 'Marketplace and online store integrations: stock, prices, orders and products from one panel.', 'Anbindung von Marktplätzen und Onlineshops: Bestand, Preise, Bestellungen und Produkte in einem Panel.');

    // Üst menüyle aynı ayrım (partials/header).
    $turkey = ['trendyol', 'hepsiburada', 'n11', 'pazarama', 'ciceksepeti', 'idefix', 'pttavm'];
    $order = fn (array $c): int => (($i = array_search($c['code'], $turkey, true)) === false ? 99 : $i);
    $local = collect($available)->filter(fn ($c) => in_array($c['code'], $turkey, true))->sortBy($order)->values()->all();
    $abroad = collect($available)->filter(fn ($c) => $c['marketplace'] && ! in_array($c['code'], $turkey, true))->values()->all();
    // Trendyol'un yurt dışı siparişleri ayrı bir kanal değil, Trendyol bağlantısının parçası.
    $trendyol = collect($available)->firstWhere('code', 'trendyol');
    $abroadCards = $trendyol && config('services.trendyol.export_orders')
        ? [[...$trendyol, 'name' => $t('Trendyol yurtdışı', 'Trendyol international', 'Trendyol Ausland'), 'url' => $u('channel', 'trendyol').'#kanal-sss-h2', 'does' => $t('Mikro ihracat siparişleri', 'Micro export orders', 'Mikroexport-Bestellungen')], ...$abroad]
        : $abroad;
    $stores = collect($available)->filter(fn ($c) => ! $c['marketplace'] && ! ($c['erp'] ?? false))->values()->all();
    $erps = collect($available)->filter(fn ($c) => $c['erp'] ?? false)->values()->all();

    $groups = array_values(array_filter([
        $local ? ['tr', 'fk-red', $t('Türkiye pazaryerleri', 'Marketplaces in Turkey', 'Marktplätze in der Türkei'), $t('Bir pazaryerinde satılan ürünün stoğu ötekilerde de düşer.', 'A sale on one marketplace lowers stock on the others.', 'Ein Verkauf auf einem Marktplatz senkt den Bestand auf den anderen.'), $local] : null,
        $stores ? ['magaza', 'fk-green', $t('Mağaza altyapıları', 'Online stores', 'Onlineshops'), $t('Kendi siten pazaryerleriyle aynı stoktan satar.', 'Your own store sells from the same stock as the marketplaces.', 'Ihr eigener Shop verkauft aus demselben Bestand wie die Marktplätze.'), $stores] : null,
        $abroadCards ? ['yurtdisi', 'fk-blue', $t('Yurtdışı pazaryerleri', 'International marketplaces', 'Internationale Marktplätze'), $t('Aynı katalogla yurt dışına açıl; fiyat güncel kurla çevrilir.', 'Sell abroad from the same catalogue; prices are converted at the current rate.', 'Mit demselben Katalog ins Ausland verkaufen, Preise werden zum aktuellen Kurs umgerechnet.'), $abroadCards] : null,
        $erps ? ['erp', 'border border-line', $t('ERP ve stok yazılımı', 'ERP and stock software', 'ERP und Warenwirtschaft'), $t('Stoğunu zaten bir programda tutuyorsan oradan okunur.', 'If you already keep stock in an ERP, it is read from there.', 'Führen Sie Ihren Bestand bereits in einem ERP, wird er von dort gelesen.'), $erps] : null,
    ]));

    $caps = [
        'inventory' => $t('Stok', 'Stock', 'Bestand'),
        'price' => $t('Fiyat', 'Price', 'Preis'),
        'order_import' => $t('Sipariş', 'Orders', 'Bestellungen'),
        'publishing' => $t('Ürün', 'Listings', 'Produkte'),
        'shipment' => $t('Kargo', 'Tracking', 'Versand'),
    ];

    $carrierNames = ['yurtici' => 'Yurtiçi Kargo', 'aras' => 'Aras Kargo', 'hepsijet' => 'HepsiJet', 'mng' => 'MNG Kargo', 'geliver' => 'Geliver'];
    $firms = [];
    foreach (\App\Domain\Shipping\Support\Carriers::offered() as $code) {
        if (isset($carrierNames[$code])) {
            $firms[] = [$code, $carrierNames[$code], $t('Kargo gönderisi ve etiket', 'Shipments and labels', 'Sendungen und Etiketten')];
        }
    }
    // Geliver ayar ekranında sunulmuyorsa kurulumu birlikte yapılır.
    if (! in_array('geliver', array_column($firms, 0), true)) {
        $firms[] = ['geliver', 'Geliver', $t('Birden çok kargo firması tek hesapta. Kurulum için', 'Several carriers in one account. For setup,', 'Mehrere Versanddienste in einem Konto. Zur Einrichtung'), [$u('contact', null, ['konu' => 'destek']).'#form', $t('bize yaz', 'contact us', 'schreiben Sie uns')]];
    }
    $firms[] = ['nilvera', 'Nilvera', $t('E-fatura ve e-arşiv', 'E-invoices and e-archive', 'E-Fatura und E-Arşiv')];
    if (\App\Domain\Invoicing\Providers\Parasut\ParasutApp::configured()) {
        $firms[] = ['parasut', 'Paraşüt', $t('E-fatura ve e-arşiv', 'E-invoices and e-archive', 'E-Fatura und E-Arşiv')];
    }
@endphp

{{-- Başlıktaki adlar da veritabanından: kapanan kanal başlıkta kalmasın. --}}

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home', 'Startseite'), 'url' => $u('home')],
        ['name' => $t('Entegrasyonlar', 'Integrations', 'Integrationen'), 'url' => $u('channels')],
    ]])
@endpush

@section('content')
    <section class="wrap pt-4 lg:pt-6" aria-labelledby="kanal-h1">
        <div class="fk-box fk-trust grid items-center gap-10 lg:grid-cols-12 lg:!p-14">
            <div class="lg:col-span-6">
                <h1 id="kanal-h1" class="h-hero max-w-[14ch]">{{ $t('Bir panel, bütün satış kanalların.', 'One panel, all your sales channels.', 'Ein Panel, alle Verkaufskanäle.') }}</h1>
                <p class="mt-5 max-w-[46ch] text-lg">{{ $t('Pazaryerlerini ve kendi mağazanı bağla. Stok, fiyat ve siparişler tek yerden yürür.', 'Connect your marketplaces and your own store. Stock, prices and orders run from one place.', 'Verbinden Sie Ihre Marktplätze und Ihren eigenen Shop. Bestand, Preise und Bestellungen laufen an einer Stelle zusammen.') }}</p>
                <div class="mt-7 flex flex-wrap gap-3">
                    <a href="{{ $isLoggedIn ? url('/panel') : route('register') }}" class="btn btn-light btn-lg !text-ink">{{ $isLoggedIn ? $t('Panele git', 'Open panel', 'Panel öffnen') : $t('Ücretsiz dene', 'Try free', 'Kostenlos testen') }}</a>
                    <a href="{{ $u('pricing') }}" class="btn btn-ghost-light btn-lg">{{ $t('Paketleri gör', 'See plans', 'Tarife ansehen') }}</a>
                </div>
            </div>
            @if (count($available))
                <ul class="fk-wall lg:col-span-6">
                    @foreach ([...$local, ...$stores, ...$abroad, ...$erps] as $ch)
                        <li><a href="{{ $u('channel', $ch['code']) }}" aria-label="{{ $ch['name'] }}">@include('site.partials.channel-icon', ['ch' => $ch, 'size' => 'lg'])</a></li>
                    @endforeach
                </ul>
            @endif
        </div>
        <ul class="fk-checks mt-6 font-semibold md:grid-cols-3 lg:px-4">
            <li>{{ $t('Kanalların kendi API\'leriyle bağlanır', 'Connects through each channel\'s own API', 'Verbindung über die API des jeweiligen Kanals') }}</li>
            <li>{{ $t('Anahtarların şifreli saklanır', 'Your keys are stored encrypted', 'Ihre Schlüssel werden verschlüsselt gespeichert') }}</li>
            <li>{{ $t('Bütün kanallar her pakette açık', 'Every channel is open on every plan', 'Alle Kanäle in jedem Tarif') }}</li>
        </ul>
    </section>

    {{-- ═══════════════════════════════════ KATALOG --}}
    <div class="wrap grid gap-5 pt-12 pb-16 lg:pt-16 lg:pb-20">
        @foreach ($groups as [$id, $tone, $title, $text, $items])
            <section class="fk-box {{ $tone }} {{ $loop->first ? '' : 'grid gap-6 lg:grid-cols-12 lg:gap-10' }}" aria-labelledby="grup-{{ $id }}">
                <div class="{{ $loop->first ? 'flex flex-wrap items-end justify-between gap-x-10 gap-y-3' : 'lg:col-span-4' }}">
                    <h2 id="grup-{{ $id }}" class="heading-2">{{ $title }}</h2>
                    <p class="{{ $loop->first ? 'max-w-[34ch]' : 'mt-3' }} text-ink-2">{{ $text }}</p>
                </div>
                <div class="{{ $loop->first ? 'mt-7' : 'lg:col-span-8' }}">
                    @include('site.partials.channel-list', ['channels' => $items, 'min' => $loop->first ? '19rem' : '17rem'])
                </div>
            </section>
        @endforeach
    </div>

    {{-- ═══════════════════════════════════ HANGİ KANALDA NE --}}
    @if (count($available))
        <section class="section bg-soft" aria-labelledby="tablo-h2">
            <div class="wrap">
                <div class="flex flex-wrap items-end justify-between gap-x-12 gap-y-4">
                    <h2 id="tablo-h2" class="heading-2 max-w-[20ch]">{{ $t('Hangi kanalda ne yönetilir?', 'What can you manage where?', 'Was verwalten Sie wo?') }}</h2>
                    <p class="max-w-[44ch] muted">{{ $t('İşaretli işler 34Pazar panelinden yapılır. Çizgi olanı kanalın kendi panelinden yaparsın.', 'Ticked tasks are done in the 34Pazar panel. Where there is a dash, you use the channel\'s own panel.', 'Was ein Häkchen hat, erledigen Sie im 34Pazar-Panel. Bei einem Strich nutzen Sie das Panel des Kanals.') }}</p>
                </div>
                <div class="mt-8 rounded-2xl bg-white px-4 pb-3 sm:px-6">
                    <table class="fk-cmp" role="table" style="--fk-cols: {{ count($caps) }}; --fk-col: 7.5rem">
                        <caption class="sr-only">{{ $t('Kanal başına panelden yönetilebilen işler', 'Tasks you can manage from the panel, per channel', 'Aufgaben, die Sie je Kanal im Panel erledigen') }}</caption>
                        <thead role="rowgroup">
                            <tr role="row">
                                <td class="fk-cmp__corner" role="cell"></td>
                                @foreach ($caps as $label)
                                    <th scope="col" role="columnheader">{{ $label }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody role="rowgroup">
                            @foreach ([...$local, ...$stores, ...$abroad, ...$erps] as $ch)
                                <tr role="row">
                                    <th scope="row">
                                        <a href="{{ $u('channel', $ch['code']) }}" class="flex items-center gap-3 font-semibold hover:underline">
                                            @include('site.partials.channel-icon', ['ch' => $ch, 'size' => 'md']){{ $ch['name'] }}
                                        </a>
                                    </th>
                                    @foreach ($caps as $key => $label)
                                        <td role="cell">
                                            @if ($ch['works'][$key] ?? false)
                                                <span class="fk-tick" aria-hidden="true"></span><span class="sr-only">{{ $t('34Pazar panelinden', 'In the 34Pazar panel', 'Im 34Pazar-Panel') }}</span>
                                            @else
                                                <span class="fk-none" aria-hidden="true"></span><span class="sr-only">{{ $t('Kanalın kendi panelinden', 'In the channel\'s own panel', 'Im Panel des Kanals') }}</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-6 text-lg">{{ $t('Sattığın kanal listede yok mu?', 'Is your channel missing?', 'Ihr Kanal fehlt?') }}
                    <a href="{{ $u('contact') }}" class="fk-link">{{ $t('Hangisi olduğunu bize yaz', 'Tell us which one', 'Sagen Sie uns, welcher') }}</a></p>
            </div>
        </section>
    @endif

    {{-- ═══════════════════════════════════ İKİLİLER (content/pairs.php, iki kanalı da açık olanlar) --}}
    @if (count($pairLinks))
        <section class="section" aria-labelledby="ikili-h2">
            <div class="wrap grid grid-cols-1 gap-8 lg:grid-cols-12 lg:gap-14">
                <div class="lg:col-span-4">
                    <h2 id="ikili-h2" class="heading-2">{{ $t('Hangi iki kanalı birlikte kullanıyorsun?', 'Which two channels do you run together?', 'Welche zwei Kanäle nutzen Sie zusammen?') }}</h2>
                    <p class="mt-4 muted">{{ $t('Her ikilinin kendi kurulum sırası ve dikkat edilecek yerleri var.', 'Each pair has its own setup order and its own things to watch.', 'Jede Kombination hat ihre eigene Reihenfolge und ihre eigenen Besonderheiten.') }}</p>
                </div>
                @include('site.partials.ilgili', ['links' => $pairLinks, 'class' => 'grid content-start gap-x-10 gap-y-4 sm:grid-cols-2 lg:col-span-8', 'bag' => 'fk-link'])
            </div>
        </section>
    @endif

    {{-- ═══════════════════════════════════ KARGO VE FATURA --}}
    <section class="section" aria-labelledby="kargo-h2">
        <div class="wrap grid items-center gap-10 lg:grid-cols-12 lg:gap-14">
            <div class="lg:col-span-5">
                <h2 id="kargo-h2" class="heading-2">{{ $t('Satıştan sonrası da aynı panelde', 'After the sale, still the same panel', 'Nach dem Verkauf geht es im selben Panel weiter') }}</h2>
                <p class="lead mt-4">{{ $t('Kendi kargo sözleşmen ve kendi e-fatura hesabınla çalışırsın.', 'You keep your own shipping contract and your own e-invoice account.', 'Sie behalten Ihren eigenen Versandvertrag und Ihr eigenes Konto für E-Rechnungen.') }}</p>
                <ul class="mt-7 grid gap-4">
                    @foreach ($firms as $firm)
                        @php([$code, $name, $note] = $firm)
                        <li class="flex items-center gap-4">
                            @include('site.partials.channel-icon', ['ch' => ['code' => $code, 'name' => $name, 'icon' => \App\Domain\Channels\Support\ChannelLogo::icon($code)], 'size' => 'lg'])
                            <span><span class="fk-card__name">{{ $name }}</span><span class="fk-card__does">{{ $note }}@if ($firm[3] ?? null) <a href="{{ $firm[3][0] }}" class="fk-link">{{ $firm[3][1] }}</a>@endif</span></span>
                        </li>
                    @endforeach
                </ul>
                <p class="mt-6 text-sm muted">{{ $t('Kendi sözleşmenle kargo gönderisi WooCommerce siparişlerinde açılır. Pazaryeri siparişlerinde pazaryerinin kargosu kullanılır.', 'Shipments on your own contract are created for WooCommerce orders. Marketplace orders use the marketplace\'s carrier.', 'Sendungen über Ihren eigenen Vertrag legen Sie für WooCommerce-Bestellungen an. Bei Marktplätzen gilt der Versanddienst des Marktplatzes.') }}</p>
            </div>
            <div class="fk-box fk-blue !pr-0 !pb-0 lg:col-span-7">
                <img src="{{ asset($lang === 'tr' ? 'images/site/fiyat-kanal/siparisler.webp' : 'images/site/ozellik/siparisler-tablo-en.webp') }}" alt="{{ $t('34Pazar panelinde bütün kanalların siparişleri tek listede', 'Orders from every channel in one list in the 34Pazar panel', 'Bestellungen aller Kanäle in einer Liste im 34Pazar-Panel') }}" width="{{ $lang === 'tr' ? 826 : 1184 }}" height="{{ $lang === 'tr' ? 575 : 600 }}" class="fk-screen w-full min-w-[34rem] !rounded-r-none !rounded-bl-none" loading="lazy" decoding="async">
            </div>
        </div>
    </section>

    @include('site.partials.cta')
@endsection
