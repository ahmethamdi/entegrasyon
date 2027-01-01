{{--
    /hizmetler/kurulum-ve-veri-tasima (6 Kas 2026 · site sprint 1).

    Anlatılan her adım panelde VAR olan ekrana dayanır: CSV içe aktarma
    (ProductImportController), kanaldan ürün içe aktarma (SupportsCatalogImport;
    durumu kanal sayfasında), stok koduyla eşleme, bağlantıdaki yazma
    izinleri (ADR-010: yeni bağlantıda kapalı başlar). "Rakip sistemden tek
    tıkla taşıma" gibi olmayan bir araç YAZILMAZ: eski sistemin dışa
    aktardığı dosya uyarlanır. Fiyat yok → Teklif al.
--}}
@extends('site.layout')

@php
    $steps = [
        ['Ön görüşme', 'Hangi kanallarda sattığını, kaç ürünün olduğunu, stok kodlarını (SKU) nasıl tuttuğunu ve şu an hangi sistemi kullandığını konuşuruz. Taşınacak verinin listesini ve sırasını birlikte çıkarırız.'],
        ['Ürün verisinin taşınması', 'Ürünlerin kanallarda zaten açıksa onları kanaldan içe aktarırız. Başka bir entegratörden ya da Excel tablosundan geliyorsan, eski sisteminden aldığın dosyayı 34Pazar\'ın içe aktarma şablonuna uyarlarız. Ürünler stok koduyla eşleşir; aynı ürün iki kez açılmaz.'],
        ['Kanalları birlikte bağlama', 'Her kanalın satıcı panelinden alınacak bilgileri ekran başında birlikte buluruz; anahtarları kendi hesabından sen girersin, şifreni bizimle paylaşman gerekmez. Bağlantının çalıştığını Kanallar ekranında birlikte kontrol ederiz.'],
        ['Gönderimi kontrollü açma', 'Yeni bağlantıda stok, fiyat ve ürün gönderimi kapalı başlar. Stok sayılarını birlikte kontrol ettikten sonra izinleri kanal kanal açarız; böylece yanlış bir sayı kanala gitmez.'],
        ['İlk siparişe kadar eşlik', 'İlk sipariş panele düşene, stok diğer kanallarda düşene ve takip numarası girilene kadar seninle birlikte izleriz. Takıldığın yerde WhatsApp ve e-postayla yanındayız.'],
    ];
    // Adımın kadrajı; ön görüşmenin ekranı yok.
    $ekranlar = [null, 'ice-aktar', 'trendyol-bagla', 'kanal', 'siparisler-tablo'];
    $needs = [
        'Satış yaptığın kanalların satıcı paneline erişim',
        'Varsa eski sisteminden ya da Excel\'den ürün listesi (stok kodu, barkod, fiyat, stok)',
        'Ürünlerin stok kodlarının (SKU) kanallarda aynı olup olmadığı bilgisi',
    ];
    $faqs = [
        ['q' => 'Başka bir entegratörden geçersem ürünlerim kaybolur mu?', 'a' => 'Hayır. Ürünlerin kanallarda olduğu gibi durur; 34Pazar onları kanaldan okur ya da eski sisteminden aldığın dosyadan içe aktarır. Eski sistemi kapatmadan önce stok sayılarını birlikte karşılaştırırız.'],
        ['q' => 'Excel\'de tuttuğum stok listesi yeterli mi?', 'a' => 'Çoğu zaman evet. Dosyayı 34Pazar\'ın içe aktarma şablonuna uyarlarız; eksik sütun (ör. barkod) varsa önceden söyleriz.'],
        ['q' => 'Ücretsiz kurulum desteğinden farkı ne?', 'a' => 'Ücretli paketlerde ilk kanalı bağlamak ve ilk ürün aktarımı zaten ücretsiz. Bu hizmet; bütün kanalların bağlanmasını, eski sistemden tam veri taşımayı ve ilk siparişe kadar eşliği kapsar.'],
        ['q' => 'Ne kadar tutar?', 'a' => 'Ürün sayısına, kanal sayısına ve eski verinin düzenine göre değişir. Ön görüşmeden sonra yazılı teklif veririz.'],
    ];
@endphp

@section('title', 'Kurulum ve veri taşıma: Excel\'den ya da başka entegratörden 34Pazar\'a')
@section('description', 'Ürünlerini, stok kodlarını ve kanal bağlantılarını 34Pazar\'a birlikte taşıyalım: Excel ya da başka entegratörden geçiş, kanalları birlikte bağlama, ilk siparişe kadar eşlik.')

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => 'Ana sayfa', 'url' => route('home')],
        ['name' => 'Hizmetler', 'url' => route('site.services')],
        ['name' => $service['title'], 'url' => route('site.service', $service['slug'])],
    ]])
    @include('site.partials.seo.faq', ['faqs' => $faqs])
@endpush

@section('content')
    <section class="oz-giris zemin-mavi" aria-labelledby="kurulum-h1">
        <div class="wrap pt-8 lg:pt-10">
            @include('site.partials.yol', ['yol' => [['Ana sayfa', route('home')], ['Hizmetler', route('site.services')], [$service['title'], null]]])
            <div class="grid gap-10 pt-8 lg:grid-cols-12 lg:gap-12 lg:pt-12">
                <div class="lg:col-span-6 lg:pb-20">
                    <h1 id="kurulum-h1" class="oz-baslik oz-baslik--orta">Excel'den ya da eski entegratöründen, birlikte geçelim.</h1>
                    <p class="lead mt-5 max-w-[52ch]">{{ $service['summary'] }}</p>
                    <div class="mt-8 flex flex-wrap gap-3">
                        <a href="{{ \App\Support\Site\Services::offerUrl($service['slug']) }}" class="btn btn-primary btn-lg">Teklif al</a>
                        <a href="{{ route('site.contact', ['konu' => 'gorusme']) }}#form" class="btn btn-secondary btn-lg">Görüşme planla</a>
                    </div>
                </div>
                <div class="oz-giris__ekran lg:col-span-6">
                    @include('site.partials.kadraj', ['ad' => 'urunler-tablo', 'eager' => true, 'alt' => 'Ürün listesi: taşınan ürünlerin stok kodu, fiyatı, adedi ve kanalları'])
                </div>
            </div>
        </div>
    </section>

    @include('site.partials.guven-satiri')

    <section class="section" aria-labelledby="adim-h2">
        <div class="wrap">
            <h2 id="adim-h2" class="heading-2">Nasıl ilerliyoruz?</h2>
            <ol class="mt-8 grid">
                @foreach ($steps as [$title, $body])
                    @php $ekran = $ekranlar[$loop->index] ?? null; @endphp
                    <li class="grid gap-6 border-t border-line py-10 lg:grid-cols-12 lg:items-center lg:gap-12">
                        <div class="flex gap-5 {{ $ekran ? 'lg:col-span-6' : 'lg:col-span-9' }}">
                            <span class="adim-no w-8 shrink-0" aria-hidden="true">{{ $loop->iteration }}</span>
                            <div>
                                <h3 class="heading-3">{{ $title }}</h3>
                                <p class="mt-2 muted">{{ $body }}</p>
                            </div>
                        </div>
                        @if ($ekran)
                            <div class="sahne sahne--alt {{ $ekran === 'ice-aktar' ? 'sahne--dar' : 'sahne--sag' }} zemin-{{ $loop->even ? 'yesil' : 'mavi' }} lg:col-span-6">
                                @include('site.partials.kadraj', ['ad' => $ekran, 'class' => 'max-h-[16rem]', 'alt' => 'Panelden ekran: '.$title])
                            </div>
                        @endif
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    <section class="pb-16 lg:pb-24" aria-labelledby="gerek-h2">
        <div class="wrap">
            <div class="kutu-mavi kutu-ic grid gap-8 lg:grid-cols-12 lg:gap-12">
                <h2 id="gerek-h2" class="heading-2 lg:col-span-4">Senden ne gerekir?</h2>
                <ul class="onay-liste gap-5 text-lg leading-snug lg:col-span-8">
                    @foreach ($needs as $need)
                        <li>{{ $need }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    <section class="section zemin zemin-yesil" aria-labelledby="sss-h2">
        <div class="wrap grid gap-8 lg:grid-cols-12 lg:gap-12">
            <h2 id="sss-h2" class="heading-2 lg:col-span-4">Sık sorulanlar</h2>
            <div class="sss-kutu lg:col-span-8">
                @include('site.partials.faq', ['faqs' => $faqs, 'openFirst' => true])
            </div>
        </div>
    </section>

    @include('site.partials.cta', [
        'ctaTitle' => 'Geçişi birlikte planlayalım.',
        'ctaText' => 'Kanallarını ve ürün sayını yaz; kapsamı ve fiyatı yazılı teklifle gönderelim.',
    ])
@endsection
