{{--
    /hizmetler — 34Devs'in 34Pazar çevresinde verdiği hizmetler (6 Kas 2026 ·
    site sprint 1). İçerik `resources/content/services.php`.

    FİYAT YOK: her hizmetin "Teklif al"ı iletişim formunu konu = Hizmet
    teklifi ve hizmet ön seçili açar. Müşteri sayısı, süre, "X mağaza
    kurduk" gibi ölçülmemiş rakam yazılmaz.
--}}
@extends('site.layout')

@php
    $t = \App\Support\Site\SiteText::picker($lang);
    $ilkSlug = array_key_first($services);
    $ilk = $services[$ilkSlug];
    $zeminler = ['mavi', 'yesil', 'kirmizi', 'mavi'];
@endphp

@section('title', $t('Hizmetler: kurulum, veri taşıma, Shopify ve özel entegrasyon', 'Services: setup, data migration, Shopify and custom integration', 'Leistungen: Einrichtung, Datenübernahme, Shopify und Anbindungen'))
@section('description', $t('34Devs ekibinden 34Pazar kurulumu ve veri taşıma, Shopify mağaza kurulumu, WooCommerce, ERP/depo/tedarikçi entegrasyonu ve eğitim. Fiyat kapsamına göre teklifle.', 'From the 34Devs team: 34Pazar setup and data migration, Shopify and WooCommerce stores, ERP, warehouse and supplier integrations, and training. Priced by quote.', 'Vom Team von 34Devs: Einrichtung von 34Pazar, Datenübernahme, Shops mit Shopify und WooCommerce, Anbindung von ERP, Lager und Lieferanten, Schulung. Preis nach Angebot.'))

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home', 'Startseite'), 'url' => $u('home')],
        ['name' => $t('Hizmetler', 'Services', 'Leistungen'), 'url' => $u('services')],
    ]])
@endpush

@section('content')
    <section class="oz-giris zemin-yesil" aria-labelledby="hizmet-h1">
        <div class="wrap grid gap-10 pt-12 lg:grid-cols-12 lg:gap-12 lg:pt-16">
            <div class="lg:col-span-6 lg:pb-20">
                <h1 id="hizmet-h1" class="oz-baslik">{{ $t('Paneli kurmayı bize bırak.', 'Leave the setup to us.', 'Die Einrichtung übernehmen wir.') }}</h1>
                <p class="lead mt-5 max-w-[50ch]">{{ $t('34Pazar\'ı geliştiren 34Devs bir Shopify Partner ajansıdır. Kurulumu, veri taşımayı, mağaza açılışını ve özel entegrasyonu seninle birlikte yaparız. Fiyat, kapsama göre yazılı teklifle belirlenir.', '34Devs, the team behind 34Pazar, is a Shopify Partner agency. We handle setup, data migration, store launches and custom integrations together with you. You get a written quote based on the scope.', '34Devs, das Team hinter 34Pazar, ist eine Shopify-Partner-Agentur. Einrichtung, Datenübernahme, Shop-Start und individuelle Anbindungen erledigen wir gemeinsam mit Ihnen. Den Preis nennen wir je nach Umfang in einem schriftlichen Angebot.') }}</p>
                <div class="mt-8 flex flex-wrap gap-3">
                    <a href="{{ $u('contact', null, ['konu' => 'teklif']) }}#form" class="btn btn-primary btn-lg">{{ $t('Teklif al', 'Get a quote', 'Angebot anfragen') }}</a>
                    <a href="{{ $u('contact', null, ['konu' => 'gorusme']) }}#form" class="btn btn-secondary btn-lg">{{ $t('Görüşme planla', 'Book a call', 'Gespräch vereinbaren') }}</a>
                </div>
            </div>
            <div class="oz-giris__ekran lg:col-span-6">
                @include('site.partials.kadraj', ['ad' => 'kanal', 'eager' => true, 'alt' => $t('Kanallar ekranı: bağlı mağazalar ve gönderim izinleri', 'Channels screen: connected stores and sending permissions', 'Kanalansicht: verbundene Shops und Senderechte')])
            </div>
        </div>
    </section>

    {{-- Fiyat sayfasındaki sözle aynı: ilk kanal + ilk ürün aktarımı. --}}
    <section class="section" aria-labelledby="ucretsiz-h2">
        <div class="wrap grid gap-5 lg:grid-cols-12 lg:items-baseline lg:gap-12">
            <h2 id="ucretsiz-h2" class="heading-2 mavi-yazi lg:col-span-5">{{ $t('Ücretli pakette ilk adım ücretsiz', 'The first step is free on paid plans', 'Der erste Schritt ist in bezahlten Tarifen kostenlos') }}</h2>
            <p class="text-lg muted lg:col-span-7">{{ $t('Ücretli paketlerde ilk kanalı bağlamayı ve ilk ürün aktarımını seninle birlikte, ücretsiz yaparız', 'On paid plans we connect your first channel and run your first product import with you, free of charge', 'In kostenpflichtigen Tarifen verbinden wir Ihren ersten Kanal und übernehmen den ersten Produktimport gemeinsam mit Ihnen, ohne Aufpreis') }} (<a href="{{ $u('pricing') }}" class="mavi-bag">{{ $t('fiyatlar', 'pricing', 'Preise') }}</a>). {{ $t('Aşağıdaki hizmetler bunun ötesindeki işler içindir.', 'The services below are for everything beyond that.', 'Die folgenden Leistungen gehen darüber hinaus.') }}</p>
        </div>

        <div class="wrap mt-10 lg:mt-14">
            <article id="{{ \App\Support\Site\Services::slug($ilkSlug, $lang) }}" class="kutu-mavi oz-capa grid lg:grid-cols-12" aria-labelledby="h-{{ $ilkSlug }}">
                <div class="kutu-ic lg:col-span-6">
                    <h2 id="h-{{ $ilkSlug }}" class="heading-2">{{ $ilk['title'] }}</h2>
                    <p class="acik mt-4">{{ $ilk['summary'] }}</p>
                    <ul class="onay-liste mt-6">
                        @foreach ($ilk['items'] as $item)
                            <li>{{ $item }}</li>
                        @endforeach
                    </ul>
                    <p class="mt-8 flex flex-wrap items-center gap-x-6 gap-y-3">
                        <a href="{{ \App\Support\Site\Services::offerUrl($ilkSlug, $lang) }}" class="btn btn-light">{{ $t('Teklif al', 'Get a quote', 'Angebot anfragen') }}<span class="sr-only">: {{ $ilk['title'] }}</span></a>
                        @if ($ilk['detail'])
                            <a href="{{ $u('service', $ilkSlug) }}" class="mavi-bag">{{ $t('Adım adım nasıl ilerliyor?', 'How it works, step by step', 'So läuft es Schritt für Schritt ab') }}</a>
                        @endif
                    </p>
                </div>
                <div class="self-end overflow-hidden px-5 sm:px-8 lg:col-span-6 lg:px-0 lg:pt-14">
                    <div class="lg:w-[130%]">
                        @include('site.partials.kadraj', ['ad' => 'urunler-tablo', 'class' => 'kadraj--altsiz', 'alt' => $t('Ürün listesi: taşınan ürünler, stok kodları ve kanallar', 'Product list: migrated products, SKUs and channels', 'Produktliste: übernommene Produkte, Artikelnummern und Kanäle')])
                    </div>
                </div>
            </article>

            <div class="mt-5 grid gap-5 md:grid-cols-2">
                @foreach (array_slice($services, 1, null, true) as $slug => $service)
                    <article id="{{ \App\Support\Site\Services::slug($slug, $lang) }}" class="renkli-kutu kutu-ic zemin-{{ $zeminler[$loop->index % 4] }} oz-capa flex flex-col" aria-labelledby="h-{{ $slug }}">
                        <h2 id="h-{{ $slug }}" class="heading-2">{{ $service['title'] }}</h2>
                        <p class="mt-3">{{ $service['summary'] }}</p>
                        <ul class="onay-liste mt-6 mb-8">
                            @foreach ($service['items'] as $item)
                                <li>{{ $item }}</li>
                            @endforeach
                        </ul>
                        <p class="mt-auto flex flex-wrap items-center gap-x-6 gap-y-3">
                            <a href="{{ \App\Support\Site\Services::offerUrl($slug, $lang) }}" class="btn btn-secondary">{{ $t('Teklif al', 'Get a quote', 'Angebot anfragen') }}<span class="sr-only">: {{ $service['title'] }}</span></a>
                            @if ($service['detail'])
                                <a href="{{ $u('service', $slug) }}" class="mavi-bag">{{ $t('Ayrıntılar', 'Details', 'Details') }}</a>
                            @endif
                        </p>
                    </article>
                @endforeach
            </div>
        </div>
    </section>

    @include('site.partials.cta', [
        'ctaTitle' => $t('İhtiyacını yaz, kapsamı birlikte çıkaralım.', 'Tell us what you need.', 'Schreiben Sie uns, was Sie brauchen.'),
        'ctaText' => $t('Kanallarını ve ürün sayını yaz; kapsamı ve fiyatı yazılı teklifle gönderelim.', 'Send us your channels and number of products. You get scope and price in a written quote.', 'Nennen Sie uns Ihre Kanäle und die Zahl Ihrer Produkte. Umfang und Preis erhalten Sie als schriftliches Angebot.'),
    ])
@endsection
