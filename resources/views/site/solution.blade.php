{{--
    Çözüm sayfası — TR (/cozumler/{slug}) ve EN (/en/solutions/{slug}).
    Metin `resources/content/solutions.php`, kadrajlar ve zemin rengi
    `resources/content/page-shots.php`; kanal listesi adaptör yeteneğinden
    (`Solutions::channels`) ve matristen (`SiteProof`): çalışmayan kanal
    listelenmez. E-fatura sayfasında Nilvera'nın düzeyi kanıt kaydından.
--}}
@extends('site.layout')

@php
    $en = $lang === 'en';
    $t = \App\Support\Site\SiteText::picker($lang ?? 'tr');
    $faqs = $copy['faqs'];
    $tasarim = require resource_path('content/page-shots.php');
    $g = $tasarim[$solution['slug']] ?? ['zemin' => 'mavi', 'duzen' => 'genis', 'giris' => ['urunler', 'urunler-tablo'], 'adimlar' => []];
    $olcu = require resource_path('content/panel-shots.php');
    // Kadrajın boyuna göre sahne: dar kart ortada, orta boy alttan, geniş ekran yandan taşar.
    $sahne = fn (string $ad, string $genis): string => match (true) {
        ($olcu[$ad][0] ?? 0) < 500 => 'sahne--dar',
        ($olcu[$ad][0] ?? 0) < 720 => 'sahne--alt',
        default => $genis,
    };
    $zeminler = ['mavi' => ['yesil', 'mavi', 'yesil'], 'yesil' => ['mavi', 'yesil', 'mavi'], 'kirmizi' => ['mavi', 'kirmizi', 'mavi']][$g['zemin']];

    $proofSource = app(\App\Support\Site\SiteProof::class);
    $ruleCapability = [
        'SupportsInventory' => \App\Domain\Channels\Certification\ChannelCapability::INVENTORY,
        'SupportsOrders' => \App\Domain\Channels\Certification\ChannelCapability::ORDER_IMPORT,
        'SupportsPricing' => \App\Domain\Channels\Certification\ChannelCapability::PRICE,
        'SupportsFulfillment' => \App\Domain\Channels\Certification\ChannelCapability::SHIPMENT,
    ][is_string($solution['channels'] ?? null) ? $solution['channels'] : ''] ?? null;
    $kanallar = collect($solutionChannels)
        ->filter(fn ($ch) => $ruleCapability === null || $proofSource->cell($ch['code'], $ruleCapability)->works())
        ->values();

    $invoiceStatus = $solution['slug'] === 'e-fatura' ? $proofSource->service('Nilvera e-fatura') : null;
    $tonEn = fn ($s) => match ($s->publicTone()) { 'live' => 'Supported', default => 'In channel panel' };

    // Menüde bu çözümden sonra gelen üçü görselli, kalanı düz bağlantı.
    $sira = collect($solutionMenu)->values();
    $yer = (int) $sira->search(fn ($m) => $m['slug'] === $solution['slug']);
    $digerleri = $sira->slice($yer + 1)->concat($sira->slice(0, $yer))->values();
@endphp

@section('lang', $lang)
@section('og_locale', $en ? 'en_US' : 'tr_TR')
@section('title', $copy['title'])
@section('description', \Illuminate\Support\Str::limit($copy['description'], 157))
@section('og_image', asset($solution['shot']))

@push('jsonld')
    <link rel="alternate" hreflang="tr" href="{{ $alternate['tr'] }}">
    <link rel="alternate" hreflang="en" href="{{ $alternate['en'] }}">
    <link rel="alternate" hreflang="x-default" href="{{ $alternate['tr'] }}">
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home'), 'url' => route('home')],
        ['name' => $t('Özellikler', 'Features'), 'url' => route('site.features')],
        ['name' => $copy['menu'], 'url' => url()->current()],
    ]])
    @include('site.partials.seo.faq', ['faqs' => $faqs])
@endpush

@section('content')
    {{-- ═══════════════════════════════════════ GİRİŞ: iki düzen --}}
    <section class="oz-giris zemin-{{ $g['zemin'] }}" aria-labelledby="cozum-h1">
        <div class="wrap pt-8 lg:pt-10">
            @include('site.partials.yol', ['yol' => [[$t('Ana sayfa', 'Home'), route('home')], [$t('Özellikler', 'Features'), route('site.features')], [$copy['menu'], null]]])
            <div class="grid lg:grid-cols-12 {{ $g['duzen'] === 'genis' ? 'gap-x-12 gap-y-6 pt-8 lg:pt-12' : 'gap-10 pt-8 lg:gap-12 lg:pt-12' }}">
                <div class="{{ $g['duzen'] === 'genis' ? 'lg:col-span-7' : 'lg:col-span-5 lg:pb-20' }}">
                    <h1 id="cozum-h1" class="oz-baslik oz-baslik--orta">{{ $copy['h1'] }}</h1>
                    @if ($g['duzen'] !== 'genis')
                        <p class="lead mt-5">{{ $copy['lead'] }}</p>
                    @endif
                    @if ($invoiceStatus && $invoiceStatus !== \App\Domain\Channels\Certification\CertificationStatus::PRODUCTION_VERIFIED)
                        <p class="mt-5 flex flex-wrap items-center gap-2 font-semibold">{{ $t('Nilvera bağlantısı:', 'Nilvera connection:') }} <span class="badge badge--{{ $invoiceStatus->publicTone() }}" data-status="{{ $invoiceStatus->value }}">{{ $en ? $tonEn($invoiceStatus) : $invoiceStatus->publicLabel() }}</span></p>
                    @endif
                    @if ($g['duzen'] !== 'genis')
                        <div class="mt-8 flex flex-wrap gap-3">
                            <a href="{{ route('register') }}" class="btn btn-primary btn-lg">{{ $t('Ücretsiz dene', 'Try free') }}</a>
                            <a href="{{ route('site.pricing') }}" class="btn btn-secondary btn-lg">{{ $t('Fiyatlar', 'Pricing') }}</a>
                        </div>
                    @endif
                </div>
                @if ($g['duzen'] === 'genis')
                    <div class="lg:col-span-5">
                        <p class="lead">{{ $copy['lead'] }}</p>
                        <div class="mt-6 flex flex-wrap gap-3">
                            <a href="{{ route('register') }}" class="btn btn-primary btn-lg">{{ $t('Ücretsiz dene', 'Try free') }}</a>
                            <a href="{{ route('site.pricing') }}" class="btn btn-secondary btn-lg">{{ $t('Fiyatlar', 'Pricing') }}</a>
                        </div>
                    </div>
                    <div class="mt-6 lg:col-span-12 lg:mt-8">
                        @include('site.partials.kadraj', ['ad' => $g['giris'][0], 'm' => $g['giris'][1], 'eager' => true, 'class' => 'kadraj--altsiz max-h-[23rem] md:max-h-[29rem]', 'alt' => $t('34Pazar paneli: ', '34Pazar panel: ').$copy['menu']])
                    </div>
                @else
                    <div class="oz-giris__ekran relative lg:col-span-7">
                        @include('site.partials.kadraj', ['ad' => $g['giris'][0], 'm' => $g['giris'][1], 'eager' => true, 'alt' => $t('34Pazar paneli: ', '34Pazar panel: ').$copy['menu']])
                        @isset($g['ek'])
                            <div class="oz-giris__ek">
                                @include('site.partials.kadraj', ['ad' => $g['ek'], 'alt' => ''])
                            </div>
                        @endisset
                    </div>
                @endif
            </div>
        </div>
    </section>

    @include('site.partials.guven-satiri')

    {{-- ═══════════════════════════════════════ SORUNLAR: dolu mavi kutu --}}
    <section class="section" aria-labelledby="sorun-h2">
        <div class="wrap">
            <div class="kutu-mavi kutu-ic grid gap-8 lg:grid-cols-12 lg:gap-12">
                <h2 id="sorun-h2" class="heading-2 lg:col-span-4">{{ $t('Hangi dertleri bitirir?', 'The problems it takes off your desk') }}</h2>
                <ul class="grid lg:col-span-8">
                    @foreach ($copy['problems'] as $problem)
                        <li class="py-5 text-lg leading-snug first:pt-0 last:pb-0 {{ $loop->first ? '' : 'border-t border-white/25' }}">{{ $problem }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ ADIMLAR: ilki geniş, sonraki ikisi yan yana --}}
    <section class="pb-16 lg:pb-24" aria-labelledby="nasil-h2">
        <div class="wrap">
            <h2 id="nasil-h2" class="heading-2">{{ $t('Nasıl çalışır?', 'How it works') }}</h2>
            <ol class="mt-8 grid gap-x-6 gap-y-12 lg:mt-10 lg:grid-cols-12 lg:gap-y-16">
                @foreach ($copy['how'] as $i => [$title, $body])
                    @php $ad = $g['adimlar'][$i] ?? null; @endphp
                    @if ($i === 0)
                        <li class="grid items-center gap-8 lg:col-span-12 lg:grid-cols-12 lg:gap-12">
                            <div class="lg:col-span-4">
                                <span class="adim-no" aria-hidden="true">{{ $i + 1 }}</span>
                                <h3 class="heading-2 mt-3">{{ $title }}</h3>
                                <p class="mt-3 text-lg muted">{{ $body }}</p>
                            </div>
                            @if ($ad)
                                <div class="sahne {{ $sahne($ad, 'sahne--sag') }} zemin-{{ $zeminler[0] }} lg:col-span-8">
                                    @include('site.partials.kadraj', ['ad' => $ad, 'class' => ($olcu[$ad][0] ?? 0) < 500 ? '' : 'max-h-[30rem]', 'alt' => $t('Panelden ekran: ', 'Panel screen: ').$title])
                                </div>
                            @endif
                        </li>
                    @else
                        <li class="flex flex-col lg:col-span-6">
                            @if ($ad)
                                <div class="sahne {{ $sahne($ad, 'sahne--alt sahne--genis') }} zemin-{{ $zeminler[$i] ?? 'mavi' }} adim-sahne mb-6">
                                    @include('site.partials.kadraj', ['ad' => $ad, 'alt' => $t('Panelden ekran: ', 'Panel screen: ').$title])
                                </div>
                            @endif
                            <div class="flex items-start gap-4">
                                <span class="adim-no" aria-hidden="true">{{ $i + 1 }}</span>
                                <div>
                                    <h3 class="heading-3">{{ $title }}</h3>
                                    <p class="mt-2 muted">{{ $body }}</p>
                                </div>
                            </div>
                        </li>
                    @endif
                @endforeach
            </ol>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ KANALLAR: renkli zemin, gerçek logolar --}}
    @if ($kanallar->isNotEmpty())
        <section class="section zemin zemin-{{ $zeminler[0] }}" aria-labelledby="kanal-h2">
            <div class="wrap grid gap-8 lg:grid-cols-12 lg:gap-12">
                <div class="lg:col-span-4">
                    <h2 id="kanal-h2" class="heading-2">{{ $t('Hangi kanallarda?', 'Which channels?') }}</h2>
                    <p class="mt-4">{{ $t('Bu özelliği aşağıdaki kanallarda 34Pazar panelinden kullanırsın. Bağlantı, kanalın resmî API\'si üzerinden kurulur.', 'You can use this feature from the 34Pazar panel on these channels. Connections use the channel\'s official API.') }}</p>
                </div>
                <ul class="grid grid-cols-2 content-start gap-3 sm:grid-cols-3 lg:col-span-8">
                    @foreach ($kanallar as $ch)
                        <li><a href="{{ route('site.channel', $ch['code']) }}" class="kanal-kutu">@include('site.partials.channel-icon', ['ch' => $ch, 'size' => 'sm'])<span>{{ $ch['name'] }}</span></a></li>
                    @endforeach
                </ul>
            </div>
        </section>
    @endif

    {{-- ═══════════════════════════════════════ SSS + güven kutusu --}}
    <section class="section" aria-labelledby="sss-h2">
        <div class="wrap grid items-start gap-10 lg:grid-cols-12 lg:gap-16">
            <div class="lg:col-span-7">
                <h2 id="sss-h2" class="heading-2">{{ $t('Sık sorulanlar', 'Frequently asked questions') }}</h2>
                <div class="mt-6">
                    @include('site.partials.faq', ['faqs' => $faqs, 'openFirst' => true])
                </div>
            </div>
            <aside class="renkli-kutu zemin-{{ $g['zemin'] }} lg:col-span-5" aria-labelledby="kontrol-h2">
                <h2 id="kontrol-h2" class="heading-3">{{ $t('Kontrol sende kalır', 'You stay in control') }}</h2>
                <ul class="onay-liste mt-5">
                    <li>{{ $t('Yeni bağlantıda stok, fiyat ve ürün gönderimi kapalı başlar; izni sen açarsın', 'Sending stock, prices and products starts switched off on a new connection; you turn it on') }}</li>
                    <li>{{ $t('Kanal anahtarların şifreli saklanır, panelde bir daha gösterilmez', 'Channel keys are stored encrypted and never shown again') }}</li>
                    <li>{{ str_replace(':gun', (string) config('site.refund_days'), $t('Ücretli pakette ilk ödemeden sonraki :gun gün içinde ücret iadesi isteyebilirsin', 'On paid plans you can ask for a refund within :gun days of your first payment')) }}</li>
                </ul>
                <p class="mt-6 flex flex-wrap gap-x-6 gap-y-2">
                    <a href="{{ route('site.security') }}" class="mavi-bag">{{ $t('Güvenlik', 'Security') }}</a>
                    <a href="{{ route('site.contact') }}" class="mavi-bag">{{ $t('Bize yaz', 'Contact us') }}</a>
                    <a href="{{ $en ? $alternate['tr'] : $alternate['en'] }}" hreflang="{{ $en ? 'tr' : 'en' }}" lang="{{ $en ? 'tr' : 'en' }}" class="mavi-bag">{{ $en ? 'Türkçe' : 'English' }}</a>
                </p>
            </aside>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ DİĞER ÇÖZÜMLER --}}
    <section class="pb-16 lg:pb-24" aria-labelledby="diger-h2">
        <div class="wrap">
            <h2 id="diger-h2" class="heading-2">{{ $t('Bununla birlikte kullanılanlar', 'Works well with') }}</h2>
            <ul class="mt-8 grid grid-cols-1 gap-5 md:grid-cols-3">
                @foreach ($digerleri->take(3) as $item)
                    @php $k = $tasarim[$item['slug']] ?? $g; @endphp
                    <li>
                        <a href="{{ $item['url'] }}" class="gorsel-kart zemin-{{ $zeminler[$loop->index] }}">
                            <span class="block p-5 pb-0 lg:p-6 lg:pb-0">
                                <h3 class="heading-3">{{ $item['label'] }}</h3>
                                <span class="mt-1 block text-[0.9375rem]">{{ $item['hint'] }}</span>
                            </span>
                            <span class="gorsel-kart__resim mt-auto block" aria-hidden="true">
                                @include('site.partials.kadraj', ['ad' => $k['giris'][0], 'm' => $k['giris'][0].'-yok', 'alt' => ''])
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
            <ul class="mt-6 flex flex-wrap gap-x-8 gap-y-3">
                @foreach ($digerleri->slice(3) as $item)
                    <li><a href="{{ $item['url'] }}" class="mavi-bag">{{ $item['label'] }}</a></li>
                @endforeach
            </ul>
        </div>
    </section>

    @include('site.partials.cta')
@endsection
