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
    Dil seçici üstte `@stack('dil-secici')`, telefonda menünün başında.
    Blog ve yardım kılavuzu yalnız Türkçe: EN/DE menüde YER ALMAZ.
--}}
@php
    $tr = $lang === 'tr';
    $loggedIn = $isLoggedIn ?? false;
    $t = \App\Support\Site\SiteText::picker($lang);

    // Logosu olmayan kanal menüde kesik çizgili boş kutuyla durmaz; Entegrasyonlar sayfasında listelenir.
    $shown = collect($channels ?? [])->filter(fn ($c) => $c['available'] && ($c['icon'] ?? null));
    $byCode = $shown->keyBy('code');
    $pick = fn (array $codes) => collect($codes)->map(fn ($c) => $byCode->get($c))->filter()->values()->all();
    $abroadCodes = ['amazon', 'ebay', 'etsy', 'otto', 'kaufland'];
    $turkey = $shown->filter(fn ($c) => $c['marketplace'] && ! in_array($c['code'], $abroadCodes, true))->values()->all();
    $stores = $shown->filter(fn ($c) => ! $c['marketplace'] && ! ($c['erp'] ?? false))->values()->all();
    $links = fn (array $items): array => array_map(fn ($i) => [$i['label'], $i['url'], $i['hint'] ?? ''], $items);

    $groups = [
        'ozellikler' => [
            'label' => $t('Özellikler', 'Features', 'Funktionen'),
            'match' => ['solution', 'features'],
            'columns' => [
                ['title' => $t('Panelde yaptıkların', 'What you do in the panel', 'Ihre Arbeit im Panel'), 'links' => $links($solutionMenu ?? []), 'wide' => true],
                ['title' => $t('İşine göre', 'By task', 'Nach Aufgabe'), 'links' => array_map(fn ($i) => [$i['label'], $i['url'], ''], $problemMenu ?? [])],
            ],
            'footer' => [$t('Bütün özellikler', 'All features', 'Alle Funktionen'), $u('features')],
        ],
        'entegrasyonlar' => [
            'label' => $t('Entegrasyonlar', 'Integrations', 'Integrationen'),
            'match' => ['channel', 'channels'],
            'columns' => array_values(array_filter([
                ['title' => $t('Türkiye pazaryerleri', 'Marketplaces in Turkey', 'Marktplätze in der Türkei'), 'channels' => $turkey],
                ['title' => $t('Yurtdışı pazaryerleri', 'International marketplaces', 'Internationale Marktplätze'), 'channels' => $pick($abroadCodes)],
                ['title' => $t('E-ticaret siteleri', 'Online stores', 'Onlineshops'), 'channels' => $stores],
            ], fn ($c) => $c['channels'] !== [])),
            'footer' => [$t('Bütün entegrasyonlar', 'All integrations', 'Alle Integrationen'), $u('channels')],
        ],
        'fiyatlar' => ['label' => $t('Fiyatlar', 'Pricing', 'Preise'), 'url' => $u('pricing'), 'match' => ['pricing']],
        'kaynaklar' => [
            'label' => $t('Kaynaklar', 'Resources', 'Ressourcen'),
            'match' => ['faq', 'docs', 'changelog', 'getting-started'],
            'columns' => [['title' => null, 'links' => $tr ? [
                ['Kanal bağlama rehberleri', route('site.help'), 'Her kanal için adım adım anlatım'],
                ['Sık sorulanlar', $u('faq'), 'Kısa cevaplar'],
                ['Blog', route('site.blog'), 'E-ticaret ve pazaryeri yazıları'],
                ['Belgeler (İngilizce)', route('site.en.docs'), 'Panel ekranlarının tek tek anlatımı'],
                ['Sürüm notları (İngilizce)', route('site.en.changelog'), 'Panele son eklenenler'],
            ] : [
                [$t('', 'Getting started', 'Erste Schritte'), $u('getting-started'), $t('', 'From sign-up to your first sync', 'Vom Konto bis zum ersten Abgleich')],
                [$t('', 'Documentation', 'Dokumentation'), $u('docs'), $t('', 'Every screen of the panel', 'Alle Bereiche des Panels')],
                [$t('', 'FAQ', 'Häufige Fragen'), $u('faq'), $t('', 'Short answers', 'Kurz beantwortet')],
                [$t('', 'Changelog', 'Neuerungen'), $u('changelog'), $t('', 'What we added recently', 'Was zuletzt dazukam')],
            ]]],
        ],
        'kurumsal' => [
            'label' => $t('Kurumsal', 'Company', 'Unternehmen'),
            'match' => ['about', 'contact', 'security', 'services', 'service'],
            'columns' => [
                ['title' => '34Pazar', 'links' => [
                    [$t('Hakkımızda', 'About us', 'Über uns'), $u('about'), $t('34Pazar\'ı kim yapıyor', 'Who builds 34Pazar', 'Wer hinter 34Pazar steht')],
                    [$t('Güvenlik ve KVKK', 'Security and privacy', 'Sicherheit und Datenschutz'), $u('security'), $t('Verin nerede, nasıl korunuyor', 'Where your data is and how it is protected', 'Wo Ihre Daten liegen und wie sie geschützt sind')],
                    [$t('İletişim', 'Contact', 'Kontakt'), $u('contact'), $t('Bize yaz', 'Write to us', 'Schreiben Sie uns')],
                    [$t('Görüşme planla', 'Book a call', 'Gespräch vereinbaren'), $u('contact', null, ['konu' => 'gorusme']).'#form', $t('Paneli birlikte gezelim', 'See the panel with us', 'Wir zeigen Ihnen das Panel')],
                ]],
                ['title' => $t('Hizmetler', 'Services', 'Leistungen'), 'links' => $links($serviceMenu ?? []), 'wide' => true],
            ],
            'footer' => [$t('Bütün hizmetler', 'All services', 'Alle Leistungen'), $u('services')],
        ],
    ];
    // TR'de yardım ve blog sayfalarının `SiteUrl` anahtarı yok; menüde "Kaynaklar" yanar.
    $isCurrent = fn (array $match): bool => in_array($sitePage, $match, true)
        || (in_array('faq', $match, true) && request()->routeIs('site.blog', 'site.blog.show', 'site.help', 'site.help.*'));
@endphp
<header class="site-header ust">
    <div class="wrap ust__sira">
        <a href="{{ $u('home') }}" class="inline-flex min-h-11 shrink-0 items-center" aria-label="{{ $t('34Pazar ana sayfa', '34Pazar home', '34Pazar Startseite') }}">
            <img src="{{ asset('images/34pazar-logo.png') }}" alt="34Pazar" width="600" height="137" class="h-7 w-auto">
        </a>

        <nav aria-label="{{ $t('Ana gezinme', 'Main navigation', 'Hauptnavigation') }}" class="ust__gezinme">
            {{-- Almanca adlar uzun: aralık daralır, yoksa düğme sayfa kenarını aşar. --}}
            <ul @class(['!gap-4 max-xl:!gap-2.5 max-xl:[&_.ust\_\_oge]:!text-[0.9375rem]' => $lang === 'de'])>
                @foreach ($groups as $key => $group)
                    @php $current = $isCurrent($group['match']); @endphp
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
                                                        <a href="{{ $u('channel', $ch['code']) }}" class="mega-link">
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
                <a href="{{ url('/panel') }}" class="btn btn-primary btn-sm">{{ $t('Panele git', 'Open panel', 'Panel öffnen') }}</a>
            @else
                <a href="{{ route('login') }}" class="nav-link ust__giris">{{ $t('Giriş yap', 'Log in', 'Anmelden') }}</a>
                <a href="{{ route('register') }}" class="btn btn-primary btn-sm">{{ $t('Ücretsiz dene', 'Try free', 'Kostenlos testen') }}</a>
            @endif

            <button type="button" class="ust__dugme" aria-expanded="false" aria-controls="mobil-menu" aria-label="{{ $t('Menüyü aç', 'Open menu', 'Menü öffnen') }}" data-label-open="{{ $t('Menüyü aç', 'Open menu', 'Menü öffnen') }}" data-label-close="{{ $t('Menüyü kapat', 'Close menu', 'Menü schließen') }}" data-menu-button>
                <svg data-icon-open width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                <svg data-icon-close hidden width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            </button>
        </div>
    </div>

    <div id="mobil-menu" class="mobile-menu ust__mobil" hidden>
        <nav aria-label="{{ $t('Mobil gezinme', 'Mobile navigation', 'Mobile Navigation') }}" class="wrap pt-2 pb-6">
            @foreach ($groups as $group)
                @if (isset($group['url']))
                    <a href="{{ $group['url'] }}" class="menu-item" @if ($isCurrent($group['match'])) aria-current="page" @endif>{{ $group['label'] }}</a>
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
                                    <a href="{{ $u('channel', $ch['code']) }}" class="mobile-sub">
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
            @include('site.partials.dil-secici', ['class' => 'dil--mobil'])
            <div class="mt-6 grid gap-3">
                @if ($loggedIn)
                    <a href="{{ url('/panel') }}" class="btn btn-primary w-full">{{ $t('Panele git', 'Open panel', 'Panel öffnen') }}</a>
                @else
                    <a href="{{ route('register') }}" class="btn btn-primary w-full">{{ $t('Ücretsiz dene', 'Try free', 'Kostenlos testen') }}</a>
                    @if ($demoAvailable ?? false)
                        <a href="{{ route('demo') }}" class="btn btn-secondary w-full" rel="nofollow">{{ $t('Demo paneli gör', 'See the demo panel', 'Demo-Panel ansehen') }}</a>
                    @endif
                    <a href="{{ route('login') }}" class="btn btn-secondary w-full">{{ $t('Giriş yap', 'Log in', 'Anmelden') }}</a>
                @endif
            </div>
        </nav>
    </div>
</header>
