{{--
    /fiyatlar (TR) ve /en/pricing (EN) — paketler `$plans`'tan (plans tablosu); elle fiyat yok.

    KDV hakkında "dahil/hariç" BİLEREK yazılmaz: hukuki nitelik muhasebeciyle
    netleşmedi. Yazılan tek vergi cümlesi koddan doğrulanır (paketler
    partial'ı): Stripe ödeme oturumunda vergi ayarı yok, karttan çekilen
    tutar gösterilen tutardır (site sprint 1, 6 Kas 2026).

    Kota gerçeği (QuotaMetric, 24 Ekim 2026): paketler ürün, kanal,
    kullanıcı ve aylık e-fatura sayısıyla ayrılır; AI öneri hakkı yalnız
    özellik açıkken sayılır ve gösterilir. Özellikler bütün paketlerde
    aynıdır; tek fark kurulum yardımı ve iade (ücretli paketler).
    ADRES, ÜLKE, DESTEK SAATİ VE NUMARA BU SAYFADA YOK (kullanıcı kararı,
    1 Oca 2027): satın alma kararına yaramayan bilgi yazılmaz; onlar
    iletişim, künye ve yasal sayfalarda. Yardım isteyen iletişime gider.

    "Kanal sayısına göre kısıtlama yok" DENMEZ: paketlerin kanal sınırı var.

    YALNIZ DOĞRU OLAN YAZILIR (24 Ekim 2026 ayrıntılı sayfa):
      - Destek, kurulum ve iade: kullanıcı kararı, `config/site.php`.
      - Kanala özgü satırlar adaptör yeteneğinden doğrulandı (soru-cevap
        ve ortak etiket yalnız Trendyol; iade kaydı Trendyol + Hepsiburada).
      - Abonelik bitince: kiracı ücretsiz pakete düşer (EnforceQuota
        DEFAULT_PLAN_CODE), veri silinmez, stok/sipariş akışına kota dokunmaz.
      - Yedek, şifreli anahtar, KVKK: kaynaklar security.blade.php başında.
      - Çalışma süresi yüzdesi, müşteri sayısı, logo, yorum YAZILMAZ: ölçülmüş
        veri yok. Rakip adı geçmez.
--}}
@extends('site.layout')

@php
    $en = ($lang ?? 'tr') === 'en';
    $t = \App\Support\Site\SiteText::picker($lang ?? 'tr');

    $freePlan = collect($plans)->first(fn ($p) => (float) $p['priceMonthly'] === 0.0);
    $limit = fn (?int $v, string $unit): string => $v === null ? $t('sınırsız', 'unlimited')." {$unit}" : number_format($v, 0, ',', '.')." {$unit}";
    $count = fn (?int $v): string => $v === null ? $t('Sınırsız', 'Unlimited') : number_format($v, 0, ',', '.');
    $price = function (array $p) use ($t): string {
        $amount = (float) $p['priceMonthly'];
        if ($amount === 0.0) {
            return $t('Ücretsiz', 'Free');
        }
        $formatted = number_format($amount, floor($amount) === $amount ? 0 : 2, ',', '.');

        return ($p['currency'] ?? 'TRY') === 'TRY' ? $formatted.' ₺' : $formatted.' '.$p['currency'];
    };
    $isFree = fn (array $p): bool => (float) $p['priceMonthly'] === 0.0;

    $anyInvoice = collect($plans)->contains(fn ($p) => $p['hasInvoiceLimit'] ?? false);
    $anyUsers = collect($plans)->contains(fn ($p) => $p['hasUserLimit'] ?? false);
    $anyAi = collect($plans)->contains(fn ($p) => $p['showAi'] ?? false);

    $available = array_values(array_filter($channels, fn ($c) => $c['available']));

    $refundDays = (int) config('site.refund_days');
    $privacyUrl = route('site.legal', $en ? 'privacy' : 'gizlilik');

    // Ayrıntılı karşılaştırma. `null` = her pakette var; 'paid' = yalnız ücretli paketlerde.
    $groups = [
        $t('Stok ve senkron', 'Stock and sync') => [
            [$t('Tek stok: bir kanalda satılınca bütün kanallarda düşer', 'One stock count: a sale on one channel lowers it on all of them'), null],
            [$t('Kanal kontrolü: kanaldaki stok ve fiyat farkını bulur, onarır', 'Channel check: finds and repairs stock and price drift on the channel'), null],
            [$t('Sipariş sayısına sınır yok', 'No limit on orders'), null],
        ],
        $t('Sipariş', 'Orders') => [
            [$t('Bütün kanalların siparişi tek listede', 'Orders from every channel in one list'), null],
            [$t('Toplu işlem ve toplama listesi', 'Bulk actions and picking list'), null],
            [$t('Trendyol ortak kargo etiketi', 'Trendyol shared shipping label'), null],
            [$t('İade takibi (Trendyol, Hepsiburada)', 'Return tracking (Trendyol, Hepsiburada)'), null],
            [$t('Müşteri sorularını panelden cevaplama (Trendyol)', 'Answer customer questions from the panel (Trendyol)'), null],
        ],
        $t('Fiyat ve kampanya', 'Prices and campaigns') => [
            [$t('Kanal başına fiyat kuralı ve yuvarlama', 'Per-channel price rules and rounding'), null],
            [$t('Zarar koruması: maliyetin altındaki fiyat kanala gitmez', 'Loss guard: a price below cost is never sent'), null],
            [$t('Süreli kampanyalar', 'Scheduled campaigns'), null],
            [$t('Otomatik kur çevirisi (TCMB kuru, yurt dışı kanallar)', 'Automatic currency conversion (CBRT rate, international channels)'), null],
        ],
        $t('Ürün ve listeleme', 'Products and listings') => array_values(array_filter([
            [$t('Kanaldan ve CSV dosyasından ürün içe aktarma', 'Import products from a channel or a CSV file'), null],
            [$t('Set / paket ürün: stok içindeki ürünlerden hesaplanır, satışta onlardan düşer', 'Bundles: stock calculated from the products inside, deducted from them on sale'), null],
            [$t('Excel ile toplu fiyat ve stok düzenleme', 'Bulk price and stock editing in Excel'), null],
            [$t('Tedarikçi XML listesinden ürün, stok ve fiyat', 'Products, stock and prices from a supplier XML feed'), null],
            [$t('Pazaryerine ürün gönderme, kategori eşleme ve onay takibi', 'Publish products, map categories and track approval'), null],
            $anyAi ? [$t('AI ile başlık, açıklama, öznitelik ve kategori önerisi', 'AI suggestions for titles, descriptions, attributes and categories'), null] : null,
        ])),
        // Site sprint 1 · kargo ve e-fatura satırına doğrulama düzeyi
        // sertifikasyon kaydından eklenir (SiteProof), elle yazılmaz.
        $t('Kargo', 'Shipping') => [
            [$t('Takip numarasını kanala bildirme (destekleyen kanallarda)', 'Send tracking numbers to the channel (where supported)'), null],
            [$t('Yurtiçi ve Aras gönderisi, kendi sözleşmenle (WooCommerce siparişlerinde)', 'Yurtiçi and Aras shipments on your own contract (WooCommerce orders)'), null],
        ],
        $t('E-fatura', 'E-invoices') => [
            [$t('Kendi Nilvera hesabınla e-fatura ve e-arşiv', 'E-invoices and e-archive invoices with your own Nilvera account'), null],
            [$t('Fatura bilgisi Trendyol, Hepsiburada, n11 ve Shopify siparişinden okunur', 'Billing details read from Trendyol, Hepsiburada, n11 and Shopify orders'), null],
        ],
        $t('Ekip ve roller', 'Team and roles') => [
            [$t('Roller: sahip, yönetici, depo, salt okunur', 'Roles: owner, admin, warehouse, read-only'), null],
            [$t('E-postayla ekip daveti', 'Invite your team by email'), null],
        ],
        $t('Raporlar', 'Reports') => [
            [$t('Sipariş başına kâr ve katkı raporu', 'Profit and contribution per order'), null],
            [$t('Fazla satış koruması raporu', 'Overselling protection report'), null],
        ],
        $t('Destek ve kurulum', 'Support and setup') => [
            [$t('WhatsApp ve e-posta destek', 'WhatsApp and email support'), null],
            [$t('Her kanal için bağlama rehberi', 'A connection guide for every channel'), null],
            [$t('Kurulum ve ilk ürün aktarımı birlikte, ücretsiz', 'Free setup and first product import, done together'), 'paid'],
            [$t("İlk ödemeden {$refundDays} gün içinde tam iade", "Full refund within {$refundDays} days of your first payment"), 'paid'],
        ],
        $t('Güvenlik ve veri', 'Security and data') => [
            [$t('Kanal anahtarların şifreli saklanır', 'Channel keys are stored encrypted'), null],
            [$t('Veritabanı her gece şifreli yedeklenir', 'Encrypted database backup every night'), null],
            [$t('Fiyat ve stok listesini Excel olarak indirme', 'Download your price and stock list as Excel'), null],
            [$t('Abonelik bitince verilerin silinmez', 'Your data is not deleted when a subscription ends'), null],
        ],
    ];

    // Üç başlıkta toplanır; JSON-LD aynı soruların düz listesini alır.
    $faqGroups = [
        $t('Ödeme', 'Payment') => array_values(array_filter([
            $freePlan ? ['q' => $t('Kart bilgisi gerekiyor mu?', 'Do I need a card?'), 'a' => $t("{$freePlan['name']} paketle başlarken hayır. Kayıt formu ödeme bilgisi sormaz; {$limit($freePlan['productLimit'], 'ürün')} ve {$limit($freePlan['channelLimit'], 'kanal')} ile deneyebilirsin.", "Not on the free plan. Sign-up asks for no payment details; try it with {$limit($freePlan['productLimit'], 'products')} and {$limit($freePlan['channelLimit'], 'channel')}.")] : null,
            ['q' => $t('Yıllık ödemek zorunda mıyım?', 'Do I have to pay yearly?'), 'a' => $t('Hayır. Sayfadaki bütün fiyatlar aylıktır ve ücretli paketler aylık abonelikle çalışır. Yıllık peşin ödeme istenmez.', 'No. All prices on this page are monthly and paid plans are monthly subscriptions. No annual prepayment.')],
            ['q' => $t('Kurulum için ayrı ücret var mı?', 'Is there a setup fee?'), 'a' => $t('Hayır. Ücretli paketlerde ilk kanalı bağlamayı ve ilk ürün aktarımını seninle birlikte, ücretsiz yaparız. Ücretsiz pakette bağlama rehberleri ve destek her zaman açık.', 'No. On paid plans we connect your first channel and run the first product import with you, free of charge. On the free plan the connection guides and support are always available.')],
            ['q' => $t('Pazaryeri başına ek ücret var mı?', 'Do you charge per marketplace?'), 'a' => $t('Hayır. Bütün kanallar her pakette açık. Paket yalnız bağlayabileceğin mağaza sayısını belirler; hangi pazaryeri olduğu fark etmez.', 'No. Every channel is open on every plan. The plan only sets how many stores you can connect, whichever marketplaces they are.')],
            ['q' => $t('Kartım reddedildi, ne yapmalıyım?', 'My card was declined. What should I do?'), 'a' => $t('Türk bankaları bu ödemeyi yurt dışı alışveriş sayar ve çoğu kartta bu izin kapalı gelir. Bankanın mobil uygulamasından kartının yurt dışı ve internet alışverişi iznini açıp tekrar dene. Sorun sürerse iletişim sayfasından bize yaz.', "Turkish banks treat this payment as a foreign purchase; on many cards this is turned off by default. Turn on foreign and online purchases for your card in your bank's app and try again. If it still fails, write to us from the contact page.")],
        ])),
        $t('İptal ve iade', 'Cancellation and refunds') => [
            ['q' => $t('Memnun kalmazsam paramı geri alabilir miyim?', 'Can I get my money back?'), 'a' => $t("Evet. İlk ücretli ödemenden sonraki {$refundDays} gün içinde bize yazman yeter; ödediğin tutarın tamamını iade ederiz, paketin hemen ücretsiz plana geçer, verilerin silinmez. Bu güvence hesap başına bir kez, ilk ücretli abonelikte geçerlidir; sonrasında iade yerine iptal geçerlidir.", "Yes. Write to us within {$refundDays} days of your first paid payment and we refund the full amount; your account moves to the free plan right away and nothing is deleted. The guarantee applies once per account, on the first paid subscription; after that, cancellation applies instead of a refund.")],
            ['q' => $t('Aboneliğimi iptal edebilir miyim?', 'Can I cancel?'), 'a' => $t('Evet, istediğin zaman: panelde Abonelik → Ücretsiz plana geç. İptal, ödemesi yapılmış dönemin sonunda geçerli olur; o tarihe kadar paketini kullanmaya devam edersin.', 'Yes, any time: in the panel go to Subscription → Switch to free. Cancellation takes effect at the end of the paid period; you keep your plan until then.')],
            ['q' => $t('İptal edersem verilerime ne olur?', 'What happens to my data if I cancel?'), 'a' => $t('Hesabın silinmez, ücretsiz pakete geçer. Ürünlerin, siparişlerin ve ayarların durur; stok ve sipariş akışı kesilmez. Ücretsiz paketin sınırını aşan yeni ekleme yapılamaz. Hesabın tamamen kapatılmasını istersen bize yazman yeter.', 'Your account is not deleted; it moves to the free plan. Products, orders and settings stay, and stock and orders keep flowing. New additions beyond the free plan\'s limits are blocked. Write to us if you want the account closed entirely.')],
        ],
        $t('Paket sınırları', 'Plan limits') => array_values(array_filter([
            ['q' => $t('Ürün ve kanal sayısı neye göre hesaplanır?', 'How are products and channels counted?'), 'a' => $t('Kataloğundaki her ürün bir kez sayılır; aynı ürün kaç kanalda satılırsa satılsın. Bağladığın her mağaza bir kanaldır; iki ayrı Trendyol mağazası iki kanal sayılır.', 'Each product in your catalogue counts once, however many channels it sells on. Each connected store is one channel; two Trendyol stores count as two.')],
            $anyUsers ? ['q' => $t('Kullanıcı sayısı neye göre hesaplanır?', 'How are users counted?'), 'a' => $t('Hesap sahibi dahil, ekipteki her kişi bir kullanıcıdır. Gönderilmiş ama henüz kabul edilmemiş davet de yer tutar.', 'Everyone on the team, including the owner, is a user. A sent but not yet accepted invite also takes a seat.')] : null,
            ['q' => $t('Sınıra gelince ne olur?', 'What happens at a limit?'), 'a' => $t('Yeni ürün ekleyemez ya da yeni kanal bağlayamazsın; panel paketini yükseltmeni söyler. Sınır yeni ekleme anında uygulanır, mevcut stok ve sipariş akışı durmaz.', 'You cannot add new products or connect new channels; the panel asks you to upgrade. The limit applies when adding, and existing stock and orders keep flowing.')],
        ])),
    ];
    $faqs = array_merge(...array_values($faqGroups));

    /*
     * Paket seçici: seçenekler paketlerin KENDİ sınırlarından üretilir
     * (elle sayı yok). Her seçenek bir üst sınırdır; `null` = daha fazlası,
     * yalnız sınırsız paket varsa gösterilir. Seçim ilk uyan (en ucuz)
     * pakete düşer; `$plans` fiyata göre sıralı gelir.
     */
    $pickDims = array_values(array_filter([
        ['products', $t('En çok kaç ürünün olacak?', 'How many products at most?'), 'productLimit'],
        ['channels', $t('Kaç mağaza bağlayacaksın?', 'How many stores will you connect?'), 'channelLimit'],
        $anyUsers ? ['users', $t('Ekipte kaç kişi var?', 'How many people on your team?'), 'userLimit'] : null,
    ]));
    $pickOptions = function (string $key) use ($plans, $count, $t): array {
        $limits = collect($plans)->pluck($key);
        $options = $limits->filter(fn ($v) => $v !== null)->unique()->sort()->values()
            ->map(fn (int $v): array => [$v, $count($v)]);

        return ($limits->contains(null) ? $options->push([null, $t('Daha fazla', 'More')]) : $options)->all();
    };
    $pickPlans = collect($plans)->map(fn (array $p): array => [
        'code' => $p['code'], 'name' => $p['name'],
        'price' => $isFree($p) ? $t('Kart gerekmez', 'No card needed') : $price($p).' '.$t('/ ay', '/ month'),
        'products' => $p['productLimit'], 'channels' => $p['channelLimit'], 'users' => ($p['hasUserLimit'] ?? false) ? $p['userLimit'] : null,
    ])->values()->all();

    // Başlangıç seçimi: ikinci basamak (ilk ücretli paket); en küçük paket zaten ilk kartta.
    $pickStart = $pickPlans[1] ?? $pickPlans[0] ?? null;
    $tableCount = count($plans);

    $pricingTr = route('site.pricing');
    $pricingEn = route('site.en.pricing');
@endphp

@section('lang', $en ? 'en' : 'tr')
@section('og_locale', $en ? 'en_US' : 'tr_TR')
@section('title', $t('Fiyatlar: aylık paketler, bütün kanallar her pakette', 'Pricing: monthly plans, every channel on every plan'))
@section('description', $t('Aylık ödeme, taahhüt yok. Bütün kanallar her pakette; ücretli paketlerde ücretsiz kurulum ve tam iade süresi. Başlamak için kart gerekmez.', 'Monthly billing, no contract. Every channel on every plan; free setup and a full refund window on paid plans. No card needed to start.'))

@push('jsonld')
    <link rel="alternate" hreflang="tr" href="{{ $pricingTr }}">
    <link rel="alternate" hreflang="en" href="{{ $pricingEn }}">
    <link rel="alternate" hreflang="x-default" href="{{ $pricingTr }}">
    @include('site.partials.seo.software', ['plans' => $plans])
    @include('site.partials.seo.faq', ['faqs' => $faqs])
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home'), 'url' => $en ? route('site.en.home') : route('home')],
        ['name' => $t('Fiyatlar', 'Pricing'), 'url' => $en ? $pricingEn : $pricingTr],
    ]])
@endpush

@section('content')
    {{-- ═══════════════════════════════════════ GİRİŞ + PAKETLER --}}
    <section class="fk-blue" aria-labelledby="fiyat-h1">
        <div class="wrap grid items-center gap-10 pt-12 pb-10 lg:grid-cols-12 lg:gap-12 lg:pt-16 lg:pb-12">
            <div class="{{ count($plans) ? 'lg:col-span-7' : 'lg:col-span-12' }}">
                <h1 id="fiyat-h1" class="h-hero max-w-[18ch] fk-text-trust">{{ $t('Aylık paketler. Bütün kanallar her pakette.', 'Monthly plans. Every channel on every plan.') }}</h1>
                <p class="lead mt-5 max-w-[50ch]">{{ $t('Paketler yalnız sayıyla ayrılır: ürün, mağaza, kullanıcı ve e-fatura. Özellik için üst pakete geçmen gerekmez.', 'Plans differ only by numbers: products, stores, users and e-invoices. You never upgrade just to unlock a feature.') }}</p>
                <ul class="fk-checks fk-checks--row mt-7 font-semibold">
                    @if ($freePlan)
                        <li>{{ $t('Kart bilgisi olmadan başla', 'Start without a card') }}</li>
                    @endif
                    <li>{{ $t("{$refundDays} gün içinde tam iade", "Full refund within {$refundDays} days") }}</li>
                    <li>{{ $t('Taahhüt yok', 'No contract') }}</li>
                </ul>
            </div>

            @if (count($plans))
                <form class="fk-box fk-trust lg:col-span-5" data-pick aria-labelledby="secici-h2">
                    <h2 id="secici-h2" class="heading-3">{{ $t('Hangi paket sana yeter?', 'Which plan is enough for you?') }}</h2>
                    @foreach ($pickDims as [$dim, $question, $key])
                        <fieldset class="mt-4">
                            <legend class="mb-1.5 text-[0.9375rem]">{{ $question }}</legend>
                            <div class="fk-pick__row">
                                @foreach ($pickOptions($key) as [$value, $label])
                                    <label><input type="radio" name="{{ $dim }}" value="{{ $value ?? 'max' }}" @checked($loop->index === min(1, $loop->count - 1))>{{ $label }}</label>
                                @endforeach
                            </div>
                        </fieldset>
                    @endforeach
                    <p class="mt-6 flex flex-wrap items-baseline justify-between gap-x-4 border-t border-white/25 pt-4" role="status">
                        <span class="w-full text-[0.9375rem]">{{ $t('Sana yeten paket', 'The plan that fits') }}</span>
                        <span class="text-2xl font-bold [font-family:var(--font-display)] text-white" data-pick-name>{{ $pickStart['name'] }}</span>
                        <span class="text-lg font-semibold tabular-nums text-white" data-pick-price>{{ $pickStart['price'] }}</span>
                    </p>
                </form>
            @endif
        </div>

        <div class="wrap pb-14 lg:pb-20" id="paketler" aria-label="{{ $t('Paketler', 'Plans') }}">
            @include('site.partials.plans', ['plans' => $plans, 'isLoggedIn' => $isLoggedIn, 'lang' => $lang ?? 'tr'])
        </div>
    </section>

    {{-- ═══════════════════════════════════════ GÜVENCE --}}
    <section class="section" aria-labelledby="guven-h2">
        <div class="wrap">
            <h2 id="guven-h2" class="heading-2 max-w-[22ch]">{{ $t('Başlaması kolay, bırakması da', 'Easy to start, easy to leave') }}</h2>
            <div class="mt-8 grid gap-4 lg:grid-cols-12">
                <div class="fk-box fk-yellow flex flex-col justify-between gap-8 lg:col-span-5">
                    <p class="price text-[clamp(4.5rem,3rem+6vw,7.5rem)]" aria-hidden="true">{{ $refundDays }}<span class="ml-2 text-[0.3em]">{{ $t('gün', 'days') }}</span></p>
                    <div>
                        <h3 class="heading-3">{{ $t("{$refundDays} gün içinde tam iade", "Full refund within {$refundDays} days") }}</h3>
                        <p class="mt-2 text-ink-2">{{ $t('İlk ödemenden sonra vazgeçersen ödediğinin tamamını geri alırsın. Hesabın silinmez, ücretsiz pakete geçer.', 'Change your mind after your first payment and you get all of it back. Your account is not deleted, it moves to the free plan.') }}</p>
                    </div>
                </div>
                <div class="fk-box fk-trust grid gap-8 !pb-0 md:grid-cols-2 md:!pr-0 lg:col-span-7">
                    <div class="pb-2 md:pb-10">
                        <h3 class="heading-3">{{ $t('Kurulumu birlikte yaparız', 'We set it up with you') }}</h3>
                        <p class="mt-2">{{ $t('Ücretli paketlerde ilk kanalını birlikte bağlar, ilk ürün aktarımını birlikte yaparız. Ayrı kurulum ücreti yok.', 'On paid plans we connect your first channel and run the first product import with you. No setup fee.') }}</p>
                        <p class="mt-5"><a href="{{ route('site.contact', ['konu' => 'gorusme']) }}#form" class="fk-link">{{ $t('Görüşme planla', 'Book a call') }}</a></p>
                    </div>
                    <div class="relative h-56 md:h-auto md:min-h-72">
                        <img src="{{ asset('images/site/fiyat-kanal/bagla/trendyol.webp') }}" alt="{{ $t('Panelde kanal bağlama ekranı: kanal seçimi ve bağlantı bilgileri', 'Connect a channel in the panel: channel choice and connection details') }}" width="768" height="620" class="fk-screen absolute top-0 left-0 w-[34rem]" loading="lazy" decoding="async">
                    </div>
                </div>
                <div class="fk-box fk-green lg:col-span-6">
                    <h3 class="heading-3">{{ $t('Aylık öde, istediğin ay çık', 'Pay monthly, leave any month') }}</h3>
                    <p class="mt-2 text-ink-2">{{ $t('Yıllık peşin lisans yok. Paketini istediğin ay büyütür, küçültür ya da iptal edersin; ödediğin dönemin sonuna kadar kullanırsın.', 'No annual upfront licence. Move up, move down or cancel whenever you like and keep using it until the end of the paid period.') }}</p>
                </div>
                <div class="fk-box border border-line lg:col-span-6">
                    <h3 class="heading-3">{{ $t('Verin korunur', 'Your data is protected') }}</h3>
                    <p class="mt-2 muted">{{ $t('Kanal anahtarların şifreli saklanır, veritabanı her gece şifreli yedeklenir. Kartın Stripe sayfasında alınır, bize gelmez.', 'Channel keys are stored encrypted and the database is backed up, encrypted, every night. Your card is taken on Stripe\'s page and never reaches us.') }}
                        <a href="{{ route('site.security') }}" class="fk-link">{{ $t('Güvenlik ve KVKK', 'Security and privacy') }}</a></p>
                </div>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ BÜTÜN KANALLAR --}}
    @if (count($available))
        <section class="bg-soft py-12 lg:py-16" aria-labelledby="kanallar-h2">
            <div class="wrap grid gap-8 lg:grid-cols-12">
                <div class="lg:col-span-4">
                    <h2 id="kanallar-h2" class="heading-2">{{ $t('Bütün kanallar, her pakette', 'Every channel, on every plan') }}</h2>
                    <p class="mt-4 muted">{{ $t('Hangi paketi seçersen seç hepsi açık. Paket yalnız kaç mağaza bağlayacağını belirler.', 'Whichever plan you choose, all of them are open. The plan only sets how many stores you connect.') }}</p>
                </div>
                <div class="lg:col-span-8">
                    @include('site.partials.channel-list', ['endLink' => [route('site.channels'), $t('Hangi kanalda ne yönetilir?', 'What works on which channel?')], 'channels' => $available, 'mini' => true, 'lang' => $lang ?? 'tr'])
                </div>
            </div>
        </section>
    @endif

    {{-- ═══════════════════════════════════════ AYRINTILI KARŞILAŞTIRMA --}}
    {{-- Telefonda display:grid tablo anlamını düşürür; roller bu yüzden açık yazılı. --}}
    @if ($tableCount)
        <section class="section" aria-labelledby="karsilastir-h2">
            <div class="wrap">
                <h2 id="karsilastir-h2" class="heading-2">{{ $t('Paketleri ayrıntılı karşılaştır', 'Compare plans in detail') }}</h2>
                <p class="lead mt-4 max-w-[60ch]">{{ $t('Fark sayılarda ve ücretli paketlerdeki kurulum ile iadede. Geri kalan her şey bütün paketlerde aynı.', 'The difference is in the numbers, plus setup help and refunds on paid plans. Everything else is the same on every plan.') }}</p>
                <table class="fk-cmp mt-8" role="table" style="--fk-cols: {{ $tableCount }}">
                    <caption class="sr-only">{{ $t('Paketlerin aylık fiyatı, sınırları ve özellikleri', 'Monthly price, limits and features of each plan') }}</caption>
                    <thead role="rowgroup">
                        <tr role="row">
                            <td class="fk-cmp__corner" role="cell"></td>
                            @foreach ($plans as $plan)
                                <th scope="col" role="columnheader">{{ $plan['name'] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @php
                            $numberRows = array_filter([
                                [$t('Aylık fiyat', 'Monthly price'), fn (array $p): string => $price($p)],
                                [$t('Ürün', 'Products'), fn (array $p): string => $count($p['productLimit'])],
                                [$t('Kanal (mağaza)', 'Channels (stores)'), fn (array $p): string => $count($p['channelLimit'])],
                                $anyUsers ? [$t('Kullanıcı', 'Users'), fn (array $p): ?string => ($p['hasUserLimit'] ?? false) ? $count($p['userLimit']) : null] : null,
                                $anyInvoice ? [$t('E-fatura / ay (Nilvera)', 'E-invoices / month (Nilvera)'), fn (array $p): ?string => ($p['hasInvoiceLimit'] ?? false) ? $count($p['invoiceLimit']) : null] : null,
                                $anyAi ? [$t('AI önerisi / ay', 'AI suggestions / month'), fn (array $p): ?string => ($p['showAi'] ?? false) ? $count($p['aiLimit']) : null] : null,
                            ]);
                        @endphp
                        @foreach ($numberRows as [$label, $value])
                            <tr role="row" class="fk-cmp__num">
                                <th scope="row">{{ $label }}</th>
                                @foreach ($plans as $plan)
                                    <td role="cell">@if ($value($plan) !== null){{ $value($plan) }}@else<span class="fk-none" aria-hidden="true"></span><span class="sr-only">{{ $t('Yok', 'Not included') }}</span>@endif</td>
                                @endforeach
                            </tr>
                        @endforeach
                        @foreach ($groups as $group => $rows)
                            <tr role="row" class="fk-cmp__group">
                                <th scope="colgroup" role="columnheader" colspan="{{ $tableCount + 1 }}">{{ $group }}</th>
                            </tr>
                            @foreach ($rows as [$feature, $scope])
                                <tr role="row" @class(['fk-cmp__all' => $scope === null])>
                                    <th scope="row">{{ $feature }}</th>
                                    @foreach ($plans as $plan)
                                        <td role="cell">
                                            @if ($scope === null || ! $isFree($plan))
                                                <span class="fk-tick" aria-hidden="true"></span><span class="sr-only">{{ $t('Var', 'Included') }}</span>
                                            @else
                                                <span class="fk-none" aria-hidden="true"></span><span class="sr-only">{{ $t('Yok', 'Not included') }}</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    {{-- ═══════════════════════════════════════ SSS --}}
    <section class="section fk-blue" aria-labelledby="fiyat-sss">
        <div class="wrap grid gap-10 lg:grid-cols-12">
            <div class="lg:col-span-4">
                <div class="lg:sticky lg:top-24">
                    <h2 id="fiyat-sss" class="heading-2">{{ $t('Fiyat soruları', 'Pricing questions') }}</h2>
                    <p class="mt-4 muted">{{ $t('Cevabını burada bulamadıysan sor, paketi birlikte seçelim.', 'If your answer is not here, ask us and we will pick the plan together.') }}</p>
                    <a href="{{ route('site.contact') }}" class="btn btn-secondary mt-5">{{ $t('Bize yaz', 'Contact us') }}</a>
                    <ul class="mt-8 grid gap-2 text-[0.9375rem]">
                        <li><a href="{{ route('site.legal', 'kullanim-kosullari') }}" class="fk-link">{{ $t('Kullanım koşulları', 'Terms of use (Turkish)') }}</a></li>
                        <li><a href="{{ route('site.legal', 'mesafeli-satis') }}" class="fk-link">{{ $t('Mesafeli hizmet sözleşmesi', 'Distance service contract (Turkish)') }}</a></li>
                        <li><a href="{{ $privacyUrl }}" class="fk-link">{{ $t('Gizlilik ve KVKK aydınlatma metni', 'Privacy notice (GDPR and KVKK)') }}</a></li>
                    </ul>
                </div>
            </div>
            <div class="grid gap-4 lg:col-span-8">
                @foreach ($faqGroups as $group => $items)
                    <div class="fk-faq rounded-2xl bg-white px-5 pt-5 pb-1 sm:px-7 sm:pt-6">
                        <h3 class="heading-3 fk-text-trust">{{ $group }}</h3>
                        <div class="mt-3">@include('site.partials.faq', ['faqs' => $items])</div>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    @include('site.partials.cta', ['lang' => $lang ?? 'tr'])

    @if (count($plans))
        {{-- Seçici JS'siz de okunur: ilk seçenekler ve en küçük paket sunucudan gelir. --}}
        <script>
            (() => {
                const form = document.querySelector('[data-pick]');
                const plans = @json($pickPlans);
                const need = (name) => {
                    const value = form.querySelector(`[name="${name}"]:checked`)?.value;
                    return value === 'max' ? Infinity : Number(value ?? 0);
                };
                const pick = (mark) => {
                    const fits = (p) => ['products', 'channels', 'users'].every((k) => p[k] === null || p[k] >= need(k));
                    const plan = plans.find(fits) ?? plans[plans.length - 1];
                    form.querySelector('[data-pick-name]').textContent = plan.name;
                    form.querySelector('[data-pick-price]').textContent = plan.price;
                    document.querySelectorAll('[data-plan]').forEach((el) => {
                        el.dataset.picked = mark && el.dataset.plan === plan.code ? 'true' : 'false';
                    });
                };
                form.addEventListener('change', () => pick(true));
                form.addEventListener('submit', (event) => event.preventDefault());
                pick(false);
            })();
        </script>
    @endif
@endsection
