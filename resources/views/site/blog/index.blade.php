{{--
    Blog listesi — /blog. Yazılar App\Support\Site\Blog'dan, en yeni önce.
    Tarih Türkçe biçimde ("21 Eylül 2026"); makine için <time datetime>.
--}}
@extends('site.layout')

@php
    // Kapak: panelin gerçek ekranı, renkli zeminde (uydurma görsel yok).
    $kapaklar = ['urunler-tablo', 'siparisler-tablo', 'kanal', 'kontrol'];
    $zeminler = ['mavi', 'yesil', 'kirmizi', 'mavi'];
@endphp

@section('title', 'Blog: çok kanallı satış ve stok yönetimi')
@section('description', 'Pazaryeri entegrasyonu, stok senkronizasyonu, fazla satış ve stok kodu düzeni üzerine pratik yazılar. Birden çok kanalda satan satıcılar için.')

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => 'Ana sayfa', 'url' => route('home')],
        ['name' => 'Blog', 'url' => route('site.blog')],
    ]])
@endpush

@section('content')
    <section class="zemin zemin-mavi" aria-labelledby="blog-h1">
        <div class="wrap grid gap-5 pt-12 pb-12 lg:grid-cols-12 lg:items-end lg:gap-12 lg:pt-16 lg:pb-16">
            <h1 id="blog-h1" class="oz-baslik lg:col-span-7">Çok kanallı satış üzerine yazılar</h1>
            <p class="lead lg:col-span-5">Stok, sipariş ve pazaryeri entegrasyonu hakkında işine yarayacak rehberler.</p>
        </div>
    </section>

    <section class="section" aria-label="Yazılar">
        <div class="wrap">
            @if ($posts === [])
                <p class="muted">Henüz yayımlanmış yazı yok.</p>
            @else
                <ol class="grid grid-cols-1 gap-x-6 gap-y-12 md:grid-cols-2 lg:grid-cols-3" role="list">
                    @foreach ($posts as $post)
                        @php $one = $loop->first; @endphp
                        <li class="{{ $one ? 'md:col-span-2 lg:col-span-3' : '' }}">
                            <article class="group relative {{ $one ? 'grid grid-cols-1 items-center gap-8 lg:grid-cols-12 lg:gap-12' : '' }}">
                                <div class="sahne sahne--alt sahne--sag {{ $one ? 'h-72 lg:col-span-7 lg:h-[26rem]' : 'h-60' }} zemin-{{ $zeminler[$loop->index % 4] }}" aria-hidden="true">
                                    @include('site.partials.kadraj', ['ad' => $kapaklar[$loop->index % 4], 'eager' => $one, 'class' => 'blog-kapak', 'alt' => ''])
                                </div>
                                <div class="{{ $one ? 'lg:col-span-5' : 'mt-5' }}">
                                    <p class="text-sm muted">
                                        <time datetime="{{ $post->publishedAt->toDateString() }}">{{ $post->publishedAt->locale('tr')->translatedFormat('j F Y') }}</time>
                                        <span aria-hidden="true">·</span>
                                        {{ $post->readingMinutes }} dk okuma
                                    </p>
                                    <h2 class="{{ $one ? 'heading-2' : 'heading-3' }} mt-2">
                                        {{-- Bağlantı bütün kartı kaplar (after:inset-0); başlık tek bağlantı olarak okunur. --}}
                                        <a class="after:absolute after:inset-0 after:content-[''] group-hover:underline" href="{{ route('site.blog.show', $post->slug) }}">{{ $post->title }}</a>
                                    </h2>
                                    <p class="mt-3 muted">{{ $post->description }}</p>
                                </div>
                            </article>
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>
    </section>

    @include('site.partials.cta')
@endsection
