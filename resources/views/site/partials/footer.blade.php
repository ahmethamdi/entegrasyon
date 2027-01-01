{{--
    Alt bilgi: sayfanın kapanışı (1 Oca 2027, kullanıcı kararı).

    Kutu YOK, kenardan kenara iki kat: fotoğraf üstünde kapanış cümlesi ve ana
    düğme → marka kırmızısı zeminde büyük bağlantılar, e-posta, kanal logoları,
    ikincil bağlantılar, yasal satır → ekran genişliğinde logo işareti.

    KURAL: adres, şehir, ülke, telefon, saat ve işletmeci adı BURADA YOK;
    yasal bilgi künyede durur. Tek iletişim bilgisi e-postadır.

    Kapanış cümlesi `partials.cta`'dan gelir ($ctaTitle / $ctaText); sayfa
    vermediyse genel cümle yazılır. "Kart gerekmez" YALNIZ ücretsiz paket
    varsa söylenir. Kanal, çözüm, hizmet ve yasal listeler denetleyiciden.
--}}
@php
    $en = ($lang ?? 'tr') !== 'tr';
    $t = \App\Support\Site\SiteText::picker($lang ?? 'tr');
    $loggedIn = $isLoggedIn ?? false;
    $hasFree = collect($plans ?? [])->contains(fn ($p) => (float) $p['priceMonthly'] === 0.0);
    $email = config('site.contact_email');
    $legal = $legalPages ?? [];
    // Logosu olmayan kanal için boş kutu çizilmez; o kanala Entegrasyonlar'dan ulaşılır.
    $logos = array_values(array_filter($channels ?? [], fn ($c) => $c['available'] && ($c['icon'] ?? null)));

    $main = [
        [$t('Özellikler', 'Features'), route('site.features')],
        [$t('Entegrasyonlar', 'Integrations'), route('site.channels')],
        [$t('Fiyatlar', 'Pricing'), $en ? route('site.en.pricing') : route('site.pricing')],
        $en ? ['Documentation', route('site.en', 'docs')] : ['Hizmetler', route('site.services')],
        [$t('Blog', 'Blog'), route('site.blog')],
        [$t('İletişim', 'Contact'), route('site.contact')],
    ];

    $pairs = fn (array $items): array => array_map(fn ($i) => [$i['label'], $i['url']], $items);
    $rows = array_filter([
        $t('Çözümler', 'Solutions') => $pairs($en ? \App\Support\Site\Solutions::menu('en') : ($problemMenu ?? [])),
        $t('Hizmetler', 'Services') => $en ? [] : $pairs($serviceMenu ?? []),
        $t('Destek', 'Support') => [
            [$t('Kanal bağlama rehberleri', 'Channel guides (Turkish)'), route('site.help')],
            [$t('Sık sorulanlar', 'FAQ'), $en ? route('site.en', 'faq') : route('site.faq')],
            [$t('Belgeler (İngilizce)', 'Getting started'), $en ? route('site.en', 'getting-started') : route('site.en', 'docs')],
            [$t('Sürüm notları (İngilizce)', 'Changelog'), route('site.en', 'changelog')],
        ],
        $t('Şirket', 'Company') => [
            [$t('Hakkımızda', 'About'), route('site.about')],
            [$t('Güvenlik ve KVKK', 'Security (Turkish)'), route('site.security')],
            [$t('Görüşme planla', 'Book a call'), route('site.contact', ['konu' => 'gorusme']).'#form'],
            ['34Devs', config('site.parent_url')],
        ],
    ]);
@endphp
<footer class="alt">
    <div class="alt__foto">
        <img src="{{ asset('images/site/ana/kapanis.webp') }}" alt="" width="1920" height="1080" loading="lazy" decoding="async">
        <div class="wrap alt__kapanis">
            <h2>@hasSection('kapanis_baslik')@yield('kapanis_baslik')@else{{ $t('Mağazalarını bugün tek panele topla.', 'Bring your stores into one panel today.') }}@endif</h2>
            <div>
                <p>@hasSection('kapanis_metin')@yield('kapanis_metin')@else{{ $hasFree ? $t('Ücretsiz paketle başla, kart bilgisi gerekmez.', 'Start on the free plan, no card required.') : $t('Hesabını aç, kanallarını bağla.', 'Sign up and connect your channels.') }}@endif</p>
                <div class="alt__dugmeler">
                    @if ($loggedIn)
                        <a href="{{ url('/panel') }}" class="btn btn-primary btn-lg">{{ $t('Panele git', 'Open panel') }}</a>
                    @else
                        <a href="{{ route('register') }}" class="btn btn-primary btn-lg">{{ $t('Ücretsiz dene', 'Try free') }}</a>
                        @if ($demoAvailable ?? false)
                            <a href="{{ route('demo') }}" class="btn btn-ghost-light btn-lg" rel="nofollow">{{ $t('Demo paneli gör', 'See the demo panel') }}</a>
                        @endif
                    @endif
                </div>
            </div>
        </div>
    </div>
    <div class="alt__zemin">
        <div class="wrap">
        <div class="alt__orta">
            <nav aria-label="{{ $t('Alt gezinme', 'Footer navigation') }}">
                <ul class="alt__ana">
                    @foreach ($main as [$label, $url])
                        <li>
                            <a href="{{ $url }}"><span>{{ $label }}</span>
                                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </nav>
            <div class="alt__iletisim">
                <p>{{ $t('Pazaryeri ve e-ticaret mağazalarının stok, sipariş, fiyat, kargo ve faturası tek panelde.', 'Stock, orders, prices, shipping and invoices of your marketplaces and online stores in one panel.') }}</p>
                <a href="mailto:{{ $email }}" class="alt__eposta">
                    @include('site.partials.icon', ['name' => 'mail'])
                    <span>{{ $email }}</span>
                </a>
            </div>
        </div>

        @if (count($logos))
            <ul class="alt__logolar" aria-label="{{ $t('Bağlanan kanallar', 'Supported channels') }}">
                @foreach ($logos as $ch)
                    <li>
                        <a href="{{ route('site.channel', $ch['code']) }}" title="{{ $ch['name'] }}">
                            <img src="{{ $ch['icon'] }}" alt="{{ $ch['name'] }}" width="40" height="40" loading="lazy" decoding="async">
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif

        <div class="alt__ikincil">
            @foreach ($rows as $heading => $links)
                <nav aria-labelledby="alt-{{ $loop->index }}">
                    <h3 id="alt-{{ $loop->index }}">{{ $heading }}</h3>
                    <ul>
                        @foreach ($links as [$label, $url])
                            <li><a href="{{ $url }}">{{ $label }}</a></li>
                        @endforeach
                    </ul>
                </nav>
            @endforeach
        </div>

        <div class="alt__yasal">
            <p>© {{ date('Y') }} 34Pazar</p>
            <ul>
                @foreach ($legal as $slug => $title)
                    <li><a href="{{ route('site.legal', $slug) }}">{{ $title }}</a></li>
                @endforeach
            </ul>
            {{-- Dil seçicinin yeri: `@push('dil-secici-alt')`. Boşken yer kaplamaz. --}}
            <div class="alt__dil">@stack('dil-secici-alt')</div>
        </div>

        </div>
        {{-- Gerçek logonun vektör hâli (public/images/34pazar-logo-beyaz.png'den). Süs: marka adı metinde zaten var. --}}
        <div class="alt__isaret" aria-hidden="true">
            <img src="{{ asset('images/site/ana/34pazar-isaret-beyaz.svg') }}" alt="" width="7832" height="1792" loading="lazy" decoding="async">
        </div>
    </div>
</footer>
