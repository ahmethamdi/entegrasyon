{{--
    /hakkimizda — ürünün ve arkasındaki ajansın tanıtımı.

    YALNIZ bilinen gerçekler: 34Devs bir Shopify Partner ajansıdır; 34Pazar'ı
    birden çok kanalda satan müşterileri fazla satış yaşadığı için yaptı.
    Kuruluş yılı, ekip büyüklüğü, müşteri sayısı, ödül YOK. Sayılar kaynaktan:
    kanal sayısı `$channels`, iade süresi `site.refund_days`.

    Adres, şehir, ülke burada YAZILMAZ (kullanıcı kararı, 1 Oca 2027);
    yasal bilgiler yalnız künyede.
--}}
@extends('site.layout')

@php
    $t = \App\Support\Site\SiteText::picker($lang ?? 'tr');
    $acik = array_values(array_filter($channels, fn ($c) => $c['available']));
@endphp

@section('title', $t('Hakkımızda: 34Pazar\'ı 34Devs yapıyor', 'About: 34Pazar is built by 34Devs'))
@section('description', $t('34Pazar, pazaryerlerinde ve kendi sitesinde satan işletmeler için stok, sipariş ve fiyat panelidir. Shopify Partner ajansı 34Devs\'in ürünüdür.', '34Pazar is the stock, order and pricing panel for businesses selling on marketplaces and their own store. A product of 34Devs, a Shopify Partner agency.'))

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home'), 'url' => route('home')],
        ['name' => $t('Hakkımızda', 'About'), 'url' => route('site.about')],
    ]])
@endpush

@section('content')
    <section class="oz-giris zemin-mavi" aria-labelledby="hakkinda-h1">
        <div class="wrap pt-12 lg:pt-16">
            <div class="grid gap-6 lg:grid-cols-12 lg:items-end lg:gap-12">
                <h1 id="hakkinda-h1" class="oz-baslik lg:col-span-7">{{ $t('Çok kanalda satan işletmenin tek paneli.', 'One panel for businesses that sell everywhere.') }}</h1>
                <p class="lead lg:col-span-5">{{ $t('Pazaryerlerinde ve kendi sitesinde satan işletmelerin stok, sipariş, fiyat ve kargo işi 34Pazar\'da tek yerde toplanır.', '34Pazar brings stock, orders, prices and shipping together for businesses selling on marketplaces and their own store.') }}</p>
            </div>
            <div class="mt-10 lg:mt-14">
                @include('site.partials.kadraj', ['ad' => 'siparisler', 'm' => 'siparisler-tablo', 'eager' => true, 'class' => 'kadraj--altsiz max-h-[23rem] md:max-h-[30rem]', 'alt' => $t('34Pazar sipariş ekranı', '34Pazar orders screen')])
            </div>
        </div>
    </section>

    {{-- Sayılar kaynaktan okunur, elle yazılmaz. --}}
    <section class="section" aria-labelledby="neden-h2">
        <div class="wrap grid gap-10 lg:grid-cols-12 lg:gap-16">
            <div class="lg:col-span-7">
                <h2 id="neden-h2" class="heading-2">{{ $t('Neden 34Pazar?', 'Why 34Pazar?') }}</h2>
                <p class="mt-5 text-xl leading-relaxed">{{ $t('Ürün bir kanalda satılıyor, öbüründe hâlâ stokta görünüyor. Sonu iptal, özür mesajı ve düşen mağaza puanı.', 'A product sells on one channel and still shows as in stock on another. It ends in a cancellation, an apology and a lower seller score.') }}</p>
                <p class="mt-5 text-lg muted">{{ $t('34Pazar bu sorunu kaynağında çözmek için geliştirildi. Stok tek yerde tutulur, bir kanaldaki satış diğerlerine yansır, siparişler tek listede toplanır. Fiyat kuralı, kampanya, kargo ve e-fatura da aynı panelin parçasıdır.', '34Pazar was built to fix this at the source. Stock is kept in one place, a sale on one channel is reflected on the others and orders are collected in one list. Price rules, campaigns, shipping and e-invoicing are part of the same panel.') }}</p>
                <ul class="mt-8 flex flex-wrap gap-3" aria-label="{{ $t('Bağlanabilen kanallar', 'Channels you can connect') }}">
                    @foreach ($acik as $ch)
                        <li><a href="{{ route('site.channel', $ch['code']) }}" title="{{ $ch['name'] }}" class="block rounded-xl border border-line p-2.5 hover:border-ink">@include('site.partials.channel-icon', ['ch' => $ch])<span class="sr-only">{{ $ch['name'] }}</span></a></li>
                    @endforeach
                </ul>
            </div>
            <dl class="kutu-mavi kutu-ic grid content-center gap-6 lg:col-span-5">
                <div>
                    <dt class="acik">{{ $t('Panelden bağlanabilen satış kanalı', 'Sales channels you can connect') }}</dt>
                    <dd class="oz-baslik oz-baslik--orta mt-1">{{ count($acik) }}</dd>
                </div>
                <div class="border-t border-white/25 pt-6">
                    <dt class="acik">{{ $t('Ücretli pakette ilk ödemeden sonra iade süresi', 'Refund period after your first payment on a paid plan') }}</dt>
                    <dd class="oz-baslik oz-baslik--orta mt-1">{{ config('site.refund_days') }} {{ $t('gün', 'days') }}</dd>
                </div>
                <div class="border-t border-white/25 pt-6">
                    <dt class="acik">{{ $t('Şifreli tam yedek', 'Full encrypted backup') }}</dt>
                    <dd class="oz-baslik oz-baslik--orta mt-1">{{ $t('Her gece', 'Every night') }}</dd>
                </div>
            </dl>
        </div>
    </section>

    {{-- İlkeler: ürünün kendisinde görülebilen kurallar, slogan değil. --}}
    <section class="pb-16 lg:pb-24" aria-labelledby="ilke-h2">
        <div class="wrap">
            <h2 id="ilke-h2" class="heading-2">{{ $t('Panelde neye söz veriyoruz?', 'What we stand by') }}</h2>
            <div class="mt-8 grid gap-5 lg:grid-cols-12">
                <article class="sahne sahne--alt sahne--sag zemin-yesil lg:col-span-7">
                    <h3 class="heading-3">{{ $t('Kanalına senden habersiz yazmayız', 'Nothing is written to your channel without you') }}</h3>
                    <p class="mt-2 mb-8 max-w-[52ch]">{{ $t('Yeni bağlantıda ürün, fiyat ve stok gönderimi kapalı başlar. Her izni kanal kanal sen açarsın.', 'On a new connection, sending products, prices and stock starts switched off. You turn on each permission, channel by channel.') }}</p>
                    @include('site.partials.kadraj', ['ad' => 'kanal', 'class' => 'max-h-[21rem]', 'alt' => $t('Kanallar ekranı: her kanal için ayrı yazma izinleri', 'Channels screen: separate write permissions per channel')])
                </article>
                <div class="grid gap-5 lg:col-span-5">
                    <article class="renkli-kutu kutu-ic zemin-mavi">
                        <h3 class="heading-3">{{ $t('Gösterdiğimiz ekran gerçek', 'The screens you see are real') }}</h3>
                        <p class="mt-2">{{ $t('Sitedeki görüntüler panelin kendisi. Hesabını açınca karşına aynıları çıkar.', 'The images on this site are the panel itself. You get the same screens when you sign up.') }}</p>
                    </article>
                    <article class="renkli-kutu kutu-ic zemin-kirmizi">
                        <h3 class="heading-3">{{ $t('Desteklemediğimizi de yazarız', 'We also say what is not supported') }}</h3>
                        <p class="mt-2">{{ $t('Her kanalın sayfasında hangi işin 34Pazar\'dan, hangisinin kanalın kendi panelinden yapıldığı açıkça yazar.', 'Each channel page states which tasks run from 34Pazar and which stay in the channel\'s own panel.') }}</p>
                    </article>
                </div>
            </div>
        </div>
    </section>

    {{-- Şirket: adres yok, künye bağlantısı var. --}}
    <section class="section zemin zemin-mavi" aria-labelledby="sirket-h2">
        <div class="wrap grid gap-10 lg:grid-cols-12 lg:gap-16">
            <div class="lg:col-span-7">
                <h2 id="sirket-h2" class="oz-baslik oz-baslik--orta mavi-yazi">{!! $t('34Pazar\'ı 34Devs yapıyor.', '34Pazar is built by 34Devs.') !!}</h2>
                <p class="mt-5 max-w-[56ch] text-lg">{{ $t('34Devs bir Shopify Partner ajansıdır; işletmelere e-ticaret mağazası kurar ve entegrasyon geliştirir. Panelin geliştirmesi, kurulumu ve desteği aynı ekiptedir.', '34Devs is a Shopify Partner agency that builds online stores and integrations for businesses. Development, setup and support of the panel are handled by the same team.') }}</p>
                <p class="mt-7 flex flex-wrap gap-3">
                    <a href="{{ route('site.contact') }}" class="btn btn-primary">{{ $t('Bize yaz', 'Contact us') }}</a>
                    <a href="{{ route('site.services') }}" class="btn btn-secondary">{{ $t('Hizmetler', 'Services') }}</a>
                </p>
            </div>
            <ul class="grid content-start gap-px overflow-hidden rounded-2xl bg-line lg:col-span-5">
                @foreach ([
                    [config('site.parent_url'), '34Devs', $t('Ajansın sitesi', 'The agency website')],
                    [route('site.security'), $t('Güvenlik ve KVKK', 'Security and privacy'), $t('Verini nasıl koruduğumuz', 'How your data is protected')],
                    [route('site.legal', 'kunye'), $t('Künye', 'Legal notice'), $t('Yasal şirket bilgileri', 'Legal company details')],
                ] as [$url, $ad, $not])
                    <li class="bg-white"><a href="{{ $url }}" class="group block px-6 py-5"><span class="heading-3 block group-hover:underline">{{ $ad }}</span><span class="mt-1 block muted">{{ $not }}</span></a></li>
                @endforeach
            </ul>
        </div>
    </section>

    @include('site.partials.cta')
@endsection
