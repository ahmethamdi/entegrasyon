{{--
    Panel kadrajı — demo hesabından GERÇEK ekran, `resources/content/panel-shots.php`.

    Geniş ekranda masaüstü kadrajı, telefonda panelin KENDİ dar ekranı (`-m`):
    küçültülmüş masaüstü telefonda okunmuyordu. Dil İngilizceyse `-en` dosyası;
    yoksa Türkçesi. Ölçü her zaman basılır (CLS 0).

    Değişkenler: $ad, $alt, $m (telefon kadrajının adı; yoksa $ad), $eager
--}}
@php
    static $olculer = null;
    $olculer ??= require resource_path('content/panel-shots.php');
    $sec = function (string $govde) use ($olculer, $lang): ?string {
        $dil = ($lang ?? 'tr') === 'tr' ? null : 'en';

        return $dil !== null && isset($olculer["{$govde}-{$dil}"]) ? "{$govde}-{$dil}" : (isset($olculer[$govde]) ? $govde : null);
    };
    $genis = $sec($ad);
    $dar = $sec(($m ?? $ad).'-m');
@endphp
@if ($genis)
    <figure class="kadraj {{ $class ?? '' }}">
        <picture>
            @if ($dar)
                <source media="(max-width: 47.99rem)" srcset="{{ asset("images/site/ozellik/{$dar}.webp") }}" width="{{ $olculer[$dar][0] }}" height="{{ $olculer[$dar][1] }}">
            @endif
            <img src="{{ asset("images/site/ozellik/{$genis}.webp") }}" alt="{{ $alt }}" width="{{ $olculer[$genis][0] }}" height="{{ $olculer[$genis][1] }}" @if ($eager ?? false) fetchpriority="high" @else loading="lazy" @endif decoding="async">
        </picture>
    </figure>
@endif
