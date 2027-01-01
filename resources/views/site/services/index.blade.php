{{--
    /hizmetler — 34Devs'in 34Pazar çevresinde verdiği hizmetler (6 Kas 2026 ·
    site sprint 1). İçerik `resources/content/services.php`.

    FİYAT YOK: her hizmetin "Teklif al"ı iletişim formunu konu = Hizmet
    teklifi ve hizmet ön seçili açar. Müşteri sayısı, süre, "X mağaza
    kurduk" gibi ölçülmemiş rakam yazılmaz.
--}}
@extends('site.layout')

@php
    $ilkSlug = array_key_first($services);
    $ilk = $services[$ilkSlug];
    $zeminler = ['mavi', 'yesil', 'kirmizi', 'mavi'];
@endphp

@section('title', 'Hizmetler: kurulum, veri taşıma, Shopify ve özel entegrasyon')
@section('description', '34Devs ekibinden 34Pazar kurulumu ve veri taşıma, Shopify mağaza kurulumu, WooCommerce, ERP/depo/tedarikçi entegrasyonu ve eğitim. Fiyat kapsamına göre teklifle.')

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => 'Ana sayfa', 'url' => route('home')],
        ['name' => 'Hizmetler', 'url' => route('site.services')],
    ]])
@endpush

@section('content')
    <section class="oz-giris zemin-yesil" aria-labelledby="hizmet-h1">
        <div class="wrap grid gap-10 pt-12 lg:grid-cols-12 lg:gap-12 lg:pt-16">
            <div class="lg:col-span-6 lg:pb-20">
                <h1 id="hizmet-h1" class="oz-baslik">Paneli kurmayı bize bırak.</h1>
                <p class="lead mt-5 max-w-[50ch]">34Pazar'ı geliştiren 34Devs bir Shopify Partner ajansıdır. Kurulumu, veri taşımayı, mağaza açılışını ve özel entegrasyonu seninle birlikte yaparız. Fiyat, kapsama göre yazılı teklifle belirlenir.</p>
                <div class="mt-8 flex flex-wrap gap-3">
                    <a href="{{ route('site.contact', ['konu' => 'teklif']) }}#form" class="btn btn-primary btn-lg">Teklif al</a>
                    <a href="{{ route('site.contact', ['konu' => 'gorusme']) }}#form" class="btn btn-secondary btn-lg">Görüşme planla</a>
                </div>
            </div>
            <div class="oz-giris__ekran lg:col-span-6">
                @include('site.partials.kadraj', ['ad' => 'kanal', 'eager' => true, 'alt' => 'Kanallar ekranı: bağlı mağazalar ve gönderim izinleri'])
            </div>
        </div>
    </section>

    {{-- Fiyat sayfasındaki sözle aynı: ilk kanal + ilk ürün aktarımı. --}}
    <section class="section" aria-labelledby="ucretsiz-h2">
        <div class="wrap grid gap-5 lg:grid-cols-12 lg:items-baseline lg:gap-12">
            <h2 id="ucretsiz-h2" class="heading-2 mavi-yazi lg:col-span-5">Ücretli pakette ilk adım ücretsiz</h2>
            <p class="text-lg muted lg:col-span-7">Ücretli paketlerde ilk kanalı bağlamayı ve ilk ürün aktarımını seninle birlikte, ücretsiz yaparız (<a href="{{ route('site.pricing') }}" class="mavi-bag">fiyatlar</a>). Aşağıdaki hizmetler bunun ötesindeki işler içindir.</p>
        </div>

        <div class="wrap mt-10 lg:mt-14">
            <article id="{{ $ilkSlug }}" class="kutu-mavi oz-capa grid lg:grid-cols-12" aria-labelledby="h-{{ $ilkSlug }}">
                <div class="kutu-ic lg:col-span-6">
                    <h2 id="h-{{ $ilkSlug }}" class="heading-2">{{ $ilk['title'] }}</h2>
                    <p class="acik mt-4">{{ $ilk['summary'] }}</p>
                    <ul class="onay-liste mt-6">
                        @foreach ($ilk['items'] as $item)
                            <li>{{ $item }}</li>
                        @endforeach
                    </ul>
                    <p class="mt-8 flex flex-wrap items-center gap-x-6 gap-y-3">
                        <a href="{{ \App\Support\Site\Services::offerUrl($ilkSlug) }}" class="btn btn-light">Teklif al<span class="sr-only">: {{ $ilk['title'] }}</span></a>
                        @if ($ilk['detail'])
                            <a href="{{ route('site.service', $ilkSlug) }}" class="mavi-bag">Adım adım nasıl ilerliyor?</a>
                        @endif
                    </p>
                </div>
                <div class="self-end overflow-hidden px-5 sm:px-8 lg:col-span-6 lg:px-0 lg:pt-14">
                    <div class="lg:w-[130%]">
                        @include('site.partials.kadraj', ['ad' => 'urunler-tablo', 'class' => 'kadraj--altsiz', 'alt' => 'Ürün listesi: taşınan ürünler, stok kodları ve kanallar'])
                    </div>
                </div>
            </article>

            <div class="mt-5 grid gap-5 md:grid-cols-2">
                @foreach (array_slice($services, 1, null, true) as $slug => $service)
                    <article id="{{ $slug }}" class="renkli-kutu kutu-ic zemin-{{ $zeminler[$loop->index % 4] }} oz-capa flex flex-col" aria-labelledby="h-{{ $slug }}">
                        <h2 id="h-{{ $slug }}" class="heading-2">{{ $service['title'] }}</h2>
                        <p class="mt-3">{{ $service['summary'] }}</p>
                        <ul class="onay-liste mt-6 mb-8">
                            @foreach ($service['items'] as $item)
                                <li>{{ $item }}</li>
                            @endforeach
                        </ul>
                        <p class="mt-auto flex flex-wrap items-center gap-x-6 gap-y-3">
                            <a href="{{ \App\Support\Site\Services::offerUrl($slug) }}" class="btn btn-secondary">Teklif al<span class="sr-only">: {{ $service['title'] }}</span></a>
                            @if ($service['detail'])
                                <a href="{{ route('site.service', $slug) }}" class="mavi-bag">Ayrıntılar</a>
                            @endif
                        </p>
                    </article>
                @endforeach
            </div>
        </div>
    </section>

    @include('site.partials.cta', [
        'ctaTitle' => 'İhtiyacını yaz, kapsamı birlikte çıkaralım.',
        'ctaText' => 'Kanallarını ve ürün sayını yaz; kapsamı ve fiyatı yazılı teklifle gönderelim.',
    ])
@endsection
