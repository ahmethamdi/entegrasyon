{{--
    /cozumler/{slug} — İŞ SORUNUNA göre çözüm sayfası (6 Kas 2026 · site sprint 1).
    Metin `resources/content/problems.php`, kadrajlar `content/page-shots.php`.

    Kalıp: sorun → bugün / 34Pazar ile → nasıl çalışır (gerçek ekran) → kanal
    tablosu → çağrı. Tablo sertifikasyon matrisinden (`$proofRows`,
    `$proofServices` — SiteController::proofRows, SiteProof); elle durum yazılmaz.
--}}
@extends('site.layout')

@php
    $t = \App\Support\Site\SiteText::picker($lang);
    $capLabels = [
        'inventory' => $t('Stok', 'Stock', 'Bestand'),
        'order_import' => $t('Sipariş alma', 'Order import', 'Bestellungen abrufen'),
        'shipment' => $t('Kargo bildirimi', 'Shipment tracking', 'Versandmeldung'),
        'product_import' => $t('Ürün içe aktarma', 'Product import', 'Produkte importieren'),
        'publishing' => $t('Ürün gönderme', 'Publishing', 'Veröffentlichen'),
        'price' => $t('Fiyat', 'Price', 'Preis'),
    ];
    $caps = $problem['proof']['capabilities'];
    $g = (require resource_path('content/page-shots.php'))[$problem['slug']] ?? ['zemin' => 'mavi', 'giris' => ['urunler', 'urunler-tablo'], 'adimlar' => []];
    $olcu = require resource_path('content/panel-shots.php');
    // Kadrajın boyuna göre sahne: dar kart ortada, orta boy alttan, geniş ekran yandan taşar.
    $sahne = fn (string $ad, string $genis): string => match (true) {
        ($olcu[$ad][0] ?? 0) < 500 => 'sahne--dar',
        ($olcu[$ad][0] ?? 0) < 720 => 'sahne--alt',
        default => $genis,
    };
    $ikinci = $g['zemin'] === 'mavi' ? 'yesil' : 'mavi';
    $feature = $problem['feature'] ? collect($solutionMenu)->firstWhere('slug', $problem['feature']) : null;
@endphp

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home', 'Startseite'), 'url' => $u('home')],
        ['name' => $t('Çözümler', 'Solutions', 'Lösungen'), 'url' => $u('features')],
        ['name' => $problem['title'], 'url' => url()->current()],
    ]])
@endpush

@section('content')
    {{-- ═══════════════════════════════════ SORUN --}}
    <section class="oz-giris zemin-{{ $g['zemin'] }}" aria-labelledby="sorun-h1">
        <div class="wrap pt-8 lg:pt-10">
            @include('site.partials.yol', ['yol' => [[$t('Ana sayfa', 'Home', 'Startseite'), $u('home')], [$t('Çözümler', 'Solutions', 'Lösungen'), $u('features')], [$problem['title'], null]]])
            <h1 id="sorun-h1" class="oz-baslik mt-8 max-w-[17ch] lg:mt-12">{{ $problem['h1'] }}</h1>
            <div class="mt-6 grid gap-6 lg:grid-cols-12 lg:items-end lg:gap-12">
                <p class="lead lg:col-span-7">{{ $problem['lead'] }}</p>
                <div class="flex flex-wrap gap-3 lg:col-span-5 lg:justify-end">
                    <a href="{{ route('register') }}" class="btn btn-primary btn-lg">{{ $t('Ücretsiz dene', 'Try free', 'Kostenlos testen') }}</a>
                    @if ($demoAvailable)
                        <a href="{{ route('demo') }}" class="btn btn-secondary btn-lg" rel="nofollow">{{ $t('Demo paneli gör', 'See the demo panel', 'Demo-Panel ansehen') }}</a>
                    @endif
                </div>
            </div>
            <div class="mt-10 lg:mt-12">
                @include('site.partials.kadraj', ['ad' => $g['giris'][0], 'm' => $g['giris'][1], 'eager' => true, 'class' => 'kadraj--altsiz max-h-[23rem] md:max-h-[29rem]', 'alt' => $problem['shot_alt']])
            </div>
        </div>
    </section>

    @include('site.partials.guven-satiri')

    {{-- ═══════════════════════════════════ BUGÜN / 34PAZAR İLE --}}
    <section class="section" aria-labelledby="cozum-h2">
        <div class="wrap">
            <h2 id="cozum-h2" class="heading-2">{{ $t('Ne değişir?', 'What changes?', 'Was ändert sich?') }}</h2>
            <div class="mt-8 grid gap-5 lg:grid-cols-12">
                <div class="renkli-kutu kutu-ic zemin-{{ $ikinci }} lg:col-span-5">
                    <h3 class="heading-3">{{ $t('Bugün', 'Today', 'Heute') }}</h3>
                    <ul class="mt-5 grid">
                        @foreach ($problem['problems'] as $item)
                            <li class="py-4 first:pt-0 last:pb-0 {{ $loop->first ? '' : 'border-t border-ink/15' }}">{{ $item }}</li>
                        @endforeach
                    </ul>
                </div>
                <div class="kutu-mavi kutu-ic lg:col-span-7">
                    <h3 class="heading-3">{{ $t('34Pazar ile', 'With 34Pazar', 'Mit 34Pazar') }}</h3>
                    <ul class="onay-liste mt-5 gap-4 text-lg leading-snug">
                        @foreach ($problem['solution'] as $item)
                            <li>{{ $item }}</li>
                        @endforeach
                    </ul>
                    @if ($feature)
                        <p class="mt-7"><a href="{{ $feature['url'] }}" class="mavi-bag">{{ $t('Özellik ayrıntısı:', 'Feature details:', 'Mehr zur Funktion:') }} {{ $feature['label'] }}</a></p>
                    @endif
                </div>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════ NASIL ÇALIŞIR: sırayla sağ / sol --}}
    <section class="pb-16 lg:pb-24" aria-labelledby="nasil-h2">
        <div class="wrap">
            <h2 id="nasil-h2" class="heading-2">{{ $t('Nasıl çalışır?', 'How it works', 'So funktioniert es') }}</h2>
            <ol class="mt-8 grid gap-14 lg:mt-10 lg:gap-16">
                @foreach ($problem['how'] as $i => [$title, $body])
                    @php $ad = $g['adimlar'][$i] ?? null; $ters = $i % 2 === 1; @endphp
                    <li class="grid items-center gap-8 lg:grid-cols-12 lg:gap-14">
                        <div class="lg:col-span-4 {{ $ters ? 'lg:order-2' : '' }}">
                            <span class="adim-no" aria-hidden="true">{{ $i + 1 }}</span>
                            <h3 class="heading-2 mt-3">{{ $title }}</h3>
                            <p class="mt-3 text-lg muted">{{ $body }}</p>
                        </div>
                        @if ($ad)
                            <div class="sahne {{ $sahne($ad, $ters ? 'sahne--alt' : 'sahne--sag') }} zemin-{{ $ters ? $ikinci : $g['zemin'] }} lg:col-span-8">
                                @include('site.partials.kadraj', ['ad' => $ad, 'class' => ($olcu[$ad][0] ?? 0) < 500 ? '' : 'max-h-[30rem]', 'alt' => $t('Panelden ekran: ', 'Panel screen: ', 'Ansicht aus dem Panel: ').$title])
                            </div>
                        @endif
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    {{-- ═══════════════════════════════════ KANAL TABLOSU (matristen) --}}
    <section class="section zemin zemin-{{ $ikinci }}" aria-labelledby="kanit-h2">
        <div class="wrap">
            <div class="grid gap-4 lg:grid-cols-12 lg:items-end lg:gap-12">
                <h2 id="kanit-h2" class="heading-2 lg:col-span-5">{{ $t('Hangi kanalda neler yapılır?', 'What works on which channel?', 'Was funktioniert auf welchem Kanal?') }}</h2>
                <p class="lg:col-span-7">{{ $t('"Destekleniyor" yazan işi 34Pazar panelinden yaparsın. "Kanalın panelinde" yazan işi kanalın kendi satıcı panelinden sürdürürsün.', 'Supported tasks are done from the 34Pazar panel. For the others you keep using the channel\'s own seller panel.', 'Was unterstützt wird, erledigen Sie im 34Pazar-Panel. Für alles andere nutzen Sie weiterhin den Händlerbereich des Kanals.') }}</p>
            </div>

            @if (count($proofRows))
                <div class="mt-8 overflow-x-auto rounded-2xl">
                    <table class="kanal-tablo">
                        <caption class="sr-only">{{ $t('Kanallara göre yapılabilen işler', 'What is supported per channel', 'Unterstützte Aufgaben je Kanal') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ $t('Kanal', 'Channel', 'Kanal') }}</th>
                                @foreach ($caps as $cap)
                                    <th scope="col">{{ $capLabels[$cap] ?? $cap }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($proofRows as $row)
                                @continue(! $row['available'])
                                @php $kanal = collect($channels)->firstWhere('code', $row['code']); @endphp
                                <tr>
                                    <th scope="row">
                                        <a href="{{ $u('channel', $row['code']) }}" class="flex items-center gap-3 hover:underline">
                                            @if ($kanal)<span class="hidden sm:inline-flex">@include('site.partials.channel-icon', ['ch' => $kanal, 'size' => 'sm'])</span>@endif
                                            {{ $row['name'] }}
                                        </a>
                                    </th>
                                    @foreach ($caps as $cap)
                                        @php $s = $row['cells'][$cap]; @endphp
                                        <td data-status="{{ $s->value }}"><span class="{{ $s->works() ? 'tablo-var' : 'muted text-sm' }}">{{ $s->publicLabel($lang) }}</span></td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if (count($proofServices))
                <h3 class="heading-3 mt-10">{{ $t('Kargo firmaları', 'Carriers', 'Versanddienste') }}</h3>
                <ul class="mt-4 grid gap-3 sm:grid-cols-2">
                    @foreach ($proofServices as $service)
                        <li class="rounded-2xl bg-white p-5" data-status="{{ $service['status']->value }}">
                            <p class="heading-3">{{ $service['name'] }}</p>
                            <p class="mt-1 {{ $service['status']->works() ? 'tablo-var' : 'muted' }}">{{ $service['status']->publicLabel($lang) }}</p>
                            <p class="mt-1 text-sm muted">{{ $service['status']->publicNote($lang) }}</p>
                        </li>
                    @endforeach
                </ul>
            @endif

            {{-- Diğer iş sorunları ve (yalnız Türkçe) bu konudaki yazılar. --}}
            @include('site.partials.ilgili', ['links' => [...array_filter($problemMenu, fn ($m) => $m['slug'] !== $problem['slug']), ...$relatedArticles], 'class' => 'mt-10 flex flex-wrap gap-x-8 gap-y-3'])
        </div>
    </section>

    @include('site.partials.cta')
@endsection
