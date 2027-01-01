{{--
    /yardim — "nasıl yapılır" yazıları ($articles, resources/content/help) ve
    kanal bağlama rehberleri (S12). Liste `$guides`'tan: yalnız
    açık ve panelden bağlanma tanımı olan kanallar (SiteController::hasGuide).
--}}
@extends('site.layout')

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => 'Ana sayfa', 'url' => route('home')],
        ['name' => 'Yardım', 'url' => route('site.help')],
    ]])
@endpush

@section('content')
    <section class="bg-tint-blue" aria-labelledby="yardim-h1">
        <div class="wrap pt-12 pb-12 lg:pt-16 lg:pb-14">
            <h1 id="yardim-h1" class="h-page max-w-[24ch]">Yardım ve kanal rehberleri</h1>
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
        <ul class="fk-cards mt-6" style="--fk-min: 16rem">
            @foreach ($guides as $guide)
                <li>
                    <a href="{{ route('site.help.channel', $guide['code']) }}" class="fk-card border border-line">
                        @include('site.partials.channel-icon', ['ch' => $guide, 'size' => 'lg'])
                        <span class="min-w-0"><span class="fk-card__name">{{ $guide['name'] }}</span><span class="fk-card__does">Bağlama rehberi</span></span>
                    </a>
                </li>
            @endforeach
        </ul>
    </section>

    <section class="wrap pb-12 lg:pb-16" aria-labelledby="yardim-araclar">
        <h2 id="yardim-araclar" class="heading-2">Hesaplama araçları ve sözlük</h2>
        @include('site.partials.ilgili', ['links' => array_map(fn ($m) => ['label' => $m[0], 'url' => $m[1]], \App\Support\Site\Landing::menu('tr')), 'bag' => 'fk-link'])
    </section>

    @include('site.partials.cta')
@endsection
