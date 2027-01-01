{{--
    Dil seçici: "TR EN DE" yazısı, bayrak yok (bayrak ülkedir, dil değil).

    Aynı sayfanın öbür dildeki adresine gider; karşılığı yoksa o dilin ana
    sayfasına (`SiteUrl::switcher`). Yönlendirme yok: dili ziyaretçi seçer.
    Görünen kısaltma ekran okuyucuda dilin kendi adıyla okunur.

    Stil burada, yardımcı sınıflarla: üstte 40rem altında gizlenir, çünkü
    telefonda menünün içinde durur.

    Değişkenler: $languages ([dil => adres]), $lang, $class
--}}
@php
    $yer = $class ?? '';
    $ust = $yer === 'dil--ust';
    $mobil = $yer === 'dil--mobil';
@endphp
<nav class="dil {{ $yer }} {{ $ust ? 'hidden sm:block' : '' }} {{ $mobil ? 'mt-4 border-t border-line pt-4 sm:hidden' : '' }}" aria-label="{{ ['tr' => 'Dil', 'en' => 'Language', 'de' => 'Sprache'][$lang] }}">
    <ul class="flex items-center {{ $mobil ? 'gap-2' : '' }}">
        @foreach ($languages as $code => $url)
            <li>
                <a href="{{ $url }}" lang="{{ $code }}" hreflang="{{ $code }}" class="inline-flex min-h-11 items-center justify-center text-sm underline-offset-4 hover:underline {{ $mobil ? 'min-w-11 px-3' : 'min-w-8 px-1.5' }} {{ $code === $lang ? 'font-bold underline' : 'font-medium' }}" @if ($code === $lang) aria-current="true" @endif><span aria-hidden="true">{{ strtoupper($code) }}</span><span class="sr-only">{{ \App\Support\Site\SiteText::NAMES[$code] }}</span></a>
            </li>
        @endforeach
    </ul>
</nav>
