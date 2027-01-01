{{-- Sayfa yolu (görünen breadcrumb). $yol = [[ad, adres|null], …]; adressiz son öğe geçerli sayfadır. --}}
@php $t = \App\Support\Site\SiteText::picker($lang ?? 'tr'); @endphp
<nav aria-label="{{ $t('Konum', 'Breadcrumb', 'Seitenpfad') }}" class="text-sm muted">
    <ol class="flex flex-wrap items-center gap-x-2 gap-y-1">
        @foreach ($yol as [$ad, $adres])
            @unless ($loop->first)<li aria-hidden="true">/</li>@endunless
            @if ($adres)
                <li><a href="{{ $adres }}" class="link-u hover:text-ink">{{ $ad }}</a></li>
            @else
                <li aria-current="page" class="font-semibold text-ink">{{ $ad }}</li>
            @endif
        @endforeach
    </ol>
</nav>
