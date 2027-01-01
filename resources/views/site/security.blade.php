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
      yazma izni  ADR-010 (yeni bağlantıda ürün/fiyat/stok gönderimi kapalı başlar;
                  istisna Shopify: ShopifyOAuthController::grantInstallWrites)
      HTTPS       AppServiceProvider (üretimde URL::forceScheme('https'))
      ödeme       BillingController → Stripe Checkout; kart bize gelmez (gizlilik 2.4)
      bot kalkanı Support/Security/FormShield.php (kayıt + iletişim formu)
      sayaç       Support/Analytics/VisitStats.php (çerez yok, IP saklanmaz, 90 gün)
      dışa aktarma rotası products.bulk-edit.export (Excel fiyat/stok listesi)
--}}
@extends('site.layout')

@php
    $t = \App\Support\Site\SiteText::picker($lang);
    $facts = [
        'yedek' => [
            [$t('Sunucu Almanya\'da', 'Servers in Germany', 'Server in Deutschland'), $t('34Pazar, IONOS\'un Almanya\'daki sunucusunda çalışır. Veritabanı da aynı sunucudadır.', '34Pazar runs on an IONOS server in Germany. The database is on the same server.', '34Pazar läuft auf einem Server von IONOS in Deutschland. Dort liegt auch die Datenbank.')],
            [$t('Her gece şifreli yedek', 'Encrypted backup every night', 'Jede Nacht ein verschlüsseltes Backup'), $t('Veritabanının tam yedeği her gece alınır, sunucudan çıkmadan önce şifrelenir ve sunucudan ayrı bir veri merkezinde (IONOS, Berlin) saklanır. Son 7 gün, son 4 hafta ve son 6 ayın birer yedeği tutulur.', 'A full database backup is taken every night, encrypted before it leaves the server and kept in a separate data centre (IONOS, Berlin). We keep one backup each for the last 7 days, 4 weeks and 6 months.', 'Jede Nacht wird die gesamte Datenbank gesichert, vor dem Verlassen des Servers verschlüsselt und in einem anderen Rechenzentrum (IONOS, Berlin) aufbewahrt. Wir behalten je ein Backup der letzten 7 Tage, 4 Wochen und 6 Monate.')],
            [$t('Geri yükleme her hafta denenir', 'Restores are tested every week', 'Die Wiederherstellung wird wöchentlich geprüft'), $t('Her Pazar en yeni yedek otomatik olarak geçici bir veritabanına açılır ve kontrol edilir. Böylece yedeğin gerçekten geri açıldığını biliriz.', 'Every Sunday the latest backup is restored into a temporary database and checked automatically, so we know it really opens.', 'Jeden Sonntag wird das neueste Backup automatisch in eine temporäre Datenbank eingespielt und geprüft. So wissen wir, dass es sich wirklich wiederherstellen lässt.')],
        ],
        'anahtar' => [
            [$t('Şifreli saklanır', 'Stored encrypted', 'Verschlüsselt gespeichert'), $t('Pazaryeri ve mağaza bağlantısı için girdiğin API anahtarları ve gizli anahtarlar veritabanına şifrelenerek (AES-256) yazılır ve panelde bir daha gösterilmez.', 'The API keys and secrets you enter for marketplaces and stores are written to the database encrypted (AES-256) and never shown in the panel again.', 'API-Schlüssel und geheime Schlüssel für Marktplätze und Shops werden verschlüsselt (AES-256) in der Datenbank abgelegt und im Panel nicht wieder angezeigt.')],
            [$t('Kayıtlara yazılmaz', 'Kept out of logs', 'Nicht in Protokollen'), $t('Kanala giden isteklerin kayıtlarında anahtarlar ve gizli değerler maskelenir; bir hata mesajının içinde geçse bile.', 'Keys and secrets are masked in our request logs, even when they appear inside an error message.', 'In den Protokollen der Anfragen werden Schlüssel und geheime Werte maskiert, auch wenn sie in einer Fehlermeldung vorkommen.')],
            [$t('Kanala yazma izni senin elinde', 'You decide what is sent', 'Sie bestimmen, was gesendet wird'), $t('Yeni bağlantıda ürün, fiyat ve stok gönderimi kapalı başlar; izinleri kanal kanal sen açarsın. Shopify\'da stok ve fiyat bağlantıyla birlikte açılır, istediğin an kapatırsın.', 'On a new connection, sending products, prices and stock starts off, and you turn it on channel by channel. On Shopify, stock and price start on with the connection; you can turn them off at any time.', 'Bei einer neuen Verbindung ist das Senden von Produkten, Preisen und Bestand ausgeschaltet, Sie schalten es je Kanal ein. Bei Shopify sind Bestand und Preis von Anfang an eingeschaltet, Sie können sie jederzeit ausschalten.')],
        ],
        'ekip' => [
            [$t('Her firma ayrı', 'Every company kept apart', 'Jede Firma getrennt'), $t('Firma verileri veritabanında firma kimliğiyle ayrılır; uygulama yalnız senin firmanı okur, firma bilgisi yoksa okumayı reddeder. Bu ayrım her kod değişikliğinde otomatik testlerle denetlenir.', 'Data is separated by company in the database; the app reads only your company and refuses to read when no company is set. Automated tests check this on every code change.', 'Die Daten sind in der Datenbank nach Firmen getrennt. Die Anwendung liest nur Ihre Firma und verweigert den Zugriff, wenn keine Firma gesetzt ist. Automatische Tests prüfen das bei jeder Codeänderung.')],
            [$t('Roller', 'Roles', 'Rollen'), $t('Ekibe davet ettiğin kişiye sahip, yönetici, depo ya da salt okunur rolü verirsin. Yetkisi olmayan ekran açılmaz.', 'You give each person you invite a role: owner, admin, warehouse or read only. Screens outside their role do not open.', 'Eingeladene Personen erhalten eine Rolle: Inhaber, Verwaltung, Lager oder nur Lesen. Ansichten ohne Berechtigung öffnen sich nicht.')],
            [$t('Bağlantı şifreli', 'Encrypted connection', 'Verschlüsselte Verbindung'), $t('Site ve panel HTTPS üzerinden sunulur; uygulama canlı ortamda bütün bağlantıları HTTPS olarak üretir.', 'The website and the panel are served over HTTPS, and every link the app creates in production uses HTTPS.', 'Website und Panel werden über HTTPS ausgeliefert, auch alle Links der Anwendung verwenden HTTPS.')],
            [$t('Kart bilgisi bizde değil', 'We never see your card', 'Keine Kartendaten bei uns'), $t('Ödeme Stripe\'ın ödeme sayfasında alınır; kart bilgilerin sunucumuza gelmez.', 'You pay on Stripe\'s own payment page; your card details never reach our server.', 'Sie zahlen auf der Zahlungsseite von Stripe. Ihre Kartendaten erreichen unseren Server nicht.')],
        ],
        'kvkk' => [
            [$t('Alıcı bilgisi saklanmaz', 'No buyer details stored', 'Keine Käuferdaten gespeichert'), $t('Kanallardan gelen siparişlerde alıcının adı, telefonu, e-postası ve adresi sipariş kaydında tutulmaz; ham bildirimler saklanmadan önce bu alanlar maskelenir.', 'The buyer\'s name, phone number, email and address are not kept with the order. These fields are masked before incoming notifications are stored.', 'Name, Telefonnummer, E-Mail und Adresse des Käufers werden nicht in der Bestellung gespeichert. In eingehenden Meldungen werden diese Felder vor dem Speichern maskiert.')],
            [$t('Çerezsiz ziyaret sayacı', 'Visitor count without cookies', 'Besucherzählung ohne Cookies'), $t('Sitede analitik çerezi ya da üçüncü taraf takip aracı yok. Ziyaretler yalnız günlük toplam olarak sayılır; IP adresi saklanmaz, kayıtlar 90 gün sonra silinir.', 'There are no analytics cookies or third-party trackers on this site. Visits are counted as daily totals only; IP addresses are not stored and records are deleted after 90 days.', 'Diese Website nutzt keine Analyse-Cookies und keine Tracker von Dritten. Besuche werden nur als Tagessumme gezählt, IP-Adressen nicht gespeichert und die Einträge nach 90 Tagen gelöscht.')],
            [$t('Bot kalkanı', 'Protection against bots', 'Schutz vor Bots'), $t('Kayıt ve iletişim formları otomatik doldurulan sahte gönderimlere karşı korunur. Böylece başkasının e-posta adresine bizim adımıza posta gitmez.', 'Sign-up and contact forms are protected against automated fake submissions, so nobody else\'s address receives mail in our name.', 'Registrierung und Kontaktformular sind gegen automatische Einsendungen geschützt. So gehen keine E-Mails in unserem Namen an fremde Adressen.')],
            [$t('Fiyat ve stok listen senin', 'Your price and stock list is yours', 'Ihre Preis- und Bestandsliste gehört Ihnen'), $t('Fiyat ve stok listeni panelden istediğin zaman Excel olarak indirirsin.', 'Download your price and stock list from the panel as an Excel file whenever you like.', 'Sie laden Ihre Preis- und Bestandsliste jederzeit als Excel-Datei aus dem Panel herunter.')],
        ],
    ];
@endphp

@section('title', $t('Güvenlik ve KVKK', 'Security and privacy', 'Sicherheit und Datenschutz'))
@section('description', $t('34Pazar verini nasıl korur: sunucu Almanya\'da, her gece şifreli yedek, kanal anahtarları şifreli, her firma ayrı, alıcı kişisel verisi saklanmaz.', 'How 34Pazar protects your data: servers in Germany, encrypted nightly backups, encrypted channel keys, companies kept apart, no buyer details stored.', 'So schützt 34Pazar Ihre Daten: Server in Deutschland, jede Nacht ein verschlüsseltes Backup, verschlüsselte Schlüssel, getrennte Firmen, keine Käuferdaten.'))

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home', 'Startseite'), 'url' => $u('home')],
        ['name' => $t('Güvenlik ve KVKK', 'Security', 'Sicherheit'), 'url' => $u('security')],
    ]])
@endpush

@section('content')
    {{-- ═══════════════════════════════════════ GİRİŞ + özet kutusu --}}
    <section class="zemin zemin-mavi" aria-labelledby="guvenlik-h1">
        <div class="wrap grid items-center gap-10 pt-12 pb-12 lg:grid-cols-12 lg:gap-16 lg:pt-16 lg:pb-16">
            <div class="lg:col-span-6">
                <h1 id="guvenlik-h1" class="oz-baslik">{{ $t('Güvenlik ve KVKK', 'Security and privacy', 'Sicherheit und Datenschutz') }}</h1>
                <p class="lead mt-5">{{ $t('Mağazanın anahtarları, siparişlerin ve ekibin 34Pazar\'da nasıl korunuyor, tek sayfada. Burada yalnız üründe ve sunucuda uygulanan önlemler yazar.', 'How your store keys, orders and team are protected in 34Pazar, on one page. Everything listed here is in place today.', 'Wie Ihre Schlüssel, Bestellungen und Ihr Team bei 34Pazar geschützt sind, auf einer Seite. Hier steht nur, was bereits umgesetzt ist.') }}</p>
                <p class="mt-7 flex flex-wrap gap-x-6 gap-y-3">
                    <a href="#anahtarlar" class="mavi-bag">{{ $t('Kanal anahtarları', 'Channel keys', 'Schlüssel') }}</a>
                    <a href="#yedekler" class="mavi-bag">{{ $t('Yedekler', 'Backups', 'Backups') }}</a>
                    <a href="#ekip" class="mavi-bag">{{ $t('Ekip ve yetki', 'Team and roles', 'Team und Rollen') }}</a>
                    <a href="#kisisel-veri" class="mavi-bag">{{ $t('Kişisel veri', 'Personal data', 'Personenbezogene Daten') }}</a>
                </p>
            </div>
            <div class="kutu-mavi kutu-ic lg:col-span-6">
                <ul class="onay-liste gap-5 text-lg font-semibold leading-snug">
                    <li>{{ $t('Kanal anahtarların AES-256 ile şifrelenir', 'Your channel keys are encrypted with AES-256', 'Ihre Schlüssel werden mit AES-256 verschlüsselt') }}</li>
                    <li>{{ $t('Her gece şifreli yedek alınır, her hafta geri yükleme denenir', 'Encrypted backup every night, restore test every week', 'Jede Nacht ein verschlüsseltes Backup, jede Woche ein Wiederherstellungstest') }}</li>
                    <li>{{ $t('Alıcının adı, telefonu ve adresi sipariş kaydında tutulmaz', 'Buyer names, phone numbers and addresses are not kept with orders', 'Name, Telefon und Adresse des Käufers stehen nicht in der Bestellung') }}</li>
                    <li>{{ $t('Kart bilgilerin Stripe\'ta kalır, bize gelmez', 'Your card details stay with Stripe and never reach us', 'Ihre Kartendaten bleiben bei Stripe und gelangen nicht zu uns') }}</li>
                </ul>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ ANAHTARLAR: izin anahtarlarının gerçek ekranı --}}
    <section id="anahtarlar" class="section oz-capa" aria-labelledby="g-anahtar">
        <div class="wrap">
            <h2 id="g-anahtar" class="heading-2">{{ $t('Kanal anahtarların', 'Your channel keys', 'Ihre Kanalschlüssel') }}</h2>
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
                    @include('site.partials.kadraj', ['ad' => 'kanal', 'class' => 'max-h-[28rem]', 'alt' => $t('Kanallar ekranı: her kanal için ürün, fiyat ve stok gönderme izinleri ayrı anahtarlarda', 'Channels screen: separate switches for sending products, prices and stock on each channel', 'Kanalansicht: eigene Schalter für das Senden von Produkten, Preisen und Bestand je Kanal')])
                </div>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ YEDEK: dolu mavi kutu --}}
    <section id="yedekler" class="oz-capa" aria-labelledby="g-yedek">
        <div class="wrap">
            <div class="kutu-mavi kutu-ic">
                <h2 id="g-yedek" class="oz-baslik oz-baslik--orta max-w-[18ch]">{{ $t('Verin nerede duruyor, nasıl yedekleniyor?', 'Where your data lives and how it is backed up', 'Wo Ihre Daten liegen und wie sie gesichert werden') }}</h2>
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
                    <h2 id="g-ekip" class="heading-2">{{ $t('Hesabın ve ekibin', 'Your account and team', 'Ihr Konto und Ihr Team') }}</h2>
                    <p class="mt-4">{{ $t('Ekibindeki herkese işine göre rol verirsin; herkes yalnız kendi işine ait ekranı açar.', 'Give everyone on your team a role that fits their job. Each person opens only the screens they need.', 'Sie geben jedem im Team eine Rolle, die zur Aufgabe passt. Jeder öffnet nur die Ansichten, die er braucht.') }}</p>
                </div>
                <div class="sahne__ic lg:col-span-8">
                    @include('site.partials.kadraj', ['ad' => 'ekip', 'class' => 'kadraj--altsiz max-h-[24rem]', 'alt' => $t('Ekip ekranı: üyeler ve rolleri', 'Team screen: members and their roles', 'Teamansicht: Mitglieder und ihre Rollen')])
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
                <h2 id="g-kvkk" class="heading-2">{{ $t('Kişisel veriler, KVKK ve GDPR', 'Personal data, GDPR and KVKK', 'Personenbezogene Daten, DSGVO und KVKK') }}</h2>
                <p class="mt-4">{{ $t('Hangi veriyi neden işlediğimiz, ne kadar sakladığımız ve haklarını nasıl kullanacağın burada yazar:', 'Which data we process and why, how long we keep it and how to use your rights:', 'Welche Daten wir warum verarbeiten, wie lange wir sie aufbewahren und wie Sie Ihre Rechte nutzen, lesen Sie hier:') }} <a href="{{ route('site.legal', $lang === 'tr' ? 'gizlilik' : 'privacy') }}" class="mavi-bag">{{ $t('gizlilik ve KVKK aydınlatma metni', 'Privacy Policy', 'Datenschutzhinweise (Englisch)') }}</a>.</p>
                <p class="mt-4">{{ $t('Aklına takılan bir şey mi var?', 'Have a question?', 'Haben Sie eine Frage?') }} <a href="{{ $u('contact', null, ['konu' => 'destek']) }}#form" class="mavi-bag">{{ $t('Bize yaz', 'Write to us', 'Schreiben Sie uns') }}</a>.</p>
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
