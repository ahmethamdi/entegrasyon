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
    $abroadCodes = ['amazon', 'ebay', 'etsy', 'otto', 'kaufland', 'temu'];
    $turkey = $shown->filter(fn ($c) => $c['marketplace'] && ! in_array($c['code'], $abroadCodes, true))->values()->all();
    $stores = $shown->filter(fn ($c) => ! $c['marketplace'] && ! ($c['erp'] ?? false))->values()->all();
    $links = fn (array $items): array => array_map(fn ($i) => [$i['label'], $i['url'], $i['hint'] ?? '', $i['icon'] ?? null], $items);
    $serviceIcons = ['kurulum-ve-veri-tasima' => 'upload', 'shopify-magaza-kurulumu' => 'store', 'woocommerce-magaza-ve-entegrasyon' => 'store', 'egitim' => 'people'];
    $demo = ($demoAvailable ?? false) && ! $loggedIn;
    $tools = \App\Support\Site\Landing::menu($lang);

    $groups = [
        'ozellikler' => [
            'label' => $t('Özellikler', 'Features', 'Funktionen'),
            'match' => ['solution', 'features'],
            'columns' => [
                ['title' => $t('Panelde yaptıkların', 'What you do in the panel', 'Ihre Arbeit im Panel'), 'links' => $links($solutionMenu ?? []), 'wide' => true],
                ['title' => $t('İşine göre', 'By task', 'Nach Aufgabe'), 'links' => array_map(fn ($i) => [$i['label'], $i['url'], '', null], $problemMenu ?? [])],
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
            'columns' => array_values(array_filter([['title' => $tr ? 'Rehberler' : null, 'links' => $tr ? [
                ['Kanal bağlama rehberleri', route('site.help'), 'Her kanal için adım adım anlatım', 'link'],
                ['Sık sorulanlar', $u('faq'), 'Kısa cevaplar', 'question'],
                ['Blog', route('site.blog'), 'E-ticaret ve pazaryeri yazıları', 'pen'],
                ['Belgeler', route('site.en.docs'), 'Panel ekranlarının tek tek anlatımı', 'book'],
                ['Sürüm notları', route('site.en.changelog'), 'Panele son eklenenler', 'calendar'],
            ] : [
                [$t('', 'Getting started', 'Erste Schritte'), $u('getting-started'), $t('', 'From sign-up to your first sync', 'Vom Konto bis zum ersten Abgleich'), 'upload'],
                [$t('', 'Documentation', 'Dokumentation'), $u('docs'), $t('', 'Every screen of the panel', 'Alle Bereiche des Panels'), 'book'],
                [$t('', 'FAQ', 'Häufige Fragen'), $u('faq'), $t('', 'Short answers', 'Kurz beantwortet'), 'question'],
                [$t('', 'Changelog', 'Neuerungen'), $u('changelog'), $t('', 'What we added recently', 'Was zuletzt dazukam'), 'calendar'],
            ]],
                // Hesaplama araçları ve sözlük yalnız Türkçe (`Landing::menu`).
                ['title' => 'Ücretsiz araçlar', 'links' => array_map(fn ($i) => [...$i, null], $tools)],
            ], fn ($c) => $c['links'] !== [])),
        ],
        'kurumsal' => [
            'label' => $t('Kurumsal', 'Company', 'Unternehmen'),
            'match' => ['about', 'contact', 'security', 'services', 'service'],
            'columns' => [
                ['title' => '34Pazar', 'links' => [
                    [$t('Hakkımızda', 'About us', 'Über uns'), $u('about'), $t('34Pazar\'ı kim yapıyor', 'Who builds 34Pazar', 'Wer hinter 34Pazar steht'), 'people'],
                    [$t('Güvenlik ve KVKK', 'Security and privacy', 'Sicherheit und Datenschutz'), $u('security'), $t('Verin nerede, nasıl korunuyor', 'Where your data is and how it is protected', 'Wo Ihre Daten liegen und wie sie geschützt sind'), 'shield'],
                    [$t('İletişim', 'Contact', 'Kontakt'), $u('contact'), $t('Bize yaz', 'Write to us', 'Schreiben Sie uns'), 'mail'],
                    [$t('Görüşme planla', 'Book a call', 'Gespräch vereinbaren'), $u('contact', null, ['konu' => 'gorusme']).'#form', $t('Paneli birlikte gezelim', 'See the panel with us', 'Wir zeigen Ihnen das Panel'), 'calendar'],
                ]],
                ['title' => $t('Hizmetler', 'Services', 'Leistungen'), 'links' => $links(array_map(fn ($i) => [...$i, 'icon' => $serviceIcons[$i['slug']] ?? 'link'], $serviceMenu ?? [])), 'wide' => true],
            ],
            'footer' => [$t('Bütün hizmetler', 'All services', 'Alle Leistungen'), $u('services')],
        ],
    ];
    // Menünün sağındaki kart: fotoğraf ve tek çağrı. Demo kapalıysa kart fiyatlara gider.
    $promos = [
        'ozellikler' => $demo
            ? [$t('Paneli içeriden gör', 'See the panel from inside', 'Das Panel von innen sehen'), $t('Örnek mağazayla dolu, kayıt istemez.', 'Filled with a sample store, no sign-up.', 'Mit Beispielshop gefüllt, ohne Anmeldung.'), route('demo'), $t('Demo paneli aç', 'Open the demo panel', 'Demo-Panel öffnen')]
            : [$t('Bütün özellikler her pakette', 'Every feature in every plan', 'Alle Funktionen in jedem Tarif'), $t('Paketler yalnız sayıyla ayrılır.', 'Plans differ only by volume.', 'Die Tarife unterscheiden sich nur in den Mengen.'), $u('pricing'), $t('Paketleri gör', 'See the plans', 'Tarife ansehen')],
        'entegrasyonlar' => [$t('Kanalın listede yok mu?', 'Channel not on the list?', 'Ihr Kanal fehlt?'), $t('Hangisi olduğunu yaz, sana dönelim.', 'Tell us which one and we will get back to you.', 'Schreiben Sie uns, welcher es ist.'), $u('contact'), $t('Bize yaz', 'Write to us', 'Schreiben Sie uns')],
        'kaynaklar' => [$t('Takıldığın yerde yanındayız', 'We help when you get stuck', 'Wir helfen, wenn Sie nicht weiterkommen'), $t('Paneli birlikte gezelim, sorularını cevaplayalım.', 'Walk through the panel with us and ask anything.', 'Wir zeigen Ihnen das Panel und beantworten Ihre Fragen.'), $u('contact', null, ['konu' => 'gorusme']).'#form', $t('Görüşme planla', 'Book a call', 'Gespräch vereinbaren')],
        'kurumsal' => [$t('Kurulumu birlikte yapalım', 'We set it up with you', 'Wir richten es mit Ihnen ein'), $t('Kanallarını bağlar, ürünlerini aktarırız.', 'We connect your channels and import your products.', 'Wir verbinden Ihre Kanäle und übernehmen Ihre Produkte.'), $u('services'), $t('Hizmetleri gör', 'See the services', 'Leistungen ansehen')],
    ];
    // TR'de yardım ve blog sayfalarının `SiteUrl` anahtarı yok; menüde "Kaynaklar" yanar.
    $isCurrent = fn (array $match): bool => in_array($sitePage, $match, true)
        || (in_array('faq', $match, true) && request()->routeIs('site.blog', 'site.blog.show', 'site.help', 'site.help.*'));
@endphp
@if ($demo)
    {{-- En üst şerit: bütünü demo panele gider (kullanıcı kararı, 1 Oca 2027). Telefon ya da adres taşımaz. --}}
    <a href="{{ route('demo') }}" class="ust-serit" rel="nofollow">
        <span class="ust-serit__not">{{ $t('Kayıt olmadan dene:', 'Try it without signing up:', 'Ohne Anmeldung testen:') }}</span>
        <strong>{{ $t('Demo paneli aç', 'Open the demo panel', 'Demo-Panel öffnen') }}</strong>
        <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
    </a>
@endif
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
                            <div class="wrap ust__panel">
                                <div>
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
                                                @foreach ($column['links'] ?? [] as [$label, $url, $hint, $icon])
                                                    <li>
                                                        <a href="{{ $url }}" class="mega-link">
                                                            @if ($icon)
                                                                <span class="ust__ikon">@include('site.partials.icon', ['name' => $icon])</span>
                                                            @endif
                                                            <span class="grid">
                                                                <span class="font-semibold text-ink">{{ $label }}</span>
                                                                @if ($hint !== '')
                                                                    <span class="text-sm muted">{{ $hint }}</span>
                                                                @endif
                                                            </span>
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
                                @php [$promoTitle, $promoText, $promoUrl, $promoCta] = $promos[$key]; @endphp
                                <a href="{{ $promoUrl }}" class="ust__kart" @if ($promoUrl === route('demo')) rel="nofollow" @endif>
                                    <img src="{{ asset("images/site/ana/menu-{$key}.webp") }}" alt="" width="640" height="400" loading="lazy" decoding="async">
                                    <span class="ust__kart-baslik">{{ $promoTitle }}</span>
                                    <span class="text-sm muted">{{ $promoText }}</span>
                                    <span class="ust__kart-cagri">{{ $promoCta }} <span aria-hidden="true">→</span></span>
                                </a>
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
