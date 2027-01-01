{{--
    Organization JSON-LD — 34Pazar, 34Devs'in ürünü.

    Adres, telefon ve e-posta BİLEREK yok (kullanıcı kararı): yalnız künye
    ve iletişim sayfasında durur, arama motoruna işaretlenmez.

    Ana sayfalarda ayrıca WebSite yazılır; ikisi `@id` ile bağlanır. Site içi
    arama olmadığı için SearchAction eklenmez.

    Kullanım: @include('site.partials.seo.organization') — parametresiz.
--}}
@php
    $organization = [
        '@context' => 'https://schema.org',
        '@type' => 'Organization',
        '@id' => url('/').'#organization',
        'name' => config('site.brand'),
        'url' => url('/'),
        'logo' => asset('images/34pazar-logo.png'),
        'parentOrganization' => [
            '@type' => 'Organization',
            'name' => '34Devs',
            'url' => config('site.parent_url'),
        ],
    ];
    $website = [
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        '@id' => url('/').'#website',
        'name' => config('site.brand'),
        'url' => url('/'),
        'inLanguage' => \App\Support\Site\SiteText::LANGS,
        'publisher' => ['@id' => url('/').'#organization'],
    ];
@endphp
<script type="application/ld+json">{!! json_encode($organization, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
@if (($sitePage ?? null) === 'home')
<script type="application/ld+json">{!! json_encode($website, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
@endif
