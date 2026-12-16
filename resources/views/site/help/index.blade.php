{{--
    /yardim — "nasıl yapılır" yazıları ($articles, resources/content/help) ve
    kanal bağlama rehberleri (S12). Liste `$guides`'tan: yalnız
    açık ve panelden bağlanma tanımı olan kanallar (SiteController::hasGuide).
--}}
@extends('site.layout')

@section('title', 'Yardım: kanal bağlama rehberleri')
@section('description', 'Her kanalı 34Pazar\'a bağlamak için gereken bilgiler ve nereden alınacakları. Panelde istenen alanların aynısı, adım adım.')

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => 'Ana sayfa', 'url' => route('home')],
        ['name' => 'Yardım', 'url' => route('site.help')],
    ]])
@endpush

@section('content')
    <section class="border-b border-line bg-soft" aria-labelledby="yardim-h1">
        <div class="wrap pt-12 pb-12 lg:pt-16 lg:pb-14">
            <p class="eyebrow">Yardım</p>
            <h1 id="yardim-h1" class="h-page mt-3 max-w-[24ch]">Yardım ve kanal rehberleri</h1>
            <p class="lead mt-5 max-w-[56ch]">
                Her kanal için panelin senden istediği bilgiler ve onları kanalın kendi panelinde nerede bulacağın. Bağlanırken takılırsan <a href="{{ route('site.contact') }}" class="link">bize yaz</a>.
            </p>
        </div>
    </section>

    @if ($articles !== [])
        <section class="wrap pt-12 lg:pt-16" aria-labelledby="nasil-yapilir">
            <h2 id="nasil-yapilir" class="heading-2">Nasıl yapılır</h2>
            <ul class="mt-6 grid gap-4 md:grid-cols-3" role="list">
                @foreach ($articles as $article)
                    <li class="card card-link relative">
                        <h3 class="heading-3">
                            <a class="after:absolute after:inset-0 after:content-[''] hover:text-brand-700" href="{{ route('site.help.channel', $article->slug) }}">{{ $article->title }}</a>
                        </h3>
                        <p class="mt-2 muted">{{ $article->description }}</p>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="wrap py-12 lg:py-16" aria-labelledby="kanal-rehberleri">
        <h2 id="kanal-rehberleri" class="heading-2">Kanal bağlama rehberleri</h2>
        <ul class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($guides as $guide)
                <li>
                    <a href="{{ route('site.help.channel', $guide['code']) }}" class="card flex h-full items-center justify-between gap-4 hover:border-ink">
                        <span class="flex items-center gap-3">
                            @include('site.partials.channel-icon', ['ch' => $guide, 'size' => 'sm'])
                            <span class="font-semibold text-ink">{{ $guide['name'] }}</span>
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
    </section>

    @include('site.partials.cta')
@endsection
