{{--
    /sss — sık sorulanlar (6 Kas 2026 · site sprint 1). Ana sayfadaki #sss'in
    tamamı; tek kaynak `App\Support\Site\Faq`. Kanal bağlama soruları panel
    yardımından (`HelpController::channelQuestions`), ikinci kez yazılmaz.
--}}
@extends('site.layout')

@php $t = \App\Support\Site\SiteText::picker($lang); @endphp

@section('title', $t('Sık sorulanlar', 'Frequently asked questions', 'Häufige Fragen'))
@section('description', $t('34Pazar hakkında sık sorulanlar: hangi kanallar bağlanıyor, fazla satış, fiyat kuralları, ödeme, iptal ve kanal bağlama.', 'Common questions about 34Pazar: supported channels, overselling, price rules, billing, cancellation and connecting a channel.', 'Häufige Fragen zu 34Pazar: unterstützte Kanäle, Überverkäufe, Preisregeln, Zahlung, Kündigung und das Verbinden eines Kanals.'))

@push('jsonld')
    @include('site.partials.seo.faq', ['faqs' => array_merge($faqs, $channelFaqs)])
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home', 'Startseite'), 'url' => $u('home')],
        ['name' => $t('Sık sorulanlar', 'FAQ', 'Häufige Fragen'), 'url' => $u('faq')],
    ]])
@endpush

@section('content')
    <section class="zemin zemin-mavi" aria-labelledby="sss-h1">
        <div class="wrap pt-12 pb-12 lg:pt-16 lg:pb-16">
            <h1 id="sss-h1" class="oz-baslik">{{ $t('Sık sorulanlar', 'Frequently asked questions', 'Häufige Fragen') }}</h1>
            <p class="lead mt-5 max-w-[54ch]">{{ $t('Kanallar, stok, fiyat, ödeme ve iptal hakkında en çok sorulanlar.', 'The questions we hear most about channels, stock, prices, billing and cancellation.', 'Was wir zu Kanälen, Bestand, Preisen, Zahlung und Kündigung am häufigsten gefragt werden.') }}</p>
        </div>
    </section>

    @include('site.partials.guven-satiri')

    <div class="wrap grid items-start gap-12 py-14 lg:grid-cols-12 lg:gap-16 lg:py-20">
        <aside class="order-last lg:sticky lg:top-24 lg:order-none lg:col-span-4" aria-labelledby="sor-h2">
            <div class="kutu-mavi p-6 lg:p-8">
                <h2 id="sor-h2" class="heading-2">{{ $t('Cevabını bulamadın mı?', 'Didn\'t find your answer?', 'Keine Antwort gefunden?') }}</h2>
                <p class="acik mt-3">{{ $t('Sorunu yaz, 34Devs ekibi cevaplasın.', 'Send us your question and the 34Devs team will reply.', 'Schreiben Sie uns Ihre Frage, das Team von 34Devs antwortet Ihnen.') }}</p>
                <p class="mt-6"><a href="{{ $u('contact') }}" class="btn btn-light">{{ $t('Bize yaz', 'Write to us', 'Schreiben Sie uns') }}</a></p>
            </div>
            <ul class="renkli-kutu zemin-yesil mt-5 grid gap-3">
                {{-- Türkçe rehberler yalnız Türkçe sayfada; EN/DE'de o dilin belgeleri. --}}
                <li><a href="{{ $lang === 'tr' ? route('site.help') : $u('docs') }}" class="mavi-bag">{{ $t('Kanal bağlama rehberleri', 'Documentation', 'Dokumentation') }}</a></li>
                <li><a href="{{ $u('pricing') }}" class="mavi-bag">{{ $t('Paketler ve fiyatlar', 'Plans and pricing', 'Tarife und Preise') }}</a></li>
                <li><a href="{{ $u('security') }}" class="mavi-bag">{{ $t('Güvenlik ve KVKK', 'Security and privacy', 'Sicherheit und Datenschutz') }}</a></li>
            </ul>
        </aside>
        <div class="grid gap-14 lg:col-span-8">
            <section aria-labelledby="genel-h2">
                <h2 id="genel-h2" class="heading-2">{{ $t('Genel', 'General', 'Allgemein') }}</h2>
                <div class="mt-6">
                    @include('site.partials.faq', ['faqs' => $faqs, 'openFirst' => true])
                </div>
            </section>
            @if (count($channelFaqs))
                <section id="kanal-baglama" aria-labelledby="kanal-sss-h2">
                    <h2 id="kanal-sss-h2" class="heading-2">{{ $t('Kanal bağlama', 'Connecting a channel', 'Kanal verbinden') }}</h2>
                    <div class="mt-6">
                        @include('site.partials.faq', ['faqs' => $channelFaqs])
                    </div>
                </section>
            @endif
        </div>
    </div>

    @include('site.partials.cta')
@endsection
