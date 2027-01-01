{{-- Dil bayrağı, satır içi SVG (3:2, süs; dilin adı yanında yazar). $code: tr | en | de --}}
<svg class="bayrak" viewBox="0 0 30 20" width="24" height="16" aria-hidden="true" focusable="false">
    @switch($code)
        @case('tr')
            <path fill="#e30a17" d="M0 0h30v20H0z"/><circle cx="10" cy="10" r="5" fill="#fff"/><circle cx="11.25" cy="10" r="4" fill="#e30a17"/><path fill="#fff" d="M13.9 10l4.5 1.47-2.78-3.83v4.72l2.78-3.83z"/>
            @break
        @case('en')
            <path fill="#012169" d="M0 0h30v20H0z"/><path stroke="#fff" stroke-width="4" d="M0 0l30 20M30 0L0 20"/><path stroke="#c8102e" stroke-width="1.5" d="M0 0l30 20M30 0L0 20"/><path stroke="#fff" stroke-width="6.6" d="M15 0v20M0 10h30"/><path stroke="#c8102e" stroke-width="4" d="M15 0v20M0 10h30"/>
            @break
        @case('de')
            <path d="M0 0h30v6.67H0z"/><path fill="#d00" d="M0 6.67h30v6.67H0z"/><path fill="#ffce00" d="M0 13.33h30V20H0z"/>
            @break
    @endswitch
</svg>
