{{--
    Araç sayfasının ortak çatısı: giriş → araç → nasıl hesaplanır → sorular.
    Metinler `resources/content/tools.php`; aracı `@section('arac')`, açıklamayı
    `@section('aciklama')` doldurur. Açıklama SUNUCUDA basılır: JavaScript
    kapalıyken de okunur. Araç tarayıcıda çalışır, hiçbir şey göndermez; bu
    yüzden <form> yoktur, Enter tuşu sayfayı yenilemez.
--}}
@extends('site.layout')

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => 'Ana sayfa', 'url' => $u('home')],
        ['name' => 'Araçlar', 'url' => $u('tools')],
        ['name' => $tool['menu'], 'url' => $tool['url']],
    ]])
    @include('site.partials.seo.faq', ['faqs' => $tool['faqs']])
@endpush
@push('varliklar')
    @vite(['resources/css/araclar.css', 'resources/js/araclar.js'])
@endpush

@section('content')
    <section class="bg-tint-blue" aria-labelledby="arac-h1">
        <div class="wrap pt-8 pb-12 lg:pt-10 lg:pb-16">
            @include('site.partials.yol', ['yol' => [['Ana sayfa', $u('home')], ['Araçlar', $u('tools')], [$tool['menu'], null]]])
            <h1 id="arac-h1" class="oz-baslik oz-baslik--orta mt-8 max-w-[22ch]">{{ $tool['h1'] }}</h1>
            <p class="lead mt-5 max-w-[60ch]">{{ $tool['lead'] }}</p>
            <div class="arac mt-10">@yield('arac')</div>
            <noscript><p class="notice mt-5">Hesap tarayıcıda JavaScript ile yapılır. Açmadan devam edeceksen aşağıdaki formülle elle hesaplayabilirsin.</p></noscript>
        </div>
    </section>

    <section class="section" aria-label="Açıklama">
        <div class="wrap grid grid-cols-1 items-start gap-12 lg:grid-cols-12 lg:gap-16">
            <div class="prose-site lg:col-span-8">@yield('aciklama')</div>
            <aside class="renkli-kutu kutu-ic lg:col-span-4" aria-labelledby="arac-yan">
                <h2 id="arac-yan" class="heading-3">Diğer araçlar</h2>
                <ul class="mt-5 grid gap-4">
                    @foreach ($otherTools as $diger)
                        <li><a href="{{ $diger['url'] }}" class="mavi-bag">{{ $diger['menu'] }}</a><span class="muted block text-sm">{{ $diger['hint'] }}</span></li>
                    @endforeach
                    <li><a href="{{ $u('glossary') }}" class="mavi-bag">E-ticaret sözlüğü</a><span class="muted block text-sm">Bu sayfadaki terimler ve diğerleri</span></li>
                </ul>
            </aside>
        </div>
    </section>

    <section class="section bg-soft" aria-labelledby="arac-sss">
        <div class="wrap grid gap-8 lg:grid-cols-12 lg:gap-14">
            <h2 id="arac-sss" class="heading-2 lg:col-span-4">Sık sorulanlar</h2>
            <div class="lg:col-span-8">@include('site.partials.faq', ['faqs' => $tool['faqs'], 'openFirst' => true])</div>
        </div>
    </section>

    @include('site.partials.cta')
@endsection
