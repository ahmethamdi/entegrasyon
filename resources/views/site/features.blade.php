{{--
    /ozellikler — özellikler panelin GERÇEK ekranlarıyla anlatılır.

    YALNIZ KODDA KARŞILIĞI OLAN ÖZELLİK YAZILIR (9 Ekim 2026'da doğrulandı):
      stok          → envanter defteri, kanallara stok gönderimi
      siparişler    → Orders ekranı, süzgeçler, SKU araması
      kanal fiyatı  → ProductChannelController::updatePrice
      fiyat kuralı  → ChannelPriceRule (yüzde + tutar + none/whole/x90/x99, daima yukarı)
      zarar koruması→ min_margin_percent; maliyet altı fiyat gönderilmez
      kampanyalar   → PriceCampaign + campaigns:tick (bitince fiyat döner)
      kargo         → SupportsFulfillment uygulayan adaptörler (cargoPush)
      toplu aktarım → ProductImportController (CSV + kanaldan)
      görseller     → kanaldan içe aktarılan görsel + kanal başına seçim
    Panelden görsel YÜKLEME henüz yok (SyncImportedImages notu) — o yüzden
    "görsel yükle" denmez. Uydurma arayüz çizilmez; kadrajlar demo hesabından.

    Bölüm kimlikleri (stok, siparisler, kargo …) dışarıdan bağlanır, değişmez.
--}}
@extends('site.layout')

@php
    $t = \App\Support\Site\SiteText::picker($lang);
    $available = array_values(array_filter($channels, fn ($c) => $c['available']));
    $pushes = array_values(array_filter($available, fn ($c) => $c['cargoPush']));
    $manual = array_values(array_filter($available, fn ($c) => ! $c['cargoPush']));

    $toc = [
        'stok' => $t('Tek stok', 'One stock', 'Ein Bestand'),
        'siparisler' => $t('Siparişler', 'Orders', 'Bestellungen'),
        'fiyat-kurallari' => $t('Fiyat kuralları', 'Price rules', 'Preisregeln'),
        'zarar-korumasi' => $t('Zarar koruması', 'Loss protection', 'Verlustschutz'),
        'kampanyalar' => $t('Kampanyalar', 'Campaigns', 'Aktionen'),
        'kargo' => $t('Kargo takibi', 'Tracking numbers', 'Sendungsnummern'),
        'urun-yayinlama' => $t('Ürün yayınlama', 'Publishing', 'Veröffentlichen'),
        'toplu-aktarim' => $t('Toplu aktarım', 'Bulk import', 'Massenimport'),
        'mobil' => $t('Telefonda', 'On your phone', 'Auf dem Handy'),
        'guven' => $t('Güvenlik', 'Security', 'Sicherheit'),
    ];
@endphp

@section('title', $t('Özellikler: merkezi stok, sipariş, kargo ve fiyat', 'Features: central stock, orders, shipping and pricing', 'Funktionen: Bestand, Bestellungen, Versand und Preise zentral'))
@section('description', $t('Stok tek yerde, siparişler tek listede, kargo numarası bir kez girilir. 34Pazar panelinin ekranları ve hangi işi kolaylaştırdıkları.', 'Stock in one place, orders in one list, tracking numbers entered once. The 34Pazar panel screens and what each one does for you.', 'Bestand an einer Stelle, Bestellungen in einer Liste, Sendungsnummern nur einmal eintragen. Die Ansichten des 34Pazar-Panels und was sie Ihnen abnehmen.'))

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home', 'Startseite'), 'url' => $u('home')],
        ['name' => $t('Özellikler', 'Features', 'Funktionen'), 'url' => $u('features')],
    ]])
@endpush

@section('content')
    {{-- ═══════════════════════════════════════ GİRİŞ --}}
    <section class="oz-giris zemin-mavi" aria-labelledby="ozellik-h1">
        <div class="wrap grid gap-10 pt-12 lg:grid-cols-12 lg:gap-12 lg:pt-16">
            <div class="lg:col-span-5 lg:pb-20">
                <h1 id="ozellik-h1" class="oz-baslik oz-baslik--orta">{{ $t('Satış her yerde, iş tek panelde.', 'Sell everywhere, work in one panel.', 'Überall verkaufen, in einem Panel arbeiten.') }}</h1>
                <p class="lead mt-5 max-w-[46ch]">{{ $t('Stok, sipariş, fiyat ve kargo aynı ekranlardan yönetilir. Bu sayfadaki görüntülerin hepsi panelin kendisi; hesabını açınca aynılarını görürsün.', 'Stock, orders, prices and shipping are managed from the same screens. Every image on this page is the real panel, exactly what you see after signing up.', 'Bestand, Bestellungen, Preise und Versand verwalten Sie in denselben Ansichten. Alle Bilder auf dieser Seite zeigen das echte Panel, so wie Sie es nach der Anmeldung sehen.') }}</p>
                <div class="mt-8 flex flex-wrap gap-3">
                    @if ($isLoggedIn)
                        <a href="{{ url('/panel') }}" class="btn btn-primary btn-lg">{{ $t('Panele git', 'Open panel', 'Panel öffnen') }}</a>
                    @else
                        <a href="{{ route('register') }}" class="btn btn-primary btn-lg">{{ $t('Ücretsiz dene', 'Try free', 'Kostenlos testen') }}</a>
                    @endif
                    @if ($demoAvailable)
                        <a href="{{ route('demo') }}" class="btn btn-secondary btn-lg" rel="nofollow">{{ $t('Demo paneli gör', 'See the demo panel', 'Demo-Panel ansehen') }}</a>
                    @else
                        <a href="{{ $u('pricing') }}" class="btn btn-secondary btn-lg">{{ $t('Fiyatları gör', 'See pricing', 'Preise ansehen') }}</a>
                    @endif
                </div>
            </div>
            <div class="oz-giris__ekran lg:col-span-7">
                @include('site.partials.kadraj', ['ad' => 'siparis', 'eager' => true, 'alt' => $t('34Pazar sipariş ekranı: kalemler, stok durumu ve kargo formu', '34Pazar order screen: items, stock status and the shipping form', 'Bestellansicht in 34Pazar: Positionen, Bestandsstatus und Versandformular')])
            </div>
        </div>
    </section>

    @include('site.partials.guven-satiri')

    <nav class="oz-gezin" aria-label="{{ $t('Bu sayfada', 'On this page', 'Auf dieser Seite') }}">
        <div class="wrap">
            <ul>
                @foreach ($toc as $id => $label)
                    <li><a href="#{{ $id }}">{{ $label }}</a></li>
                @endforeach
            </ul>
        </div>
    </nav>

    {{-- ═══════════════════════════════════════ STOK: geniş sahne --}}
    <section id="stok" class="section oz-capa" aria-labelledby="stok-baslik">
        <div class="wrap">
            <div class="grid gap-5 lg:grid-cols-12 lg:items-end lg:gap-12">
                <h2 id="stok-baslik" class="oz-baslik oz-baslik--orta mavi-yazi lg:col-span-6">{{ $t('Tek stok, bütün kanallar.', 'One stock, every channel.', 'Ein Bestand für alle Kanäle.') }}</h2>
                <p class="text-lg muted lg:col-span-6">{{ $t('Son ürün bir pazaryerinde satılırken kendi siten hâlâ "stokta 1" göstermesin. Adet tek yerde tutulur; bir kanalda satış olunca buradan düşer ve yeni sayı bağlı kanallara gönderilir.', 'When the last item sells on a marketplace, your own store should stop showing "1 in stock". The count lives in one place; a sale on any channel lowers it and the new number is sent to your connected channels.', 'Ist das letzte Stück auf einem Marktplatz verkauft, soll Ihr Shop nicht weiter „1 auf Lager“ zeigen. Die Menge liegt an einer Stelle, sinkt mit jedem Verkauf, und die neue Zahl geht an die verbundenen Kanäle.') }}</p>
            </div>
            <div class="sahne sahne--alt zemin-yesil mt-10">
                @include('site.partials.kadraj', ['ad' => 'urunler', 'm' => 'urunler-tablo', 'class' => 'lg:max-h-[29rem]', 'alt' => $t('Ürün listesi: her ürünün satılabilir adedi, fiyatı ve yayında olduğu kanallar', 'Product list: available stock, price and the channels each product is live on', 'Produktliste: verfügbare Menge, Preis und aktive Kanäle je Produkt')])
            </div>
            <ul class="onay-liste mt-8 md:grid-cols-3 md:gap-8">
                <li>{{ $t('Depodaki, ayrılmış ve satılabilir adet ayrı ayrı görünür.', 'On hand, reserved and available quantities are shown separately.', 'Lagerbestand, reservierte und verfügbare Menge stehen getrennt nebeneinander.') }}</li>
                <li>{{ $t('Fazla satılan ürün kırmızıyla listenin en üstüne çıkar.', 'Oversold products move to the top of the list in red.', 'Überverkaufte Produkte stehen rot markiert ganz oben in der Liste.') }}</li>
                <li>{{ $t('Adedi eksiye düşen ürün için kanallara sıfır gönderilir; ürün orada satışa kapanır.', 'If stock drops below zero, channels receive zero and the product stops selling there.', 'Fällt der Bestand unter null, erhalten die Kanäle eine Null und das Produkt ist dort nicht mehr bestellbar.') }}</li>
            </ul>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ SİPARİŞLER: sağdan taşan sahne --}}
    <section id="siparisler" class="oz-capa pb-16 lg:pb-24" aria-labelledby="siparisler-baslik">
        <div class="wrap grid items-center gap-10 lg:grid-cols-12 lg:gap-14">
            <div class="lg:col-span-4">
                <h2 id="siparisler-baslik" class="heading-2">{{ $t('Bütün kanalların siparişi tek listede.', 'Orders from every channel in one list.', 'Bestellungen aller Kanäle in einer Liste.') }}</h2>
                <p class="mt-4 muted">{{ $t('Kanalların panellerini sırayla açmak yerine tek listeye bakarsın. Her satırda kanal, siparişin durumu ve stoğun düşüp düşmediği yazar.', 'Instead of opening each channel\'s panel you check a single list. Every row shows the channel, the order status and whether stock was deducted.', 'Statt jedes Panel einzeln zu öffnen, prüfen Sie eine Liste. In jeder Zeile stehen Kanal, Status und ob der Bestand abgezogen wurde.') }}</p>
                <ul class="onay-liste mt-6">
                    <li>{{ $t('Kargo bekleyeni ve fazla satışı tek tıkla süz', 'Filter orders awaiting shipment or oversold in one click', 'Offene Sendungen und Überverkäufe mit einem Klick filtern') }}</li>
                    <li>{{ $t('Sipariş numarası ya da stok koduyla (SKU) ara', 'Search by order number or SKU', 'Suche nach Bestellnummer oder SKU') }}</li>
                    <li>{{ $t('Tanınmayan ürün işaretlenir; stok kodunu eşleyince stok düşer', 'Unknown products are flagged; match the SKU and stock is deducted', 'Unbekannte Produkte werden markiert, nach der Zuordnung wird der Bestand abgezogen') }}</li>
                </ul>
            </div>
            <div class="lg:col-span-8">
                <div class="sahne sahne--sag zemin-mavi">
                    @include('site.partials.kadraj', ['ad' => 'siparisler-tablo', 'alt' => $t('Sipariş listesi: farklı kanallardan gelen siparişler, tutar, kargo ve stok durumu', 'Order list: orders from different channels with total, shipping and stock status', 'Bestellliste: Bestellungen verschiedener Kanäle mit Betrag, Versand und Bestandsstatus')])
                </div>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ FİYAT KURALI: dolu mavi kutu --}}
    <section id="fiyat-kurallari" class="oz-capa" aria-labelledby="fiyat-baslik">
        <div class="wrap">
            <div class="kutu-mavi grid lg:grid-cols-12">
                <div class="kutu-ic lg:col-span-5">
                    <h2 id="fiyat-baslik" class="heading-2">{{ $t('Her kanala kendi fiyatı.', 'Each channel gets its own price.', 'Für jeden Kanal der passende Preis.') }}</h2>
                    <p class="acik mt-4">{{ $t('Kanal için bir kural tanımlarsın: örneğin yüzde 15 fazla ve ,90 ile biten fiyat. Ürünün fiyatı değişince kanala giden fiyat bu kurala göre yeniden hesaplanır.', 'Define a rule per channel, for example 15 percent more and prices ending in .90. When the product price changes, the channel price is recalculated from the rule.', 'Sie legen je Kanal eine Regel fest, zum Beispiel 15 Prozent Aufschlag und Preise, die auf ,90 enden. Ändert sich der Produktpreis, wird der Kanalpreis nach dieser Regel neu berechnet.') }}</p>
                    <ul class="onay-liste mt-6">
                        <li>{{ $t('Örnek hesap, kaydetmeden önce sonucu gösterir', 'A worked example shows the result before you save', 'Eine Beispielrechnung zeigt das Ergebnis vor dem Speichern') }}</li>
                        <li>{{ $t('Yuvarlama her zaman yukarı; kârından kırpmaz', 'Rounding is always upwards, never out of your margin', 'Gerundet wird immer nach oben, nie zulasten Ihrer Marge') }}</li>
                        <li>{{ $t('Elle girdiğin kanal fiyatı kuraldan bağımsız, olduğu gibi gider', 'A channel price you type yourself is sent as is', 'Von Hand eingegebene Kanalpreise werden unverändert gesendet') }}</li>
                    </ul>
                </div>
                <div class="self-end px-5 sm:px-8 lg:col-span-7 lg:pt-14 lg:pr-0 lg:pl-0">
                    <div class="sahne sahne--alt sahne--sag !rounded-none !bg-transparent !p-0">
                        @include('site.partials.kadraj', ['ad' => 'fiyat-kurali', 'alt' => $t('Fiyat kuralı ekranı: yüzde fark, ,90 yuvarlama ve örnek hesap', 'Price rule screen: percentage, .90 rounding and a worked example', 'Preisregel: prozentualer Aufschlag, Rundung auf ,90 und Beispielrechnung')])
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ ZARAR KORUMASI: dar kart + adımlar --}}
    <section id="zarar-korumasi" class="section oz-capa" aria-labelledby="zarar-baslik">
        <div class="wrap grid items-center gap-10 lg:grid-cols-12 lg:gap-16">
            <div class="sahne sahne--dar zemin-kirmizi lg:col-span-5">
                @include('site.partials.kadraj', ['ad' => 'ornek-hesap', 'alt' => $t('Örnek hesap: fiyat tabanın altında kaldığı için kanala gönderilmiyor', 'Worked example: the price is below the floor, so it is not sent to the channel', 'Beispielrechnung: Der Preis liegt unter der Grenze und wird nicht an den Kanal gesendet')])
            </div>
            <div class="lg:col-span-7">
                <h2 id="zarar-baslik" class="oz-baslik oz-baslik--orta max-w-[18ch]">{{ $t('Maliyetin altındaki fiyat kanala gitmez.', 'Prices below cost are not sent.', 'Preise unter Einkaufspreis werden nicht gesendet.') }}</h2>
                <p class="mt-5 max-w-[56ch] text-lg muted">{{ $t('Ürünün alış maliyetini ve kanal için en az kâr oranını girersin. Hesaplanan fiyat bu tabanın altına düşerse gönderilmez, nedeni de ürünün kanallar sayfasında yazar. Aynı denetim fiyat kuralında, kampanyada ve ilan açarken çalışır.', 'Enter the product\'s purchase cost and a minimum margin per channel. If the calculated price falls below that floor it is not sent, and the product\'s channel page tells you why. The same check runs for price rules, campaigns and new listings.', 'Sie hinterlegen den Einkaufspreis und je Kanal eine Mindestmarge. Liegt der berechnete Preis darunter, wird er nicht gesendet, den Grund sehen Sie auf der Kanalseite des Produkts. Dieselbe Prüfung gilt für Preisregeln, Aktionen und neue Angebote.') }}</p>
                <ol class="mt-8 grid gap-6 border-t border-line pt-6 sm:grid-cols-3">
                    @foreach ([
                        [$t('Maliyeti gir', 'Enter the cost', 'Einkaufspreis eintragen'), $t('Ürün düzenleme ekranında, varyantın alış maliyeti.', 'On the product edit screen, per variant.', 'In der Produktbearbeitung, für jede Variante.')],
                        [$t('Kuralı aç', 'Open the rule', 'Regel öffnen'), $t('Kanallar ekranında kanalın "Fiyat kuralı" sayfası.', 'The channel\'s "Price rule" page under Channels.', 'Die Seite „Fiyat kuralı“ (Preisregel) des Kanals in der Kanalansicht.')],
                        [$t('Oranı yaz', 'Set the margin', 'Marge festlegen'), $t('"Zarar koruması"nı işaretle, en az kâr oranını gir.', 'Tick "Loss protection" and enter your minimum margin.', '„Zarar koruması“ (Verlustschutz) aktivieren und die Mindestmarge eintragen.')],
                    ] as [$title, $body])
                        <li>
                            <h3 class="heading-3 mavi-yazi">{{ $title }}</h3>
                            <p class="mt-1 text-[0.9375rem] muted">{{ $body }}</p>
                        </li>
                    @endforeach
                </ol>
                <p class="mt-5 text-sm muted">{{ $t('Maliyeti girilmemiş ürün denetlenmez; hangi ürünlerin korunduğunu sen belirlersin.', 'Products without a cost are not checked; you decide which ones are protected.', 'Produkte ohne Einkaufspreis werden nicht geprüft. Sie bestimmen, was geschützt ist.') }}</p>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ KAMPANYALAR: iki ekran yan yana --}}
    <section id="kampanyalar" class="oz-capa pb-16 lg:pb-24" aria-labelledby="kampanya-baslik">
        <div class="wrap">
            <div class="sahne sahne--alt zemin-yesil">
                <div class="grid gap-5 lg:grid-cols-12 lg:gap-12">
                    <h2 id="kampanya-baslik" class="heading-2 lg:col-span-6">{{ $t('Tarihini seç, kampanya kendiliğinden başlasın ve bitsin.', 'Pick the dates; the campaign starts and ends by itself.', 'Zeitraum wählen, die Aktion startet und endet von selbst.') }}</h2>
                    <div class="lg:col-span-6">
                        <p>{{ $t('Ürünleri, kanalları ve indirimi seçersin. Başlangıçta indirimli fiyat kanallara gider, bitişte fiyat normale döner.', 'Choose products, channels and the discount. The reduced price goes out at the start and returns to normal at the end.', 'Sie wählen Produkte, Kanäle und Rabatt. Zum Start geht der reduzierte Preis an die Kanäle, am Ende gilt wieder der normale.') }}</p>
                        <p class="mt-3">{{ $t('Aynı ürün iki kampanyadaysa düşük olan fiyat geçerli olur. Zarar koruması burada da çalışır.', 'If a product is in two campaigns the lower price applies. Loss protection works here too.', 'Ist ein Produkt in zwei Aktionen, gilt der niedrigere Preis. Der Verlustschutz greift auch hier.') }}</p>
                    </div>
                </div>
                <div class="sahne__ic mt-10 grid items-end gap-5 lg:grid-cols-12">
                    <div class="lg:col-span-7">
                        @include('site.partials.kadraj', ['ad' => 'kampanyalar', 'class' => 'kadraj--altsiz', 'alt' => $t('Kampanya listesi: süren ve planlanan kampanyalar, tarihleri ve indirimleri', 'Campaign list: running and planned campaigns with dates and discounts', 'Aktionsliste: laufende und geplante Aktionen mit Zeitraum und Rabatt')])
                    </div>
                    <div class="hidden lg:col-span-5 lg:block">
                        @include('site.partials.kadraj', ['ad' => 'kampanya', 'class' => 'kadraj--altsiz max-h-[27rem]', 'alt' => $t('Kampanya formu: indirim oranı, başlangıç ve bitiş tarihi, kanallar ve ürünler', 'Campaign form: discount, start and end dates, channels and products', 'Aktionsformular: Rabatt, Beginn und Ende, Kanäle und Produkte')])
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ KARGO: kanal listesi adaptörden (cargoPush) --}}
    <section id="kargo" class="oz-capa pb-16 lg:pb-24" aria-labelledby="kargo-baslik">
        <div class="wrap grid items-start gap-10 lg:grid-cols-12 lg:gap-16">
            <div class="lg:col-span-7">
                <h2 id="kargo-baslik" class="heading-2">{{ $t('Takip numarasını bir kez gir.', 'Enter the tracking number once.', 'Die Sendungsnummer nur einmal eintragen.') }}</h2>
                <p class="mt-4 max-w-[56ch] muted">{{ $t('Kargo firmasını ve takip numarasını siparişin içine yazarsın. Kanal destekliyorsa numara oraya gider ve sipariş kanalda da kargolandı olarak işaretlenir.', 'Type the carrier and tracking number inside the order. If the channel supports it, the number is sent there and the order is marked as shipped on the channel too.', 'Sie tragen Versanddienst und Sendungsnummer in der Bestellung ein. Unterstützt der Kanal das, geht die Nummer dorthin und die Bestellung gilt auch dort als versendet.') }}</p>
                @if (count($pushes))
                    <h3 class="heading-3 mavi-yazi mt-8">{{ $t('Numaranın gönderildiği kanallar', 'Channels that receive the number', 'Kanäle, an die die Nummer geht') }}</h3>
                    <ul class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3">
                        @foreach ($pushes as $ch)
                            <li><a href="{{ $u('channel', $ch['code']) }}" class="kanal-kutu border border-line">@include('site.partials.channel-icon', ['ch' => $ch, 'size' => 'sm'])<span>{{ $ch['name'] }}</span></a></li>
                        @endforeach
                    </ul>
                @endif
                @if (count($manual))
                    <p class="mt-5 muted">{{ $t('Şu kanallarda numara şimdilik kanalın kendi panelinde girilir:', 'For these channels the number is still entered in the channel\'s own panel:', 'Bei diesen Kanälen tragen Sie die Nummer weiterhin im Panel des Kanals ein:') }} {{ collect($manual)->pluck('name')->join(', ') }}.</p>
                @endif
            </div>
            <div class="sahne sahne--dar zemin-mavi lg:col-span-5">
                @include('site.partials.kadraj', ['ad' => 'kargo-formu', 'alt' => $t('Siparişin içindeki kargo formu: firma, takip numarası ve takip bağlantısı', 'Shipping form inside an order: carrier, tracking number and tracking link', 'Versandformular in der Bestellung: Versanddienst, Sendungsnummer und Link zur Sendungsverfolgung')])
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ DİĞER EKRANLAR: farklı boy kutular --}}
    <section class="pb-16 lg:pb-24" aria-labelledby="diger-h2">
        <div class="wrap">
            <h2 id="diger-h2" class="heading-2 max-w-[24ch]">{{ $t('Ürün açmaktan gün sonuna kadar aynı panel.', 'The same panel, from listing to the end of the day.', 'Ein Panel, vom Anlegen bis zum Feierabend.') }}</h2>
            <div class="mt-10 grid gap-5 lg:grid-cols-12">
                <article id="urun-yayinlama" class="sahne sahne--alt zemin-mavi oz-capa flex flex-col lg:col-span-7" aria-labelledby="yayin-baslik">
                    <h3 id="yayin-baslik" class="heading-3">{{ $t('Ürün yayınlama', 'Publishing products', 'Produkte veröffentlichen') }}</h3>
                    <p class="mt-2 mb-8 max-w-[54ch]">{{ $t('Ürün bilgisini bir kere girer, kanalını seçer ve buradan gönderirsin. Kanal ürünü reddederse sebebi panelde yazar; düzeltip tekrar gönderirsin.', 'Enter product details once, choose the channel and send. If the channel rejects it, the reason appears in the panel; fix it and send again.', 'Sie geben die Produktdaten einmal ein, wählen den Kanal und senden. Lehnt der Kanal ab, steht der Grund im Panel. Sie korrigieren und senden erneut.') }}</p>
                    <div class="sahne__ic mt-auto">
                        @include('site.partials.kadraj', ['ad' => 'onaylar', 'class' => 'kadraj--altsiz lg:max-h-[19rem]', 'alt' => $t('Onay ekranı: kanalın incelediği ve reddettiği ürünler, red sebebiyle', 'Approval screen: products under review or rejected by the channel, with the reason', 'Freigabeansicht: Produkte in Prüfung oder abgelehnt, mit Begründung')])
                    </div>
                </article>
                <article id="toplu-aktarim" class="sahne sahne--alt zemin-yesil oz-capa flex flex-col lg:col-span-5" aria-labelledby="aktarim-baslik">
                    <h3 id="aktarim-baslik" class="heading-3">{{ $t('Toplu ürün aktarımı', 'Bulk product import', 'Produkte gesammelt importieren') }}</h3>
                    <p class="mt-2 mb-8">{{ $t('Ürünlerini bağlı kanaldan içe aktar ya da CSV dosyası yükle. Stok koduyla eşleşir, aynı ürün iki kez açılmaz.', 'Import products from a connected channel or upload a CSV file. They are matched by SKU, so nothing is created twice.', 'Importieren Sie Produkte aus einem verbundenen Kanal oder per CSV-Datei. Die Zuordnung läuft über die SKU, kein Produkt wird doppelt angelegt.') }}</p>
                    <div class="sahne__ic mx-auto mt-auto w-full max-w-[22rem]">
                        @include('site.partials.kadraj', ['ad' => 'ice-aktar', 'class' => 'kadraj--altsiz max-h-[19rem]', 'alt' => $t('İçe aktarma ekranı: dosyada beklenen kolonlar', 'Import screen: the columns expected in the file', 'Importansicht: die Spalten, die in der Datei erwartet werden')])
                    </div>
                </article>
                <article id="mobil" class="sahne sahne--alt zemin-kirmizi oz-capa flex flex-col lg:col-span-4" aria-labelledby="mobil-baslik">
                    <h3 id="mobil-baslik" class="heading-3">{{ $t('Uygulama indirmeden telefonda', 'On your phone, no app needed', 'Auf dem Handy, ganz ohne App') }}</h3>
                    <p class="mt-2 mb-8">{{ $t('Panel telefonun tarayıcısında açılır. Siparişe bakmak ya da takip numarası girmek için masa başı gerekmez.', 'The panel opens in your phone\'s browser. Check an order or add a tracking number from anywhere.', 'Das Panel öffnet sich im Browser Ihres Handys. Bestellung prüfen oder Sendungsnummer eintragen geht von überall.') }}</p>
                    <div class="sahne__ic mx-auto mt-auto w-full max-w-[17rem]">
                        <figure class="kadraj kadraj--altsiz max-h-[24rem]">
                            <img src="{{ asset('images/site/ozellik/'.(($lang ?? 'tr') === 'tr' ? 'siparisler-tablo-m' : 'siparisler-tablo-m-en').'.webp') }}" alt="{{ $t('34Pazar paneli telefon tarayıcısında', '34Pazar panel in a phone browser', '34Pazar-Panel im Browser eines Handys') }}" width="390" height="600" loading="lazy" decoding="async">
                        </figure>
                    </div>
                </article>
                <article id="ana-sayfa" class="sahne zemin-mavi oz-capa grid items-center gap-8 lg:col-span-8 lg:grid-cols-[2fr_3fr]" aria-labelledby="ana-baslik">
                    <div>
                        <h3 id="ana-baslik" class="heading-3">{{ $t('Güne iş listesiyle başla', 'Start the day with a to-do list', 'Mit der Aufgabenliste in den Tag') }}</h3>
                        <p class="mt-2">{{ $t('Kargolanmayı bekleyen sipariş, fazla satılan ürün, kanalın reddettiği ürün. Her satır seni ilgili ekrana götürür.', 'Orders to ship, oversold products, rejected listings. Each row takes you to the right screen.', 'Offene Sendungen, Überverkäufe, abgelehnte Produkte. Jede Zeile führt Sie zur passenden Ansicht.') }}</p>
                    </div>
                    @include('site.partials.kadraj', ['ad' => 'yapman', 'alt' => $t('Ana ekrandaki iş listesi', 'The to-do list on the home screen', 'Die Aufgabenliste auf der Startseite')])
                </article>
                <article id="fiyat-farki" class="sahne sahne--alt sahne--sag zemin-yesil oz-capa lg:col-span-8" aria-labelledby="fark-baslik">
                    <h3 id="fark-baslik" class="heading-3">{{ $t('Sormadan üzerine yazmayız', 'We never overwrite without asking', 'Wir überschreiben nichts ungefragt') }}</h3>
                    <p class="mt-2 mb-8 max-w-[56ch]">{{ $t('Fiyatı bir kanalın kendi panelinde değiştirdiysen farkı gösteririz; hangi fiyatın geçerli olacağına sen karar verirsin.', 'If you changed a price in the channel\'s own panel, we show the difference and you decide which price stands.', 'Haben Sie einen Preis direkt beim Kanal geändert, zeigen wir die Abweichung, und Sie entscheiden, welcher Preis gilt.') }}</p>
                    @include('site.partials.kadraj', ['ad' => 'kontrol', 'class' => 'max-h-[24rem]', 'alt' => $t('Kontrol ekranı: kanaldaki fiyat ile paneldeki fiyat arasındaki fark', 'Check screen: difference between the channel price and your price', 'Prüfansicht: Abweichung zwischen Kanalpreis und Ihrem Preis')])
                </article>
                <article id="gorseller" class="kutu-mavi kutu-ic oz-capa flex flex-col justify-between gap-8 lg:col-span-4" aria-labelledby="gorsel-baslik">
                    <h3 id="gorsel-baslik" class="heading-2">{{ $t('Görseller kanal kanal seçilir', 'Choose images per channel', 'Bilder je Kanal auswählen') }}</h3>
                    <p class="acik">{{ $t('Kanaldan içe aktarılan görseller ürünle birlikte durur; hangisinin hangi kanala gideceğini sen seçersin. Kanalın kabul ettiği sayı aşılırsa dışarıda kalanlar panelde yazar.', 'Images imported from a channel stay with the product and you choose which go where. If a channel accepts fewer, the panel lists the ones left out.', 'Importierte Bilder bleiben beim Produkt, und Sie wählen, welches wohin geht. Nimmt ein Kanal weniger an, zeigt das Panel, welche wegfallen.') }}</p>
                </article>
            </div>
        </div>
    </section>

    {{-- ═══════════════════════════════════════ GÜVEN: kaynaklar security.blade.php başlığında --}}
    <section id="guven" class="oz-capa pb-16 lg:pb-24" aria-labelledby="guven-h2">
        <div class="wrap">
            <div class="grid gap-10 lg:grid-cols-12 lg:gap-16">
                <div class="lg:col-span-5">
                    <h2 id="guven-h2" class="oz-baslik oz-baslik--orta mavi-yazi">{{ $t('Mağazanın anahtarı emin ellerde.', 'Your store keys are kept safe.', 'Ihre Schlüssel sind gut geschützt.') }}</h2>
                    <p class="mt-5 text-lg muted">{{ $t('Kanallarına resmî API\'leri üzerinden bağlanırız; panel şifreni hiç istemeyiz. Hangi kanala neyin gideceğini tek tek açıp kapatırsın.', 'We connect through each channel\'s official API and never ask for your channel password. You switch on and off what is sent to each channel.', 'Wir verbinden uns über die offizielle API jedes Kanals und fragen nie nach Ihrem Passwort. Was an welchen Kanal gesendet wird, schalten Sie einzeln ein und aus.') }}</p>
                    <p class="mt-6"><a href="{{ $u('security') }}" class="mavi-bag">{{ $t('Güvenlik ve KVKK ayrıntıları', 'Security and data protection details', 'Mehr zu Sicherheit und Datenschutz') }}</a></p>
                </div>
                <dl class="grid gap-x-10 gap-y-8 sm:grid-cols-2 lg:col-span-7">
                    @foreach ([
                        [$t('Şifreli anahtar', 'Encrypted keys', 'Verschlüsselte Schlüssel'), $t('Kanal anahtarların şifrelenerek saklanır ve panelde bir daha gösterilmez.', 'Channel keys are stored encrypted and never shown again in the panel.', 'Ihre Kanalschlüssel werden verschlüsselt gespeichert und im Panel nicht wieder angezeigt.')],
                        [$t('Her gece yedek', 'Nightly backup', 'Backup jede Nacht'), $t('Tam yedek her gece alınır, şifrelenir ve ayrı bir veri merkezinde saklanır.', 'A full backup is taken every night, encrypted and kept in a separate data centre.', 'Jede Nacht entsteht ein vollständiges, verschlüsseltes Backup in einem anderen Rechenzentrum.')],
                        [$t('Alıcı bilgisi tutulmaz', 'No buyer data kept', 'Keine Käuferdaten'), $t('Alıcının adı, telefonu ve adresi sipariş kaydında saklanmaz.', 'Buyer names, phone numbers and addresses are not stored with the order.', 'Name, Telefonnummer und Adresse des Käufers werden nicht in der Bestellung gespeichert.')],
                        [$t('Kart bilgisi Stripe\'ta', 'Cards stay with Stripe', 'Kartendaten nur bei Stripe'), $t('Ödeme Stripe\'ın sayfasında alınır; kart bilgilerin sunucumuza gelmez.', 'Payment happens on Stripe\'s page; card details never reach our servers.', 'Sie zahlen auf der Seite von Stripe, Ihre Kartendaten erreichen unseren Server nicht.')],
                    ] as [$title, $body])
                        <div class="border-t-2 pt-4" style="border-color: var(--color-trust, #17457a)">
                            <dt class="heading-3">{{ $title }}</dt>
                            <dd class="mt-2 muted">{{ $body }}</dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        </div>
    </section>

    @include('site.partials.cta')
@endsection
