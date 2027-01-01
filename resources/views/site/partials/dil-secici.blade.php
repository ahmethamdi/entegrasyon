{{--
    Dil seçici: "TR EN DE" yazısı, bayrak yok (bayrak ülkedir, dil değil).

    Aynı sayfanın öbür dildeki adresine gider; karşılığı yoksa o dilin ana
    sayfasına (`SiteUrl::switcher`). Yönlendirme yok: dili ziyaretçi seçer.
    Görünen kısaltma ekran okuyucuda dilin kendi adıyla okunur.

    Değişkenler: $languages ([dil => adres]), $lang, $class
--}}
<nav class="dil {{ $class ?? '' }}" aria-label="{{ ['tr' => 'Dil', 'en' => 'Language', 'de' => 'Sprache'][$lang] }}">
    <ul>
        @foreach ($languages as $code => $url)
            <li>
                <a href="{{ $url }}" lang="{{ $code }}" hreflang="{{ $code }}" @if ($code === $lang) aria-current="true" @endif><span aria-hidden="true">{{ strtoupper($code) }}</span><span class="sr-only">{{ \App\Support\Site\SiteText::NAMES[$code] }}</span></a>
            </li>
        @endforeach
    </ul>
</nav>
