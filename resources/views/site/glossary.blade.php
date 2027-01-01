{{-- /sozluk: terimler `content/glossary.php`'den, Türkçe alfabe sırasıyla. Her terimin çapası (#sku) kalıcıdır. --}}
@extends('site.layout')

@php
    $sira = new \Collator('tr_TR');
    usort($terms, fn (array $a, array $b): int => $sira->compare($a['term'], $b['term']));
    $harfler = collect($terms)->groupBy(fn (array $x): string => mb_substr($x['term'], 0, 1));
    $sema = [
        '@'.'context' => 'https://schema.org',
        '@'.'type' => 'DefinedTermSet',
        'name' => 'E-ticaret terimleri sözlüğü',
        'url' => $u('glossary'),
        'inLanguage' => 'tr',
        'hasDefinedTerm' => array_map(fn (array $x): array => [
            '@'.'type' => 'DefinedTerm', 'name' => $x['term'], 'description' => $x['text'], 'url' => $u('glossary').'#'.$x['id'],
        ], $terms),
    ];
@endphp

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [['name' => 'Ana sayfa', 'url' => $u('home')], ['name' => 'Araçlar', 'url' => $u('tools')], ['name' => 'E-ticaret sözlüğü', 'url' => $u('glossary')]]])
    <script type="application/ld+json">{!! json_encode($sema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
@endpush

@section('content')
    <section class="bg-tint-blue" aria-labelledby="sozluk-h1">
        <div class="wrap pt-8 pb-12 lg:pt-10 lg:pb-16">
            @include('site.partials.yol', ['yol' => [['Ana sayfa', $u('home')], ['Araçlar', $u('tools')], ['E-ticaret sözlüğü', null]]])
            <h1 id="sozluk-h1" class="oz-baslik oz-baslik--orta mt-8 max-w-[20ch]">Panelde gördüğün terim ne demek?</h1>
            <p class="lead mt-5 max-w-[58ch]">E-ticaret ve pazaryeri terimlerinin kısa karşılıkları. Ayrıntısı olanın yanında kendi sayfasının bağlantısı var.</p>
            <nav class="mt-8" aria-label="Harfler">
                <ul class="flex flex-wrap gap-2">
                    @foreach ($harfler as $harf => $grup)
                        <li><a href="#{{ $grup[0]['id'] }}" class="grid size-11 place-items-center rounded-lg bg-white font-semibold hover:underline">{{ $harf }}</a></li>
                    @endforeach
                </ul>
            </nav>
        </div>
    </section>
    <section class="section" aria-label="Terimler">
        <dl class="wrap divide-y divide-line">
            @foreach ($terms as $terim)
                <div id="{{ $terim['id'] }}" class="grid scroll-mt-28 gap-2 py-7 first:pt-0 lg:grid-cols-12 lg:gap-12">
                    <dt class="heading-3 lg:col-span-4">{{ $terim['term'] }}</dt>
                    <dd class="lg:col-span-8">
                        <p class="max-w-[68ch]">{{ $terim['text'] }}</p>
                        @if ($terim['link'])
                            <p class="mt-2"><a href="{{ $terim['link'][1] }}" class="fk-link">{{ $terim['link'][0] }}</a></p>
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
    </section>
    @include('site.partials.cta')
@endsection
