{{--
    /sss — sık sorulanlar (6 Kas 2026 · site sprint 1). Ana sayfadaki #sss'in
    tamamı; tek kaynak `App\Support\Site\Faq`. Kanal bağlama soruları panel
    yardımından (`HelpController::channelQuestions`), ikinci kez yazılmaz.
--}}
@extends('site.layout')

@section('title', 'Sık sorulanlar')
@section('description', '34Pazar hakkında sık sorulanlar: hangi kanallar bağlanıyor, fazla satış, fiyat kuralları, ödeme, iptal ve kanal bağlama.')

@push('jsonld')
    @include('site.partials.seo.faq', ['faqs' => array_merge($faqs, $channelFaqs)])
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => 'Ana sayfa', 'url' => route('home')],
        ['name' => 'Sık sorulanlar', 'url' => route('site.faq')],
    ]])
@endpush

@section('content')
    <section class="zemin zemin-mavi" aria-labelledby="sss-h1">
        <div class="wrap pt-12 pb-12 lg:pt-16 lg:pb-16">
            <h1 id="sss-h1" class="oz-baslik">Sık sorulanlar</h1>
            <p class="lead mt-5 max-w-[54ch]">Kanallar, stok, fiyat, ödeme ve iptal hakkında en çok sorulanlar.</p>
        </div>
    </section>

    @include('site.partials.guven-satiri')

    <div class="wrap grid items-start gap-12 py-14 lg:grid-cols-12 lg:gap-16 lg:py-20">
        <aside class="order-last lg:sticky lg:top-24 lg:order-none lg:col-span-4" aria-labelledby="sor-h2">
            <div class="kutu-mavi p-6 lg:p-8">
                <h2 id="sor-h2" class="heading-2">Cevabını bulamadın mı?</h2>
                <p class="acik mt-3">Sorunu yaz, 34Devs ekibi cevaplasın.</p>
                <p class="mt-6"><a href="{{ route('site.contact') }}" class="btn btn-light">Bize yaz</a></p>
            </div>
            <ul class="renkli-kutu zemin-yesil mt-5 grid gap-3">
                <li><a href="{{ route('site.help') }}" class="mavi-bag">Kanal bağlama rehberleri</a></li>
                <li><a href="{{ route('site.pricing') }}" class="mavi-bag">Paketler ve fiyatlar</a></li>
                <li><a href="{{ route('site.security') }}" class="mavi-bag">Güvenlik ve KVKK</a></li>
            </ul>
        </aside>
        <div class="grid gap-14 lg:col-span-8">
            <section aria-labelledby="genel-h2">
                <h2 id="genel-h2" class="heading-2">Genel</h2>
                <div class="mt-6">
                    @include('site.partials.faq', ['faqs' => $faqs, 'openFirst' => true])
                </div>
            </section>
            @if (count($channelFaqs))
                <section id="kanal-baglama" aria-labelledby="kanal-sss-h2">
                    <h2 id="kanal-sss-h2" class="heading-2">Kanal bağlama</h2>
                    <div class="mt-6">
                        @include('site.partials.faq', ['faqs' => $channelFaqs])
                    </div>
                </section>
            @endif
        </div>
    </div>

    @include('site.partials.cta')
@endsection
