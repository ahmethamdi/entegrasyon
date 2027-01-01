{{--
    Service JSON-LD: 34Devs'in verdiği hizmetler (/hizmetler ve ayrıntı sayfası).

    Ad ve açıklama sayfada görünen metnin aynısı (`Services`). Fiyat yazılmaz:
    hizmetler kapsama göre teklifle fiyatlanır, uydurma tutar işaretlenmez.

    Kullanım: @include('site.partials.seo.service', ['items' => [['name' => …, 'description' => …, 'url' => …], …]])
--}}
@php
    // '@context' yalnız php bloğunda yazılır: ekrana basma süslüsünün içinde
    // Blade onu @context yönergesi sanıp bozuyor.
    $serviceGraph = ['@context' => 'https://schema.org', '@graph' => array_map(fn (array $item): array => [
        '@type' => 'Service',
        'name' => $item['name'],
        'description' => $item['description'],
        'url' => $item['url'],
        'provider' => ['@type' => 'Organization', 'name' => '34Devs', 'url' => config('site.parent_url')],
    ], $items)];
@endphp
<script type="application/ld+json">{!! json_encode($serviceGraph, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
