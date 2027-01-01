{{--
    Tanıtım sitesi ana şablonu — SÖZLEŞME (tasarım değişir, bölümler değişmez):
      `$seo` (title, description) denetleyiciden gelir: `App\Support\Site\Seo`,
                               metinler resources/content/seo.php. Görünümde yazılmaz.
      @section('canonical')    isteğe bağlı; yoksa geçerli adres
      @section('og_image')     isteğe bağlı mutlak URL (yazının kendi görseli);
                               yoksa dilin 1200x630 paylaşım görseli
      @push('jsonld')          bir veya daha çok <script type="application/ld+json">
      @section('content')      sayfa gövdesi

    Panelin CSS/JS'i (app.css, app.js, Vue) burada YÜKLENMEZ: tanıtım
    sayfası yalnız kendi küçük dosyalarını indirir, ilk boyama hızlı olur.

    DİL (TR · EN · DE): `$lang` denetleyiciden gelir; üst menü, alt bilgi,
    og:locale ve hreflang ondan yazılır. hreflang `$alternates`'ten
    (`SiteUrl`), görünümde elle yazılmaz: iki yönlü ve eksiksiz kalsın.
--}}
@php
    $siteText = \App\Support\Site\SiteText::picker($lang);
    $canonical = trim($__env->yieldContent('canonical')) ?: url()->current();
    $ogImage = trim($__env->yieldContent('og_image'));
    $isArticle = ($post ?? null) instanceof \App\Support\Site\BlogPost;
@endphp
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ \App\Support\Site\Seo::fullTitle($seo['title']) }}</title>
    <meta name="description" content="{{ $seo['description'] }}">
    <meta name="google-site-verification" content="ZdqZyhjTplIROutinsk_NYi2f2J5i1VHpybCIQxoHUQ" />
    <link rel="canonical" href="{{ $canonical }}">
    @if (count($alternates) > 1)
        @foreach ($alternates as $code => $url)
            <link rel="alternate" hreflang="{{ $code }}" href="{{ $url }}">
        @endforeach
        <link rel="alternate" hreflang="x-default" href="{{ $alternates['tr'] ?? $alternates['en'] }}">
    @endif
    <meta property="og:type" content="{{ $isArticle ? 'article' : 'website' }}">
    @if ($isArticle)
        <meta property="article:published_time" content="{{ $post->publishedAt->toAtomString() }}">
        <meta property="article:modified_time" content="{{ $post->modifiedAt()->toAtomString() }}">
    @endif
    <meta property="og:locale" content="{{ \App\Support\Site\SiteText::OG_LOCALES[$lang] }}">
    @foreach (array_diff_key($alternates, [$lang => true]) as $code => $url)
        <meta property="og:locale:alternate" content="{{ \App\Support\Site\SiteText::OG_LOCALES[$code] }}">
    @endforeach
    <meta property="og:site_name" content="34Pazar">
    <meta property="og:title" content="{{ $seo['title'] }}">
    <meta property="og:description" content="{{ $seo['description'] }}">
    <meta property="og:url" content="{{ $canonical }}">
    @if ($ogImage !== '')
        <meta property="og:image" content="{{ $ogImage }}">
    @else
        <meta property="og:image" content="{{ asset("images/site/og/34pazar-{$lang}.png") }}">
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
        <meta property="og:image:alt" content="{{ $siteText('34Pazar panelinde bütün kanalların sipariş listesi', 'Orders from every channel in the 34Pazar panel', 'Bestellungen aller Kanäle im 34Pazar-Panel') }}">
    @endif
    <meta name="twitter:card" content="summary_large_image">
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32.png">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <meta name="theme-color" content="#17457A">
    {{-- Kurum bilgisi her sayfada; sayfaya özel JSON-LD ardından gelir. --}}
    @include('site.partials.seo.organization')
    @stack('jsonld')
    @vite(['resources/css/site.css', 'resources/js/site.js'])
    {{-- Yalnız o sayfanın dosyaları (hesaplama araçları). --}}
    @stack('varliklar')
</head>
<body>
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-[60] focus:bg-ink focus:px-4 focus:py-3 focus:font-semibold focus:text-white">
        {{ $siteText('İçeriğe geç', 'Skip to content', 'Zum Inhalt springen') }}
    </a>
    @push('dil-secici')
        @include('site.partials.dil-secici', ['class' => 'dil--ust'])
    @endpush
    @push('dil-secici-alt')
        @include('site.partials.dil-secici', ['class' => 'dil--alt'])
    @endpush
    @include('site.partials.header')
    <main id="main">
        @yield('content')
    </main>
    @include('site.partials.footer')
</body>
</html>
