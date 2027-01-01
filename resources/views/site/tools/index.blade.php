{{-- /araclar: ücretsiz hesaplama araçları ve sözlüğün merkezi. Liste `Landing::tools()`'tan. --}}
@extends('site.layout')

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [['name' => 'Ana sayfa', 'url' => $u('home')], ['name' => 'Araçlar', 'url' => $u('tools')]]])
@endpush

@section('content')
    <section class="bg-tint-blue" aria-labelledby="araclar-h1">
        <div class="wrap pt-8 pb-12 lg:pt-10 lg:pb-16">
            @include('site.partials.yol', ['yol' => [['Ana sayfa', $u('home')], ['Araçlar', null]]])
            <h1 id="araclar-h1" class="oz-baslik oz-baslik--orta mt-8 max-w-[20ch]">Fiyatı koymadan önce hesabını yap.</h1>
            <p class="lead mt-5 max-w-[58ch]">Pazaryeri satıcısının en çok tekrarladığı üç hesap. Üyelik istemez, yazdığın rakamlar tarayıcından çıkmaz.</p>
        </div>
    </section>
    <section class="section" aria-label="Araçlar">
        <div class="wrap">
            <ul class="grid gap-5 md:grid-cols-3">
                @foreach ($tools as $arac)
                    <li class="renkli-kutu kutu-ic relative flex flex-col">
                        <h2 class="heading-2"><a href="{{ $arac['url'] }}" class="after:absolute after:inset-0 after:content-[''] hover:underline">{{ $arac['menu'] }}</a></h2>
                        <p class="mt-3">{{ $arac['lead'] }}</p>
                    </li>
                @endforeach
            </ul>
            <div class="mt-16 grid gap-8 lg:grid-cols-12 lg:gap-14">
                <h2 class="heading-2 lg:col-span-5">Hangisini ne zaman kullanırsın?</h2>
                <div class="prose-site lg:col-span-7">
                    <p>Ürünü zaten satıyorsan <strong>kâr hesaplama</strong> ile başla; bugünkü fiyatın sana ne bıraktığını gösterir. Yeni ürün listeliyorsan ya da komisyon değiştiyse <strong>satış fiyatı hesaplama</strong> hedefinden geriye doğru gider. Yeni bir pazaryerine ürün yüklemeden önce barkod listeni <strong>barkod kontrol</strong> aracından geçir, hatalı kodları reddedilmeden ayıkla.</p>
                    <p>Araçlarda geçen terimleri <a href="{{ $u('glossary') }}">e-ticaret sözlüğünde</a> bulursun.</p>
                </div>
            </div>
        </div>
    </section>
    @include('site.partials.cta')
@endsection
