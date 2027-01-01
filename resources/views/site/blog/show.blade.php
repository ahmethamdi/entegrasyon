{{--
    Tek blog yazısı — /blog/{slug}.

    Gövde `{!! !!}` ile basılır: HTML Markdown ayrıştırıcısından gelir ve
    ham HTML girdisi orada SİLİNİR (Blog::converter, html_input=strip).
    JSON-LD: BlogPosting + BreadcrumbList.
--}}
@extends('site.layout')

@section('canonical', route('site.blog.show', $post->slug))
@if ($post->image)
    @section('og_image', url($post->image))
@endif

@push('jsonld')
    @include('site.partials.seo.article', ['post' => $post])
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => 'Ana sayfa', 'url' => route('home')],
        ['name' => 'Blog', 'url' => route('site.blog')],
        ['name' => $post->title, 'url' => route('site.blog.show', $post->slug)],
    ]])
@endpush

@section('content')
    <article>
        <header class="zemin zemin-mavi">
            <div class="wrap pt-8 pb-12 lg:pt-10 lg:pb-16">
                @include('site.partials.yol', ['yol' => [['Ana sayfa', route('home')], ['Blog', route('site.blog')], [$post->title, null]]])
                <h1 class="oz-baslik oz-baslik--orta mt-8 max-w-[26ch] lg:mt-12">{{ $post->title }}</h1>
                <p class="mt-5">
                    <time datetime="{{ $post->publishedAt->toDateString() }}">{{ $post->publishedAt->locale('tr')->translatedFormat('j F Y') }}</time>
                    @if ($post->updatedAt && $post->updatedAt->gt($post->publishedAt))
                        <span aria-hidden="true">·</span>
                        Güncellendi: <time datetime="{{ $post->updatedAt->toDateString() }}">{{ $post->updatedAt->locale('tr')->translatedFormat('j F Y') }}</time>
                    @endif
                    <span aria-hidden="true">·</span>
                    {{ $post->readingMinutes }} dk okuma
                </p>
            </div>
        </header>

        <div class="wrap grid grid-cols-1 items-start gap-12 py-12 lg:grid-cols-12 lg:gap-16 lg:py-16">
            <div class="lg:col-span-8">
                <div class="prose-site">
                    {!! $post->html !!}
                </div>

                @if ($post->tags !== [])
                    <ul class="mt-12 flex max-w-[68ch] flex-wrap gap-2 border-t border-line pt-6 text-sm" aria-label="Etiketler">
                        @foreach ($post->tags as $tag)
                            <li class="zemin zemin-mavi rounded-md px-3 py-1">{{ $tag }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>

            <aside class="kutu-mavi lg:sticky lg:top-24 lg:col-span-4" aria-labelledby="yazi-cagri">
                <div class="p-6 lg:p-7">
                    <h2 id="yazi-cagri" class="heading-3">Stoğunu tek yerde tut</h2>
                    <p class="acik mt-2">Bir kanalda satılan ürün diğerlerinde de düşsün, siparişler tek listeye gelsin.</p>
                    <p class="mt-5"><a href="{{ route('site.features') }}" class="mavi-bag">Panelin ekranlarını gör</a></p>
                    @include('site.partials.ilgili', ['links' => $relatedPages, 'class' => 'mt-3 grid gap-3'])
                </div>
                <div class="hidden pl-7 lg:block" aria-hidden="true">
                    @include('site.partials.kadraj', ['ad' => 'urunler-tablo', 'class' => 'blog-yan', 'alt' => ''])
                </div>
            </aside>
        </div>
    </article>

    @if ($related !== [])
        <aside class="section zemin zemin-yesil" aria-labelledby="ilgili-yazilar">
            <div class="wrap">
                <h2 id="ilgili-yazilar" class="heading-2">İlgili yazılar</h2>
                <ul class="mt-8 grid gap-5 md:grid-cols-3" role="list">
                    @foreach ($related as $item)
                        <li class="group relative rounded-2xl bg-white p-6">
                            <p class="text-sm muted">
                                <time datetime="{{ $item->publishedAt->toDateString() }}">{{ $item->publishedAt->locale('tr')->translatedFormat('j F Y') }}</time>
                                <span aria-hidden="true">·</span>
                                {{ $item->readingMinutes }} dk
                            </p>
                            <h3 class="heading-3 mt-2">
                                <a class="after:absolute after:inset-0 after:content-[''] group-hover:underline" href="{{ route('site.blog.show', $item->slug) }}">{{ $item->title }}</a>
                            </h3>
                            <p class="mt-2 muted">{{ $item->description }}</p>
                        </li>
                    @endforeach
                </ul>
            </div>
        </aside>
    @endif

    @include('site.partials.cta')
@endsection
