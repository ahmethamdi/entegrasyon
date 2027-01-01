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
    $t = \App\Support\Site\SiteText::picker($lang ?? 'tr');
    $available = array_values(array_filter($channels, fn ($c) => $c['available']));
    $names = array_column($available, 'name');
    $and = $t('ve', 'and');
    $list = count($names) > 1 ? implode(', ', array_slice($names, 0, -1))." {$and} ".end($names) : implode('', $names);
    $description = $list
        ? $t("{$list} entegrasyonu: stok, fiyat, sipariş ve ürün tek panelden.", "{$list}: stock, prices, orders and products from one panel.")
        : $t('Pazaryeri ve e-ticaret entegrasyonları: stok, fiyat, sipariş ve ürün tek panelden.', 'Marketplace and online store integrations: stock, prices, orders and products from one panel.');

    // Üst menüyle aynı ayrım (partials/header).
    $turkey = ['trendyol', 'hepsiburada', 'n11', 'pazarama', 'ciceksepeti', 'idefix'];
    $order = fn (array $c): int => (($i = array_search($c['code'], $turkey, true)) === false ? 99 : $i);
    $local = collect($available)->filter(fn ($c) => in_array($c['code'], $turkey, true))->sortBy($order)->values()->all();
    $abroad = collect($available)->filter(fn ($c) => $c['marketplace'] && ! in_array($c['code'], $turkey, true))->values()->all();
    $stores = collect($available)->filter(fn ($c) => ! $c['marketplace'] && ! ($c['erp'] ?? false))->values()->all();
    $erps = collect($available)->filter(fn ($c) => $c['erp'] ?? false)->values()->all();

    $groups = array_values(array_filter([
        $local ? ['tr', 'fk-red', $t('Türkiye pazaryerleri', 'Marketplaces in Turkey'), $t('Bir pazaryerinde satılan ürünün stoğu ötekilerde de düşer.', 'A sale on one marketplace lowers stock on the others.'), $local] : null,
        $stores ? ['magaza', 'fk-green', $t('Mağaza altyapıları', 'Online stores'), $t('Kendi siten pazaryerleriyle aynı stoktan satar.', 'Your own store sells from the same stock as the marketplaces.'), $stores] : null,
        $abroad ? ['yurtdisi', 'fk-blue', $t('Yurtdışı pazaryerleri', 'International marketplaces'), $t('Aynı katalogla yurt dışına açıl; fiyat güncel kurla çevrilir.', 'Sell abroad from the same catalogue; prices are converted at the current rate.'), $abroad] : null,
        $erps ? ['erp', 'border border-line', $t('ERP ve stok yazılımı', 'ERP and stock software'), $t('Stoğunu zaten bir programda tutuyorsan oradan okunur.', 'If you already keep stock in an ERP, it is read from there.'), $erps] : null,
    ]));

    $caps = [
        'inventory' => $t('Stok', 'Stock'),
        'price' => $t('Fiyat', 'Price'),
        'order_import' => $t('Sipariş', 'Orders'),
        'publishing' => $t('Ürün', 'Listings'),
        'shipment' => $t('Kargo', 'Tracking'),
    ];

    $carrierNames = ['yurtici' => 'Yurtiçi Kargo', 'aras' => 'Aras Kargo', 'hepsijet' => 'HepsiJet', 'mng' => 'MNG Kargo'];
    $firms = [];
    foreach (\App\Domain\Shipping\Support\Carriers::offered() as $code) {
        if (isset($carrierNames[$code])) {
            $firms[] = [$code, $carrierNames[$code], $t('Kargo gönderisi ve etiket', 'Shipments and labels')];
        }
    }
    $firms[] = ['nilvera', 'Nilvera', $t('E-fatura ve e-arşiv', 'E-invoices and e-archive')];
    if (\App\Domain\Invoicing\Providers\Parasut\ParasutApp::configured()) {
        $firms[] = ['parasut', 'Paraşüt', $t('E-fatura ve e-arşiv', 'E-invoices and e-archive')];
    }
@endphp

{{-- Başlıktaki adlar da veritabanından: kapanan kanal başlıkta kalmasın. --}}
@section('title', $names ? $t('Entegrasyonlar', 'Integrations').': '.implode(', ', array_slice($names, 0, 3)).(count($names) > 3 ? ' '.$t('ve diğerleri', 'and more') : '') : $t('Entegrasyonlar', 'Integrations'))
@section('description', \Illuminate\Support\Str::limit($description, 157))

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home'), 'url' => route('home')],
        ['name' => $t('Entegrasyonlar', 'Integrations'), 'url' => route('site.channels')],
    ]])
@endpush

@section('content')
    <section class="wrap pt-4 lg:pt-6" aria-labelledby="kanal-h1">
        <div class="fk-box fk-trust grid items-center gap-10 lg:grid-cols-12 lg:!p-14">
            <div class="lg:col-span-6">
                <h1 id="kanal-h1" class="h-hero max-w-[14ch]">{{ $t('Bir panel, bütün satış kanalların.', 'One panel, all your sales channels.') }}</h1>
                <p class="mt-5 max-w-[46ch] text-lg">{{ $t('Pazaryerlerini ve kendi mağazanı bağla. Stok, fiyat ve siparişler tek yerden yürür.', 'Connect your marketplaces and your own store. Stock, prices and orders run from one place.') }}</p>
                <div class="mt-7 flex flex-wrap gap-3">
                    <a href="{{ $isLoggedIn ? url('/panel') : route('register') }}" class="btn btn-light btn-lg !text-ink">{{ $isLoggedIn ? $t('Panele git', 'Open panel') : $t('Ücretsiz dene', 'Try free') }}</a>
                    <a href="{{ route('site.pricing') }}" class="btn btn-ghost-light btn-lg">{{ $t('Paketleri gör', 'See plans') }}</a>
                </div>
            </div>
            @if (count($available))
                <ul class="fk-wall lg:col-span-6">
                    @foreach ([...$local, ...$stores, ...$abroad, ...$erps] as $ch)
                        <li><a href="{{ route('site.channel', $ch['code']) }}" aria-label="{{ $ch['name'] }}">@include('site.partials.channel-icon', ['ch' => $ch, 'size' => 'lg'])</a></li>
                    @endforeach
                </ul>
            @endif
        </div>
        <ul class="fk-checks mt-6 font-semibold md:grid-cols-3 lg:px-4">
            <li>{{ $t('Kanalların kendi API\'leriyle bağlanır', 'Connects through each channel\'s own API') }}</li>
            <li>{{ $t('Anahtarların şifreli saklanır', 'Your keys are stored encrypted') }}</li>
            <li>{{ $t('Bütün kanallar her pakette açık', 'Every channel is open on every plan') }}</li>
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
                    @include('site.partials.channel-list', ['channels' => $items, 'min' => $loop->first ? '19rem' : '17rem', 'lang' => $lang ?? 'tr'])
                </div>
            </section>
        @endforeach
    </div>

    {{-- ═══════════════════════════════════ HANGİ KANALDA NE --}}
    @if (count($available))
        <section class="section bg-soft" aria-labelledby="tablo-h2">
            <div class="wrap">
                <div class="flex flex-wrap items-end justify-between gap-x-12 gap-y-4">
                    <h2 id="tablo-h2" class="heading-2 max-w-[20ch]">{{ $t('Hangi kanalda ne yönetilir?', 'What can you manage where?') }}</h2>
                    <p class="max-w-[44ch] muted">{{ $t('İşaretli işler 34Pazar panelinden yapılır. Çizgi olanı kanalın kendi panelinden yaparsın.', 'Ticked tasks are done in the 34Pazar panel. Where there is a dash, you use the channel\'s own panel.') }}</p>
                </div>
                <div class="mt-8 rounded-2xl bg-white px-4 pb-3 sm:px-6">
                    <table class="fk-cmp" role="table" style="--fk-cols: {{ count($caps) }}; --fk-col: 7.5rem">
                        <caption class="sr-only">{{ $t('Kanal başına panelden yönetilebilen işler', 'Tasks you can manage from the panel, per channel') }}</caption>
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
                                        <a href="{{ route('site.channel', $ch['code']) }}" class="flex items-center gap-3 font-semibold hover:underline">
                                            @include('site.partials.channel-icon', ['ch' => $ch, 'size' => 'md']){{ $ch['name'] }}
                                        </a>
                                    </th>
                                    @foreach ($caps as $key => $label)
                                        <td role="cell">
                                            @if ($ch['works'][$key] ?? false)
                                                <span class="fk-tick" aria-hidden="true"></span><span class="sr-only">{{ $t('34Pazar panelinden', 'In the 34Pazar panel') }}</span>
                                            @else
                                                <span class="fk-none" aria-hidden="true"></span><span class="sr-only">{{ $t('Kanalın kendi panelinden', 'In the channel\'s own panel') }}</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-6 text-lg">{{ $t('Sattığın kanal listede yok mu?', 'Is your channel missing?') }}
                    <a href="{{ route('site.contact') }}" class="fk-link">{{ $t('Hangisi olduğunu bize yaz', 'Tell us which one') }}</a></p>
            </div>
        </section>
    @endif

    {{-- ═══════════════════════════════════ KARGO VE FATURA --}}
    <section class="section" aria-labelledby="kargo-h2">
        <div class="wrap grid items-center gap-10 lg:grid-cols-12 lg:gap-14">
            <div class="lg:col-span-5">
                <h2 id="kargo-h2" class="heading-2">{{ $t('Satıştan sonrası da aynı panelde', 'After the sale, still the same panel') }}</h2>
                <p class="lead mt-4">{{ $t('Kendi kargo sözleşmen ve kendi e-fatura hesabınla çalışırsın.', 'You keep your own shipping contract and your own e-invoice account.') }}</p>
                <ul class="mt-7 grid gap-4">
                    @foreach ($firms as [$code, $name, $note])
                        <li class="flex items-center gap-4">
                            @include('site.partials.channel-icon', ['ch' => ['code' => $code, 'name' => $name, 'icon' => \App\Domain\Channels\Support\ChannelLogo::icon($code)], 'size' => 'lg'])
                            <span><span class="fk-card__name">{{ $name }}</span><span class="fk-card__does">{{ $note }}</span></span>
                        </li>
                    @endforeach
                </ul>
                <p class="mt-6 text-sm muted">{{ $t('Kendi sözleşmenle kargo gönderisi WooCommerce siparişlerinde açılır. Pazaryeri siparişlerinde pazaryerinin kargosu kullanılır.', 'Shipments on your own contract are created for WooCommerce orders. Marketplace orders use the marketplace\'s carrier.') }}</p>
            </div>
            <div class="fk-box fk-blue !pr-0 !pb-0 lg:col-span-7">
                <img src="{{ asset('images/site/fiyat-kanal/siparisler.webp') }}" alt="{{ $t('34Pazar panelinde bütün kanalların siparişleri tek listede', 'Orders from every channel in one list in the 34Pazar panel') }}" width="826" height="575" class="fk-screen w-full min-w-[34rem] !rounded-r-none !rounded-bl-none" loading="lazy" decoding="async">
            </div>
        </div>
    </section>

    @include('site.partials.cta', ['lang' => $lang ?? 'tr'])
@endsection
