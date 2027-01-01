{{--
    /guvenlik — Güvenlik ve KVKK (6 Kas 2026 · site sprint 1).

    KURAL: YALNIZ kodda ya da altyapıda DOĞRULANAN olgu yazılır; her
    maddenin kaynağı yanındaki yorumda. Doğrulanamayan şey (sertifika,
    sızma testi, çalışma süresi yüzdesi, otomatik hesap silme, tam veri
    dışa aktarma) YAZILMAZ — kodda yok.

    Kaynaklar (6 Kas 2026'da bakıldı):
      sunucu      whois 212.227.142.108 → IONOS SE, country DE; RUNBOOK.md
      gece yedeği routes/console.php (backup:offsite 02:00 UTC, backup:verify
                  Pazar 02:40), Support/Backup/OffsiteBackup.php (age şifreleme),
                  RetentionPolicy.php (7 gün + 4 hafta + 6 ay), RUNBOOK §2.1
                  (IONOS Object Storage eu-central-3 Berlin), YEDEK-GERI-YUKLEME.md
      kasa        Domain/Channels/Support/CredentialVault.php (Laravel Crypt,
                  config/app.php cipher AES-256-CBC; "hiçbir koşulda loglanmaz")
      maskeleme   Support/Logging/PayloadRedactor.php, Support/Privacy/PersonalDataMask.php
                  (IngestInboxMessage gövdeyi saklamadan önce maskeler)
      kiracı      Support/Tenancy/BelongsToTenant.php (global scope, bağlam yoksa
                  istisna), tests/Feature/Tenancy/TenantScopeContractTest + TenantIsolationTest
      yetki       Identity/Enums/TenantRole.php, `tenant.can` (RoutePermissions; tabloda
                  olmayan rota 403)
      yazma izni  ADR-010 (yeni bağlantıda ürün/fiyat/stok gönderimi kapalı başlar)
      HTTPS       AppServiceProvider (üretimde URL::forceScheme('https'))
      ödeme       BillingController → Stripe Checkout; kart bize gelmez (gizlilik 2.4)
      bot kalkanı Support/Security/FormShield.php (kayıt + iletişim formu)
      sayaç       Support/Analytics/VisitStats.php (çerez yok, IP saklanmaz, 90 gün)
      dışa aktarma rotası products.bulk-edit.export (Excel fiyat/stok listesi)
--}}
@extends('site.layout')

@php
    $t = \App\Support\Site\SiteText::picker($lang ?? 'tr');
    $facts = [
        'yedek' => [
            ['Sunucu Almanya\'da', '34Pazar, IONOS\'un Almanya\'daki sunucusunda çalışır. Veritabanı da aynı sunucudadır.'],
            ['Her gece şifreli yedek', 'Veritabanının tam yedeği her gece alınır, sunucudan çıkmadan önce şifrelenir ve sunucudan ayrı bir veri merkezinde (IONOS, Berlin) saklanır. Son 7 gün, son 4 hafta ve son 6 ayın birer yedeği tutulur.'],
            ['Geri yükleme her hafta denenir', 'Her Pazar en yeni yedek otomatik olarak geçici bir veritabanına açılır ve kontrol edilir. Yedeğin alındığını değil, geri açılabildiğini sınar.'],
        ],
        'anahtar' => [
            ['Şifreli saklanır', 'Pazaryeri ve mağaza bağlantısı için girdiğin API anahtarları ve gizli anahtarlar veritabanına şifrelenerek (AES-256) yazılır ve panelde bir daha gösterilmez.'],
            ['Kayıtlara yazılmaz', 'Kanala giden isteklerin kayıtlarında anahtarlar ve gizli değerler maskelenir; bir hata mesajının içinde geçse bile.'],
            ['Kanala yazma izni senin elinde', 'Yeni bağlantıda ürün gönderme, fiyat ve stok gönderimi kapalı başlar. Bağlantı kurmak kanala tek bir şey yazmaz; izinleri kanal kanal sen açarsın.'],
        ],
        'ekip' => [
            ['Her firma ayrı', 'Firma verileri veritabanında firma kimliğiyle ayrılır; uygulama okurken otomatik olarak yalnız senin firmanı süzer, firma bağlamı yoksa okumayı reddeder. Bu ayrım her kod değişikliğinde otomatik testlerle denetlenir.'],
            ['Roller', 'Ekibe davet ettiğin kişiye sahip, yönetici, depo ya da salt okunur rolü verirsin. Yetkisi olmayan ekran açılmaz.'],
            ['Bağlantı şifreli', 'Site ve panel HTTPS üzerinden sunulur; uygulama canlı ortamda bütün bağlantıları HTTPS olarak üretir.'],
            ['Kart bilgisi bizde değil', 'Ödeme Stripe\'ın ödeme sayfasında alınır; kart bilgilerin sunucumuza gelmez.'],
        ],
        'kvkk' => [
            ['Alıcı bilgisi saklanmaz', 'Kanallardan gelen siparişlerde alıcının adı, telefonu, e-postası ve adresi sipariş kaydında tutulmaz; ham bildirimler saklanmadan önce bu alanlar maskelenir.'],
            ['Çerezsiz ziyaret sayacı', 'Sitede analitik çerezi ya da üçüncü taraf takip aracı yok. Ziyaretler yalnız günlük toplam olarak sayılır; IP adresi saklanmaz, kayıtlar 90 gün sonra silinir.'],
            ['Bot kalkanı', 'Kayıt ve iletişim formları otomatik doldurulan sahte gönderimlere karşı korunur; başkasının e-posta adresine bizim adımıza posta gitmesin diye.'],
            ['Fiyat ve stok listen senin', 'Fiyat ve stok listeni panelden istediğin zaman Excel olarak indirirsin.'],
        ],
    ];
@endphp

@section('title', 'Güvenlik ve KVKK')
@section('description', '34Pazar verini nasıl korur: sunucu Almanya\'da, her gece şifreli yedek, kanal anahtarları şifreli, her firma ayrı, alıcı kişisel verisi saklanmaz.')

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => 'Ana sayfa', 'url' => route('home')],
        ['name' => 'Güvenlik ve KVKK', 'url' => route('site.security')],
    ]])
@endpush

@section('content')
    {{-- ═══════════════════════════════════════ GİRİŞ + özet kutusu --}}
    <section class="zemin zemin-mavi" aria-labelledby="guvenlik-h1">
        <div class="wrap grid items-center gap-10 pt-12 pb-12 lg:grid-cols-12 lg:gap-16 lg:pt-16 lg:pb-16">
            <div class="lg:col-span-6">
                <h1 id="guvenlik-h1" class="oz-baslik">Güvenlik ve KVKK</h1>
                <p class="lead mt-5">Mağazanın anahtarları, siparişlerin ve ekibin 34Pazar'da nasıl korunuyor, tek sayfada. Burada yalnız üründe ve sunucuda uygulanan önlemler yazar.</p>
                <p class="mt-7 flex flex-wrap gap-x-6 gap-y-3">
                    <a href="#anahtarlar" class="mavi-bag">Kanal anahtarları</a>
                    <a href="#yedekler" class="mavi-bag">Yedekler</a>
                    <a href="#ekip" class="mavi-bag">Ekip ve yetki</a>
                    <a href="#kisisel-veri" class="mavi-bag">Kişisel veri</a>
                </p>
            </div>
            <div class="kutu-mavi kutu-ic lg:col-span-6">
                <ul class="onay-liste gap-5 text-lg font-semibold leading-snug">
                    <li>Kanal anahtarların AES-256 ile şifrelenir</li>
                    <li>Her gece şifreli yedek alınır, her hafta geri yükleme denenir</li>
                    <li>Alıcının adı, telefonu ve adresi sipariş kaydında tutulmaz</li>
                    <li>Kart bilgilerin Stripe'ta kalır, bize gelmez</li>
                </ul>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ ANAHTARLAR: izin anahtarlarının gerçek ekranı --}}
    <section id="anahtarlar" class="section oz-capa" aria-labelledby="g-anahtar">
        <div class="wrap">
            <h2 id="g-anahtar" class="heading-2">Kanal anahtarların</h2>
            <div class="mt-8 grid items-center gap-10 lg:grid-cols-12 lg:gap-14">
                <dl class="grid gap-7 lg:col-span-5">
                    @foreach ($facts['anahtar'] as [$title, $body])
                        <div>
                            <dt class="heading-3 mavi-yazi">{{ $title }}</dt>
                            <dd class="mt-2 muted">{{ $body }}</dd>
                        </div>
                    @endforeach
                </dl>
                <div class="sahne sahne--sag zemin-yesil lg:col-span-7">
                    @include('site.partials.kadraj', ['ad' => 'kanal', 'class' => 'max-h-[28rem]', 'alt' => 'Kanallar ekranı: her kanal için ürün, fiyat ve stok gönderme izinleri ayrı anahtarlarda'])
                </div>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ YEDEK: dolu mavi kutu --}}
    <section id="yedekler" class="oz-capa" aria-labelledby="g-yedek">
        <div class="wrap">
            <div class="kutu-mavi kutu-ic">
                <h2 id="g-yedek" class="oz-baslik oz-baslik--orta max-w-[18ch]">Verin nerede duruyor, nasıl yedekleniyor?</h2>
                <dl class="mt-10 grid gap-8 lg:grid-cols-3 lg:gap-10">
                    @foreach ($facts['yedek'] as [$title, $body])
                        <div class="border-t border-white/40 pt-5">
                            <dt class="heading-3 text-white">{{ $title }}</dt>
                            <dd class="acik mt-2">{{ $body }}</dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ EKİP --}}
    <section id="ekip" class="section oz-capa" aria-labelledby="g-ekip">
        <div class="wrap">
            <div class="sahne sahne--alt zemin-mavi grid gap-8 lg:grid-cols-12 lg:gap-12">
                <div class="lg:col-span-4 lg:pb-12">
                    <h2 id="g-ekip" class="heading-2">Hesabın ve ekibin</h2>
                    <p class="mt-4">Ekibindeki herkese işine göre rol verirsin; herkes yalnız kendi işine ait ekranı açar.</p>
                </div>
                <div class="sahne__ic lg:col-span-8">
                    @include('site.partials.kadraj', ['ad' => 'ekip', 'class' => 'kadraj--altsiz max-h-[24rem]', 'alt' => 'Ekip ekranı: üyeler ve rolleri'])
                </div>
            </div>
            <dl class="mt-10 grid gap-x-10 gap-y-8 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ($facts['ekip'] as [$title, $body])
                    <div>
                        <dt class="heading-3">{{ $title }}</dt>
                        <dd class="mt-2 text-[0.9375rem] muted">{{ $body }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ KİŞİSEL VERİ --}}
    <section id="kisisel-veri" class="section zemin zemin-yesil oz-capa" aria-labelledby="g-kvkk">
        <div class="wrap grid gap-10 lg:grid-cols-12 lg:gap-16">
            <div class="lg:col-span-4">
                <h2 id="g-kvkk" class="heading-2">Kişisel veriler, KVKK ve GDPR</h2>
                <p class="mt-4">Hangi veriyi neden işlediğimiz, ne kadar sakladığımız ve haklarını nasıl kullanacağın <a href="{{ route('site.legal', 'gizlilik') }}" class="mavi-bag">gizlilik ve KVKK aydınlatma metninde</a> yazar.</p>
                <p class="mt-4">Sorun için <a href="{{ route('site.contact', ['konu' => 'destek']) }}#form" class="mavi-bag">bize yaz</a>.</p>
            </div>
            <dl class="grid gap-4 sm:grid-cols-2 lg:col-span-8">
                @foreach ($facts['kvkk'] as [$title, $body])
                    <div class="rounded-2xl bg-white p-6">
                        <dt class="heading-3">{{ $title }}</dt>
                        <dd class="mt-2 muted">{{ $body }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>
    </section>

    @include('site.partials.cta')
@endsection
