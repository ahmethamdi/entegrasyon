{{--
    Üst menü: solda logo, ortada beş öğe, sağda dil yeri, "Giriş yap" ve
    ana düğme (1 Oca 2027). Yedi öğe 1280'de taşıyordu; pazaryerleri ile
    e-ticaret siteleri "Entegrasyonlar"da, hizmetler "Kurumsal"da birleşti.
    Her sayfaya menüden ya da alt bilgiden ulaşılır.

    Mega menü: üzerine gelince, odakla ya da tıklayınca açılır; Escape
    kapatır (site.js). JS çalışmasa da hover/odak çalışır ve bağlantılar
    alt bilgide de vardır. Mobilde gruplar <details> akordeonu.

    Kanallar veritabanından (`$channels`); özellikler `$solutionMenu`,
    çözümler `$problemMenu`, hizmetler `$serviceMenu`. Elle liste yok.
    Dil seçici `@push('dil-secici')` ile girer; boşken yer kaplamaz.
--}}
@php
    $en = ($lang ?? 'tr') !== 'tr';
    $loggedIn = $isLoggedIn ?? false;
    $t = \App\Support\Site\SiteText::picker($lang ?? 'tr');

    // Logosu olmayan kanal menüde kesik çizgili boş kutuyla durmaz; Entegrasyonlar sayfasında listelenir.
    $shown = collect($channels ?? [])->filter(fn ($c) => $c['available'] && ($c['icon'] ?? null));
    $byCode = $shown->keyBy('code');
    $pick = fn (array $codes) => collect($codes)->map(fn ($c) => $byCode->get($c))->filter()->values()->all();
    $abroadCodes = ['amazon', 'ebay', 'etsy', 'otto', 'kaufland'];
    $turkey = $shown->filter(fn ($c) => $c['marketplace'] && ! in_array($c['code'], $abroadCodes, true))->values()->all();
    $stores = $shown->filter(fn ($c) => ! $c['marketplace'] && ! ($c['erp'] ?? false))->values()->all();
    $pricingUrl = $en ? route('site.en.pricing') : route('site.pricing');
    $links = fn (array $items): array => array_map(fn ($i) => [$i['label'], $i['url'], $i['hint'] ?? ''], $items);

    $groups = array_filter([
        'ozellikler' => [
            'label' => $t('Özellikler', 'Features'),
            'match' => ['site.solution', 'site.en.solution', 'site.features'],
            'columns' => array_filter([
                ['title' => $t('Panelde yaptıkların', 'What you do in the panel'), 'links' => $links($solutionMenu ?? []), 'wide' => true],
                $en ? null : ['title' => 'İşine göre', 'links' => array_map(fn ($i) => [$i['label'], $i['url'], ''], $problemMenu ?? [])],
            ]),
            'footer' => [$t('Bütün özellikler', 'All features'), route('site.features')],
        ],
        'entegrasyonlar' => [
            'label' => $t('Entegrasyonlar', 'Integrations'),
            'match' => ['site.channel', 'site.channels'],
            'columns' => array_values(array_filter([
                ['title' => $t('Türkiye pazaryerleri', 'Marketplaces in Turkey'), 'channels' => $turkey],
                ['title' => $t('Yurtdışı pazaryerleri', 'International marketplaces'), 'channels' => $pick($abroadCodes)],
                ['title' => $t('E-ticaret siteleri', 'Online stores'), 'channels' => $stores],
            ], fn ($c) => $c['channels'] !== [])),
            'footer' => [$t('Bütün entegrasyonlar', 'All integrations'), route('site.channels')],
        ],
        'fiyatlar' => ['label' => $t('Fiyatlar', 'Pricing'), 'url' => $pricingUrl, 'match' => ['site.pricing', 'site.en.pricing']],
        'kaynaklar' => [
            'label' => $t('Kaynaklar', 'Resources'),
            'match' => ['site.blog', 'site.blog.show', 'site.en', 'site.faq', 'site.help', 'site.help.*'],
            'columns' => [['title' => null, 'links' => [
                [$t('Kanal bağlama rehberleri', 'Channel guides'), route('site.help'), $t('Her kanal için adım adım anlatım', 'Step by step (Turkish)')],
                [$t('Sık sorulanlar', 'FAQ'), $en ? route('site.en', 'faq') : route('site.faq'), $t('Kısa cevaplar', 'Short answers')],
                [$t('Blog', 'Blog'), route('site.blog'), $t('E-ticaret ve pazaryeri yazıları', 'Articles (Turkish)')],
                [$t('Belgeler', 'Documentation'), route('site.en', 'docs'), $t('Panelin kullanımı (İngilizce)', 'How the panel works')],
                [$t('Sürüm notları', 'Changelog'), route('site.en', 'changelog'), $t('Yeni gelenler (İngilizce)', 'What\'s new')],
            ]]],
        ],
        'kurumsal' => [
            'label' => $t('Kurumsal', 'Company'),
            'match' => ['site.about', 'site.contact', 'site.security', 'site.services', 'site.service'],
            'columns' => array_values(array_filter([
                ['title' => '34Pazar', 'links' => [
                    [$t('Hakkımızda', 'About'), route('site.about'), $t('34Pazar\'ı kim yapıyor', 'Who builds 34Pazar')],
                    [$t('Güvenlik ve KVKK', 'Security'), route('site.security'), $t('Verin nerede, nasıl korunuyor', 'How your data is kept (Turkish)')],
                    [$t('İletişim', 'Contact'), route('site.contact'), $t('Bize yaz', 'Write to us')],
                    [$t('Görüşme planla', 'Book a call'), route('site.contact', ['konu' => 'gorusme']).'#form', $t('Paneli birlikte gezelim', 'Walk through the panel with us')],
                ]],
                $en ? null : ['title' => 'Hizmetler', 'links' => $links($serviceMenu ?? []), 'wide' => true],
            ])),
            'footer' => $en ? null : ['Bütün hizmetler', route('site.services')],
        ],
    ]);
@endphp
<header class="site-header ust">
    <div class="wrap ust__sira">
        <a href="{{ $en ? route('site.en.home') : route('home') }}" class="inline-flex min-h-11 shrink-0 items-center" aria-label="{{ $t('34Pazar ana sayfa', '34Pazar home') }}">
            <img src="{{ asset('images/34pazar-logo.png') }}" alt="34Pazar" width="600" height="137" class="h-7 w-auto">
        </a>

        <nav aria-label="{{ $t('Ana gezinme', 'Main navigation') }}" class="ust__gezinme">
            <ul>
                @foreach ($groups as $key => $group)
                    @php $current = request()->routeIs(...$group['match']); @endphp
                    @if (isset($group['url']))
                        <li class="flex items-center"><a href="{{ $group['url'] }}" class="nav-link ust__oge" @if ($current) aria-current="page" @endif>{{ $group['label'] }}</a></li>
                        @continue
                    @endif
                    <li class="mega-item flex items-center" data-mega>
                        <button type="button" class="nav-link ust__oge" aria-expanded="false" aria-controls="mega-{{ $key }}" data-mega-button @if ($current) aria-current="page" @endif>
                            {{ $group['label'] }}
                            <svg width="12" height="12" viewBox="0 0 12 12" aria-hidden="true"><path d="M3 4.5l3 3 3-3" stroke="currentColor" stroke-width="1.6" fill="none" stroke-linecap="round"/></svg>
                        </button>
                        <div id="mega-{{ $key }}" class="mega-panel" data-mega-panel>
                            <div class="wrap py-8">
                                <div class="ust__sutunlar">
                                    @foreach ($group['columns'] as $column)
                                        <div class="{{ ($column['wide'] ?? false) ? 'ust__genis' : '' }} {{ $column['title'] ? '' : 'ust__tam' }}">
                                            @if ($column['title'])
                                                <p class="ust__baslik">{{ $column['title'] }}</p>
                                            @endif
                                            <ul>
                                                @foreach ($column['channels'] ?? [] as $ch)
                                                    <li>
                                                        <a href="{{ route('site.channel', $ch['code']) }}" class="mega-link">
                                                            @include('site.partials.channel-icon', ['ch' => $ch, 'size' => 'sm'])
                                                            <span class="font-semibold text-ink">{{ $ch['name'] }}</span>
                                                        </a>
                                                    </li>
                                                @endforeach
                                                @foreach ($column['links'] ?? [] as [$label, $url, $hint])
                                                    <li>
                                                        <a href="{{ $url }}" class="mega-link flex-col items-start gap-0.5">
                                                            <span class="font-semibold text-ink">{{ $label }}</span>
                                                            @if ($hint !== '')
                                                                <span class="text-sm muted">{{ $hint }}</span>
                                                            @endif
                                                        </a>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @endforeach
                                </div>
                                @if ($group['footer'] ?? null)
                                    <p class="ust__hepsi"><a href="{{ $group['footer'][1] }}">{{ $group['footer'][0] }} <span aria-hidden="true">→</span></a></p>
                                @endif
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        </nav>

        <div class="ust__sag">
            @stack('dil-secici')
            @if ($loggedIn)
                <a href="{{ url('/panel') }}" class="btn btn-primary btn-sm">{{ $t('Panele git', 'Open panel') }}</a>
            @else
                <a href="{{ route('login') }}" class="nav-link ust__giris">{{ $t('Giriş yap', 'Log in') }}</a>
                <a href="{{ route('register') }}" class="btn btn-primary btn-sm">{{ $t('Ücretsiz dene', 'Try free') }}</a>
            @endif

            <button type="button" class="ust__dugme" aria-expanded="false" aria-controls="mobil-menu" aria-label="{{ $t('Menüyü aç', 'Open menu') }}" data-label-open="{{ $t('Menüyü aç', 'Open menu') }}" data-label-close="{{ $t('Menüyü kapat', 'Close menu') }}" data-menu-button>
                <svg data-icon-open width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                <svg data-icon-close hidden width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            </button>
        </div>
    </div>

    <div id="mobil-menu" class="mobile-menu ust__mobil" hidden>
        <nav aria-label="{{ $t('Mobil gezinme', 'Mobile navigation') }}" class="wrap pt-2 pb-6">
            @foreach ($groups as $group)
                @if (isset($group['url']))
                    <a href="{{ $group['url'] }}" class="menu-item" @if (request()->routeIs(...$group['match'])) aria-current="page" @endif>{{ $group['label'] }}</a>
                    @continue
                @endif
                <details class="mobile-group">
                    <summary class="menu-item">{{ $group['label'] }}</summary>
                    <ul class="pb-3">
                        @foreach ($group['columns'] as $column)
                            @if ($column['title'])
                                <li class="ust__baslik mt-3">{{ $column['title'] }}</li>
                            @endif
                            @foreach ($column['channels'] ?? [] as $ch)
                                <li>
                                    <a href="{{ route('site.channel', $ch['code']) }}" class="mobile-sub">
                                        @include('site.partials.channel-icon', ['ch' => $ch, 'size' => 'sm'])
                                        <span>{{ $ch['name'] }}</span>
                                    </a>
                                </li>
                            @endforeach
                            @foreach ($column['links'] ?? [] as [$label, $url])
                                <li><a href="{{ $url }}" class="mobile-sub">{{ $label }}</a></li>
                            @endforeach
                        @endforeach
                        @if ($group['footer'] ?? null)
                            <li><a href="{{ $group['footer'][1] }}" class="mobile-sub font-semibold ana-mavi">{{ $group['footer'][0] }} →</a></li>
                        @endif
                    </ul>
                </details>
            @endforeach
            <div class="mt-6 grid gap-3">
                @if ($loggedIn)
                    <a href="{{ url('/panel') }}" class="btn btn-primary w-full">{{ $t('Panele git', 'Open panel') }}</a>
                @else
                    <a href="{{ route('register') }}" class="btn btn-primary w-full">{{ $t('Ücretsiz dene', 'Try free') }}</a>
                    @if ($demoAvailable ?? false)
                        <a href="{{ route('demo') }}" class="btn btn-secondary w-full" rel="nofollow">{{ $t('Demo paneli gör', 'See the demo panel') }}</a>
                    @endif
                    <a href="{{ route('login') }}" class="btn btn-secondary w-full">{{ $t('Giriş yap', 'Log in') }}</a>
                @endif
            </div>
        </nav>
    </div>
</header>
