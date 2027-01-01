{{--
    Kanal ikilisi sayfası (Shopify + Trendyol …). Metin `content/pairs.php`,
    ikiliye özgü yazılır; yetenek tablosu `$pair['channels'][i]['works']`'ten
    (sertifikasyon matrisi) gelir, elle yazılmaz. Kanal kapanırsa sayfa 404.
--}}
@extends('site.layout')

@php
    $t = \App\Support\Site\SiteText::picker($lang);
    [$a, $b] = $pair['channels'];
    $ikili = "{$a['name']} + {$b['name']}";
    $olcu = require resource_path('content/panel-shots.php');
    $isler = [
        'inventory' => $t('Stok gönderme', 'Stock updates', 'Bestand senden'),
        'order_import' => $t('Siparişi panele alma', 'Orders in the panel', 'Bestellungen abrufen'),
        'price' => $t('Fiyat gönderme', 'Price updates', 'Preise senden'),
        'publishing' => $t('Yeni ürün gönderme', 'Creating new listings', 'Neue Produkte einstellen'),
        'shipment' => $t('Takip numarası gönderme', 'Sending tracking numbers', 'Sendungsnummer melden'),
    ];
@endphp

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home', 'Startseite'), 'url' => $u('home')],
        ['name' => $t('Entegrasyonlar', 'Integrations', 'Integrationen'), 'url' => $u('channels')],
        ['name' => $ikili, 'url' => url()->current()],
    ]])
    @include('site.partials.seo.faq', ['faqs' => $pair['faqs']])
@endpush

@section('content')
    <section class="oz-giris zemin-mavi" aria-labelledby="ikili-h1">
        <div class="wrap pt-8 lg:pt-10">
            @include('site.partials.yol', ['yol' => [[$t('Ana sayfa', 'Home', 'Startseite'), $u('home')], [$t('Entegrasyonlar', 'Integrations', 'Integrationen'), $u('channels')], [$ikili, null]]])
            <div class="mt-8 flex items-center gap-3 lg:mt-12">
                @foreach ($pair['channels'] as $ch)
                    @include('site.partials.channel-icon', ['ch' => $ch, 'size' => 'lg'])
                @endforeach
                <p class="heading-3 ml-1">{{ $a['name'] }} {{ $t('ve', 'and', 'und') }} {{ $b['name'] }}</p>
            </div>
            <h1 id="ikili-h1" class="oz-baslik oz-baslik--orta mt-6 max-w-[24ch]">{{ $pair['h1'] }}</h1>
            <div class="mt-6 grid gap-6 lg:grid-cols-12 lg:items-end lg:gap-12">
                <p class="lead lg:col-span-7">{{ $pair['lead'] }}</p>
                <div class="flex flex-wrap gap-3 lg:col-span-5 lg:justify-end">
                    <a href="{{ route('register') }}" class="btn btn-primary btn-lg">{{ $t('Ücretsiz dene', 'Try free', 'Kostenlos testen') }}</a>
                    @if ($demoAvailable)
                        <a href="{{ route('demo') }}" class="btn btn-secondary btn-lg" rel="nofollow">{{ $t('Demo paneli gör', 'See the demo panel', 'Demo-Panel ansehen') }}</a>
                    @endif
                </div>
            </div>
            <div class="mt-10 lg:mt-12">
                @include('site.partials.kadraj', ['ad' => $pair['shot'][0], 'm' => $pair['shot'][1], 'eager' => true, 'class' => 'kadraj--altsiz max-h-[20rem] md:max-h-[26rem]', 'alt' => $t("34Pazar panelinden ekran, {$ikili}", "34Pazar panel screen, {$ikili}", "Ansicht aus dem 34Pazar-Panel, {$ikili}")])
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════ KİM NEYİ YAPAR (matristen) --}}
    <section class="section" aria-labelledby="tablo-h2">
        <div class="wrap grid grid-cols-1 gap-8 lg:grid-cols-12 lg:gap-14">
            <div class="lg:col-span-4">
                <h2 id="tablo-h2" class="heading-2">{{ $t('Panelden yapılan işler', 'What you do from the panel', 'Was Sie im Panel erledigen') }}</h2>
                <p class="mt-4 muted">{{ $t('Çizgi olan işi o kanalın kendi panelinden yaparsın.', 'Where there is a dash, you use the channel\'s own seller panel.', 'Bei einem Strich nutzen Sie den Händlerbereich des Kanals.') }}</p>
                @include('site.partials.ilgili', ['links' => array_map(fn ($c) => ['label' => $t("{$c['name']} sayfası", "About {$c['name']}", "Mehr zu {$c['name']}"), 'url' => $u('channel', $c['code'])], $pair['channels']), 'class' => 'mt-6 grid gap-3', 'bag' => 'fk-link'])
            </div>
            <div class="lg:col-span-8">
                <table class="fk-cmp" role="table" style="--fk-cols: 2; --fk-col: 9rem">
                    <caption class="sr-only">{{ $ikili }}: {{ $t('panelden yapılan işler', 'tasks done from the panel', 'Aufgaben im Panel') }}</caption>
                    <thead role="rowgroup">
                        <tr role="row">
                            <td class="fk-cmp__corner" role="cell"></td>
                            @foreach ($pair['channels'] as $ch)<th scope="col" role="columnheader">{{ $ch['name'] }}</th>@endforeach
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @foreach ($isler as $is => $etiket)
                            <tr role="row">
                                <th scope="row"><span class="font-semibold">{{ $etiket }}</span></th>
                                @foreach ($pair['channels'] as $ch)
                                    <td role="cell" data-is="{{ $ch['code'] }}:{{ $is }}">
                                        @if ($ch['works'][$is] ?? false)
                                            <span class="fk-tick" aria-hidden="true"></span><span class="sr-only">{{ $t('Panelden', 'In the panel', 'Im Panel') }}</span>
                                        @else
                                            <span class="fk-none" aria-hidden="true"></span><span class="sr-only">{{ $t('Kanalın kendi panelinden', 'In the channel\'s own panel', 'Im Händlerbereich des Kanals') }}</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════ BU İKİLİYE ÖZGÜ KONULAR --}}
    <section class="pb-16 lg:pb-24" aria-label="{{ $t('Birlikte nasıl çalışırlar', 'How they work together', 'So arbeiten beide zusammen') }}">
        <div class="wrap grid gap-14 lg:gap-16">
            @foreach ($pair['parts'] as [$title, $body, $ad])
                @php $ters = $loop->odd; $dar = $ad && ($olcu[$ad][0] ?? 0) < 500; @endphp
                <div class="grid grid-cols-1 items-center gap-8 lg:grid-cols-12 lg:gap-14">
                    <div class="{{ $ad ? 'lg:col-span-5' : 'renkli-kutu kutu-ic lg:col-span-12' }} {{ $ad && $ters ? 'lg:order-2' : '' }}">
                        <h2 class="heading-2">{{ $title }}</h2>
                        <p class="mt-4 max-w-[68ch] text-lg muted">{{ $body }}</p>
                    </div>
                    @if ($ad)
                        <div class="sahne {{ $dar ? 'sahne--dar' : ($ters ? 'sahne--alt' : 'sahne--sag') }} zemin-mavi lg:col-span-7">
                            @include('site.partials.kadraj', ['ad' => $ad, 'class' => $dar ? '' : 'max-h-[26rem]', 'alt' => $t('Panelden ekran: ', 'Panel screen: ', 'Ansicht aus dem Panel: ').$title])
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    </section>

    {{-- ═══════════════════════════════════ KURULUM + SINIRLAR --}}
    <section class="section bg-soft" aria-labelledby="kurulum-h2">
        <div class="wrap grid grid-cols-1 gap-12 lg:grid-cols-12 lg:gap-16">
            <div class="lg:col-span-7">
                <h2 id="kurulum-h2" class="heading-2">{{ $t('Kurulum sırası', 'Setup in order', 'Einrichtung der Reihe nach') }}</h2>
                <ol class="fk-steps mt-8">
                    @foreach ($pair['steps'] as [$title, $body])
                        <li><h3 class="heading-3">{{ $title }}</h3><p class="mt-2 muted">{{ $body }}</p></li>
                    @endforeach
                </ol>
                @if ($guideLink)
                    <p class="mt-8"><a href="{{ route('site.help.channel', $guideLink->slug) }}" class="fk-link">{{ $guideLink->title }}</a></p>
                @endif
            </div>
            <div class="self-start rounded-2xl bg-white p-6 lg:col-span-5 lg:p-8">
                <h2 class="heading-3">{{ $t('Başlamadan bil', 'Good to know before you start', 'Vorab gut zu wissen') }}</h2>
                <ul class="mt-4 grid divide-y divide-line">
                    @foreach ($pair['limits'] as $item)<li class="py-4 last:pb-0">{{ $item }}</li>@endforeach
                </ul>
            </div>
        </div>
    </section>

    <section class="section" aria-labelledby="ikili-sss">
        <div class="wrap grid gap-8 lg:grid-cols-12 lg:gap-14">
            <div class="lg:col-span-4">
                <h2 id="ikili-sss" class="heading-2">{{ $t('Sık sorulanlar', 'Common questions', 'Häufige Fragen') }}</h2>
                @include('site.partials.ilgili', ['links' => $otherPairs, 'class' => 'mt-6 grid gap-3', 'bag' => 'fk-link'])
            </div>
            <div class="fk-faq lg:col-span-8">@include('site.partials.faq', ['faqs' => $pair['faqs'], 'openFirst' => true])</div>
        </div>
    </section>

    @include('site.partials.cta')
@endsection
