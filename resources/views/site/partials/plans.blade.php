{{--
    Paket kartları — ana sayfa ve /fiyatlar ortak kullanır.

    DEĞİŞMEZ KURAL — FİYAT ELLE YAZILMAZ: her rakam `$plans`'tan
    (plans tablosu) gelir. Sitede elle fiyat dursaydı panel ile ayrışır,
    satıcı sitede gördüğünden farklı bir fiyatla karşılaşırdı.

    Biçim: sunucu fiyatı "1499.00" METNİ olarak verir (decimal sütun);
    Türk okur "1.499 ₺" bekler, kuruş yoksa ",00" gürültüdür. 0 →
    "Ücretsiz", null limit → "Sınırsız" (PlanSeeder sözleşmesi). TRY
    dışı para biriminde simge uydurulmaz, kod yazılır.

    "Profesyonel" için "en çok tercih edilen" DENMEZ — bunu gösteren
    veri yok. Yerine kimin için olduğunu söyleyen nötr bir not.

    Paketler ürün, kanal, kullanıcı ve aylık fatura sayısıyla ayrılır
    (QuotaMetric); AI öneri hakkı yalnız özellik açıkken görünür (S8).
    Bir limit satırı yalnız planın limitlerinde anahtar varsa basılır.
    Paket adı ve sayı biçimi sayfanın dilinde (`SiteText`).
--}}
@php
    $loggedIn = $isLoggedIn ?? false;
    $site = \App\Support\Site\SiteText::class;
    $t = \App\Support\Site\SiteText::picker($lang);
    $href = $loggedIn ? url('/billing') : route('register');
    // Notlar RAKAM İÇERMEZ: limit veritabanında değişince not yalan kalmasın.
    $notes = [
        'free' => $t('Denemek için', 'To try it out', 'Zum Ausprobieren'),
        'starter' => $t('Yeni başlayanlar için', 'For new sellers', 'Für den Einstieg'),
        'pro' => $t('Büyüyen satıcılar için', 'For growing sellers', 'Für wachsende Händler'),
        'business' => $t('Büyük kataloglar için', 'For large catalogues', 'Für große Kataloge'),
    ];
    $highlight = 'pro';

    $isFree = fn (array $p): bool => (float) $p['priceMonthly'] === 0.0;
    $price = function (array $p) use ($isFree, $t, $site, $lang): string {
        if ($isFree($p)) {
            return $t('Ücretsiz', 'Free', 'Kostenlos');
        }

        return $site::money($p['priceMonthly'], $p['currency'] ?? 'TRY', $lang);
    };
    $count = fn (?int $v): string => $v === null ? $t('Sınırsız', 'Unlimited', 'Unbegrenzt') : $site::number($v, $lang);
    $cta = fn (array $p): string => $loggedIn ? $t('Paketleri gör', 'See plans', 'Tarife ansehen') : ($isFree($p) ? $t('Ücretsiz başla', 'Start free', 'Kostenlos starten') : $t('Hesap aç', 'Sign up', 'Konto erstellen'));

    // Pakete dahil olanlar — yalnız GERÇEKTE verilenler (24 Eki 2026
    // kullanıcı kararları: destek her gün, kurulum ve iade ücretli pakette).
    $refundDays = (int) config('site.refund_days');
    $perks = function (array $p) use ($isFree, $t, $refundDays): array {
        $list = [
            $t('Bütün kanallar ve bütün özellikler', 'Every channel and every feature', 'Alle Kanäle und alle Funktionen'),
            $t('WhatsApp ve e-posta destek', 'WhatsApp and email support', 'Support per WhatsApp und E-Mail'),
        ];
        if (! $isFree($p)) {
            $list[] = $t('Kurulum ve ilk ürün aktarımı birlikte, ücretsiz', 'Free setup and first product import, done together', 'Einrichtung und erster Produktimport gemeinsam, kostenlos');
            $list[] = $t("İlk ödemeden {$refundDays} gün içinde tam iade", "Full refund within {$refundDays} days of your first payment", "Volle Erstattung innerhalb von {$refundDays} Tagen nach der ersten Zahlung");
        }

        return $list;
    };
@endphp

@if (count($plans))
    {{-- Sütun sınıfı sabit metin: Tailwind yalnız dosyada yazılı sınıfı derler. --}}
    @php $cols = [1 => 'xl:grid-cols-1', 2 => 'xl:grid-cols-2', 3 => 'xl:grid-cols-3'][count($plans)] ?? 'xl:grid-cols-4'; @endphp
    <ul class="fk-plans grid gap-4 sm:grid-cols-2 {{ $cols }}">
        @foreach ($plans as $plan)
            @php
                $hi = $plan['code'] === $highlight;
                $limits = array_filter([
                    [$t('Ürün', 'Products', 'Produkte'), $count($plan['productLimit'])],
                    [$t('Kanal (mağaza)', 'Channels (stores)', 'Kanäle (Shops)'), $count($plan['channelLimit'])],
                    ($plan['hasUserLimit'] ?? false) ? [$t('Kullanıcı', 'Users', 'Benutzer'), $count($plan['userLimit'])] : null,
                    ($plan['hasInvoiceLimit'] ?? false) ? [$t('E-fatura / ay', 'E-invoices / month', 'E-Rechnungen / Monat'), $count($plan['invoiceLimit'])] : null,
                    ($plan['showAi'] ?? false) ? [$t('AI önerisi / ay', 'AI suggestions / month', 'KI-Vorschläge / Monat'), $count($plan['aiLimit'])] : null,
                ]);
            @endphp
            <li class="plan-card fk-plan {{ $hi ? 'fk-plan--hi' : '' }}">
                <div data-plan="{{ $plan['code'] }}">
                    <h3 class="heading-3">{{ $plan['name'] }}</h3>
                    <p class="mt-1 text-sm {{ $hi ? 'font-semibold fk-text-trust' : 'muted' }}">{{ $notes[$plan['code']] ?? '' }}</p>
                </div>

                <p class="mt-5 flex flex-wrap items-baseline gap-x-2">
                    <span class="price text-[2.375rem]">{{ $price($plan) }}</span>
                    @unless ($isFree($plan))
                        <span class="text-sm muted">{{ $t('/ ay', '/ month', '/ Monat') }}</span>
                    @endunless
                </p>
                <p class="mt-1.5 text-sm muted">{{ $isFree($plan) ? $t('Kart bilgisi gerekmez', 'No card required', 'Keine Karte nötig') : $t('Aylık ödeme, yıllık peşin yok', 'Billed monthly, no contract', 'Monatliche Zahlung, keine Vertragsbindung') }}</p>

                <a href="{{ $href }}" class="btn {{ $hi ? 'btn-primary' : 'btn-secondary' }} mt-5 w-full">
                    {{ $cta($plan) }}<span class="sr-only">: {{ $plan['name'] }} {{ $t('paketi', 'plan', 'Tarif') }}</span>
                </a>

                <dl class="fk-plan__limits mt-5">
                    @foreach ($limits as [$label, $value])
                        <div>
                            <dt class="text-[0.9375rem] muted">{{ $label }}</dt>
                            <dd>{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>

                <ul class="fk-checks mt-5 border-t border-line pt-5 text-sm">
                    @foreach ($perks($plan) as $perk)
                        <li>{{ $perk }}</li>
                    @endforeach
                </ul>
            </li>
        @endforeach
    </ul>
    {{--
        Site sprint 1 · VERGİ: Stripe ödeme oturumunda vergi ayarı YOK
        (`StripePaymentGateway::priceData` — tax_rates / automatic_tax
        gönderilmez), yani karttan çekilen tutar gösterilen tutardır. "KDV
        dahil/hariç" hukuki niteliği muhasebeciyle netleşmeden YAZILMAZ.
        E-FATURA: hak satırı paket kotasıdır; Nilvera bağlantısının durumu
        sertifikasyon kaydından (`SiteProof`), elle yazılmaz.
    --}}
    @php
        $invoiceStatus = app(\App\Support\Site\SiteProof::class)->service('Nilvera e-fatura');
        $showInvoiceNote = $invoiceStatus !== null
            && $invoiceStatus !== \App\Domain\Channels\Certification\CertificationStatus::PRODUCTION_VERIFIED
            && collect($plans)->contains(fn ($p) => $p['hasInvoiceLimit'] ?? false);
    @endphp
    <ul class="mt-5 grid gap-1 text-sm muted">
        <li>{{ $t('Gösterilen tutar, kartından her ay çekilen tutarın tamamıdır; ödeme sırasında üzerine ayrıca vergi eklenmez.', 'The price shown is the full amount charged to your card each month; no tax is added at checkout.', 'Der angezeigte Preis ist der volle Betrag, der monatlich von Ihrer Karte abgebucht wird. Beim Bezahlen kommt keine Steuer hinzu.') }}</li>
        @if ($showInvoiceNote)
            <li>{{ $t('E-fatura hakkı: faturalar Nilvera bağlantısıyla 34Pazar panelinden kesilir.', 'E-invoice allowance: invoices are issued from the 34Pazar panel through the Nilvera connection.', 'Kontingent für E-Rechnungen: Die Belege stellen Sie im 34Pazar-Panel über die Verbindung mit Nilvera aus.') }}</li>
        @endif
    </ul>
@endif
