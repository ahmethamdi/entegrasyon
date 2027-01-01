{{--
    Yasal sayfaların ortak iskeleti — site.layout'u genişletir.

    Her yasal sayfa yalnız `description` ve `legal_body` doldurur; başlık
    SiteController::LEGAL_PAGES'ten (`$legalTitle`) gelir. Tek yerde durur:
    "Son güncelleme" satırı ve yasal sayfalar arası gezinme beş sayfada
    ayrı ayrı yazılsaydı biri eskide kalırdı.

    Bu dosya bir sayfa DEĞİL: SiteController yalnız LEGAL_PAGES'teki
    adları açar, `/yasal/layout` 404 verir.
--}}
@extends('site.layout')

@section('title', $legalTitle)

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => 'Ana sayfa', 'url' => route('home')],
        ['name' => $legalTitle, 'url' => url()->current()],
    ]])
@endpush

@section('content')
    @php($docLang = trim($__env->yieldContent('lang')) ?: 'tr')
    {{-- Yalnız yerleşim/tipografi; metinlerin İÇERİĞİ avukat kontrolünden geçti, dokunulmaz. --}}
    <header class="zemin zemin-mavi">
        <div class="wrap pt-12 pb-12 lg:pt-16 lg:pb-16">
            <h1 class="oz-baslik oz-baslik--orta">{{ $legalTitle }}</h1>
            {{-- Tarih SAYFA BAŞINA: tek ortak tarih, 24 Eki'de metni değişen dört sayfada "20 Ekim" gösteriyordu. --}}
            @php($updated = \Illuminate\Support\Carbon::parse(trim($__env->yieldContent('updated')) ?: '2026-10-20'))
            @if ($docLang === 'de')
                <p class="mt-4">Stand: <time datetime="{{ $updated->toDateString() }}">{{ $updated->locale('de')->translatedFormat('j. F Y') }}</time></p>
            @elseif ($docLang === 'en')
                <p class="mt-4">Last updated: <time datetime="{{ $updated->toDateString() }}">{{ $updated->locale('en')->translatedFormat('j F Y') }}</time></p>
            @else
                <p class="mt-4">Son güncelleme: <time datetime="{{ $updated->toDateString() }}">{{ $updated->locale('tr')->translatedFormat('j F Y') }}</time></p>
            @endif
        </div>
    </header>
    <div class="wrap py-12 lg:py-16">
        <div class="grid gap-12 lg:grid-cols-12">
            <article class="oz-yasal min-w-0 lg:col-span-8">
                <div class="prose-site">
                    @yield('legal_body')
                </div>
            </article>

            <nav class="lg:col-span-3 lg:col-start-10" aria-labelledby="yasal-nav">
                <div class="renkli-kutu zemin-mavi lg:sticky lg:top-24">
                    <h2 id="yasal-nav" class="heading-3">{{ ['en' => 'Legal', 'de' => 'Rechtliches'][$docLang] ?? 'Yasal metinler' }}</h2>
                    <ul class="mt-3 space-y-1" role="list">
                        @foreach ($legalPages as $slug => $name)
                            <li>
                                @if (url()->current() === route('site.legal', $slug))
                                    <span aria-current="page" class="flex min-h-10 items-center font-semibold mavi-yazi">{{ $name }}</span>
                                @else
                                    <a class="flex min-h-10 items-center hover:underline" href="{{ route('site.legal', $slug) }}">{{ $name }}</a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </nav>
        </div>
    </div>
@endsection
