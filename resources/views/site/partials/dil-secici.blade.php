{{--
    Dil seçici. Üst menüde bayraklı açılır liste (<details>: JS'siz, klavyeyle
    de açılır; site.js dışarı tıklayınca ve Escape'te kapatır). Telefon
    menüsünde ve alt bilgide açık satır. Bayrak kullanıcı kararı, 1 Oca 2027.

    Aynı sayfanın öbür dildeki adresine gider; karşılığı yoksa o dilin ana
    sayfasına (`SiteUrl::switcher`). Yönlendirme yok: dili ziyaretçi seçer.

    Değişkenler: $languages ([dil => adres]), $lang, $class
--}}
@php
    $ust = ($class ?? '') === 'dil--ust';
    $adlar = \App\Support\Site\SiteText::NAMES;
    $baslik = ['tr' => 'Dil', 'en' => 'Language', 'de' => 'Sprache'][$lang];
@endphp
<nav class="dil {{ $class ?? '' }}" aria-label="{{ $baslik }}">
    @if ($ust)
        <details data-dil>
            <summary aria-label="{{ $baslik }}: {{ $adlar[$lang] }}">
                @include('site.partials.bayrak', ['code' => $lang])
                <span aria-hidden="true">{{ strtoupper($lang) }}</span>
                <svg class="dil__ok" width="12" height="12" viewBox="0 0 12 12" aria-hidden="true"><path d="M3 4.5l3 3 3-3" stroke="currentColor" stroke-width="1.6" fill="none" stroke-linecap="round"/></svg>
            </summary>
    @endif
    <ul>
        @foreach ($languages as $code => $url)
            <li>
                <a href="{{ $url }}" lang="{{ $code }}" hreflang="{{ $code }}" @if ($code === $lang) aria-current="true" @endif>
                    @include('site.partials.bayrak', ['code' => $code])
                    <span>{{ $adlar[$code] }}</span>
                </a>
            </li>
        @endforeach
    </ul>
    @if ($ust)
        </details>
    @endif
</nav>
