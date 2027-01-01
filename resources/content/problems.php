<?php

declare(strict_types=1);

/*
| Çözümler — İŞ SORUNUNA göre sayfalar (6 Kas 2026 · site sprint 1).
| Modül sayfaları (`solutions.php`, /cozumler/stok-senkronu vb.) "Özellikler"
| altında aynen durur; bunlar satıcının derdinden başlar.
|
| Kalıp: sorun → çözüm → nasıl çalışır (gerçek ekran) → kanıt → çağrı.
|
| KANIT ELLE YAZILMAZ: `proof.capabilities` × `proof.channels` hücreleri ve
| `proof.services` (kargo, e-fatura) S15 sertifikasyon matrisinden okunur
| (`SiteProof`). `proof.channels` null = paneldeki AÇIK bütün kanallar.
|
| "Hiç fazla satmazsın" DENMEZ (ana sayfadaki kuralla aynı): iki kanalda
| aynı anda satış ya da geç bildirim fazla satışı yine doğurabilir; vaat,
| stoğun birlikte düşmesi ve sorunun hemen görünmesidir.
*/

return [
    'cok-kanalli-stok-yonetimi' => [
        'title' => 'Çok kanallı stok yönetimi',
        'hint' => 'Aynı ürünü iki kanalda birden satma derdi',
        'description' => 'Birden fazla pazaryerinde ve sitende satıyorsan stoğu tek yerde tut: bir kanalda satış olunca diğerlerinde de düşer, fazla satış panelde en üstte görünür.',
        'h1' => 'Tek ürünün var, üç kanalda satılıyor.',
        'lead' => 'Stoğu her kanalın panelinde ayrı ayrı tutunca bir yerde mutlaka eski sayı kalıyor ve aynı ürün iki kez satılıyor. 34Pazar her ürün için tek bir stok tutar ve bağlı kanallara aynı sayıyı gönderir.',
        'problems' => [
            'Elinde bir tane kalmış ürün iki kanalda birden satılıyor, birini iptal etmek zorunda kalıyorsun.',
            'Her satıştan sonra diğer kanallarda stoğu elle düzeltmek saatler alıyor.',
            'Kanaldaki stok sessizce senin sayından ayrılıyor ve sipariş gelene kadar fark etmiyorsun.',
        ],
        'solution' => [
            'Stok tek yerde durur; ürünler kanallarla stok koduyla (SKU) eşleşir.',
            'Sipariş hangi kanaldan gelirse gelsin stok bir kez düşer ve yeni sayı bağlı kanallara gider.',
            'Kanaldaki stok düzenli okunur; fark varsa panelde görünür. Kanala eksi sayı gitmez, sıfır gider.',
            'İki kanalda neredeyse aynı anda satış olursa fazla satış yine olabilir; o sipariş panelde kırmızıyla en üstte görünür.',
        ],
        'how' => [
            ['Ürünleri içe aktar', 'Ürünlerini kanaldan ya da CSV dosyasından al; stok koduyla eşleşir, aynı ürün iki kez açılmaz.'],
            ['Sipariş stoğu düşer', 'Siparişler kanallardan düzenli alınır; her satış stoktan bir kez düşülür.'],
            ['Her kanal aynı sayıyı görür', 'Ürünün hangi kanallarda olduğunu ve her kanaldaki durumunu tek ekranda görürsün.'],
        ],
        'how_shots' => ['ice-aktar', 'siparis-stok', 'urun-kanallar'],
        'shot' => 'images/site/panel-stok.png',
        'shot_alt' => '34Pazar stok ekranı: ürünlerin tek stok sayısı ve kanallardaki durumu',
        'proof' => [
            'capabilities' => ['inventory', 'order_import'],
            'channels' => null,
            'services' => [],
        ],
        'feature' => 'stok-senkronu',
        'en' => [
            'slug' => 'multichannel-inventory',
            'title' => 'Multichannel inventory',
            'hint' => 'The same item sold twice on two channels',
            'description' => 'Selling on several marketplaces and your own store? Keep stock in one place: a sale on one channel reduces it on the others, and oversold items show first in your panel.',
            'h1' => 'One product, sold on three channels.',
            'lead' => 'When every channel keeps its own stock count, one of them is always out of date and the same item gets sold twice. 34Pazar keeps a single count per product and sends the same number to every connected channel.',
            'problems' => [
                'Your last item sells on two channels at once and you have to cancel one order.',
                'Correcting stock on the other channels after every sale takes hours.',
                'Channel stock drifts away from your own count and you only notice when an order comes in.',
            ],
            'solution' => [
                'Stock lives in one place; products are matched across channels by SKU.',
                'Whichever channel an order comes from, stock is deducted once and the new number goes to your connected channels.',
                'Channel stock is read regularly and differences show in the panel. Channels never get a negative number, they get zero.',
                'If two channels sell at almost the same moment, overselling can still happen. That order appears in red at the top of your panel.',
            ],
            'how' => [
                ['Import your products', 'Bring products in from a channel or a CSV file. They are matched by SKU, so nothing is created twice.'],
                ['Orders reduce stock', 'Orders are fetched from your channels regularly and each sale is deducted once.'],
                ['Every channel sees the same number', 'One screen shows which channels a product is on and its status on each.'],
            ],
            'shot_alt' => '34Pazar stock screen: one stock count per product and its status on each channel',
        ],
        'de' => [
            'slug' => 'bestand-fuer-mehrere-kanaele',
            'title' => 'Bestand für mehrere Kanäle',
            'hint' => 'Derselbe Artikel wird auf zwei Kanälen verkauft',
            'description' => 'Sie verkaufen auf mehreren Marktplätzen und im eigenen Shop? Führen Sie den Bestand an einer Stelle: Ein Verkauf senkt ihn überall, Überverkäufe stehen im Panel ganz oben.',
            'h1' => 'Ein Produkt, verkauft auf drei Kanälen.',
            'lead' => 'Führt jeder Kanal seinen eigenen Bestand, ist eine Zahl immer veraltet, und derselbe Artikel wird zweimal verkauft. 34Pazar führt pro Produkt einen Bestand und sendet dieselbe Zahl an alle verbundenen Kanäle.',
            'problems' => [
                'Ihr letztes Stück wird gleichzeitig auf zwei Kanälen verkauft, eine Bestellung müssen Sie stornieren.',
                'Nach jedem Verkauf den Bestand auf den anderen Kanälen anzupassen kostet Stunden.',
                'Der Bestand auf dem Kanal weicht von Ihrer Zahl ab, und Sie merken es erst bei der nächsten Bestellung.',
            ],
            'solution' => [
                'Der Bestand liegt an einer Stelle, Produkte werden über die SKU den Kanälen zugeordnet.',
                'Egal über welchen Kanal bestellt wird: Der Bestand sinkt einmal, und die neue Zahl geht an die verbundenen Kanäle.',
                'Der Bestand auf den Kanälen wird regelmäßig gelesen, Abweichungen sehen Sie im Panel. Negative Zahlen gehen nie raus, stattdessen wird null gesendet.',
                'Verkaufen zwei Kanäle fast im selben Moment, kann es trotzdem zu einem Überverkauf kommen. Diese Bestellung steht rot markiert ganz oben im Panel.',
            ],
            'how' => [
                ['Produkte importieren', 'Aus einem Kanal oder einer CSV-Datei. Die Zuordnung läuft über die SKU, kein Produkt wird doppelt angelegt.'],
                ['Bestellungen senken den Bestand', 'Bestellungen werden regelmäßig abgerufen, jeder Verkauf wird einmal abgezogen.'],
                ['Jeder Kanal sieht dieselbe Zahl', 'Auf einem Bildschirm sehen Sie, auf welchen Kanälen ein Produkt steht und welchen Status es dort hat.'],
            ],
            'shot_alt' => 'Bestandsansicht in 34Pazar: eine Bestandszahl je Produkt und der Status auf den Kanälen',
        ],
    ],

    'siparis-ve-kargo-operasyonu' => [
        'title' => 'Sipariş ve kargo operasyonu',
        'hint' => 'Her kanalın siparişine ayrı panelden bakma derdi',
        'description' => 'Bütün kanallarının siparişleri tek listede: kargo bekleyeni süz, takip numarasını bir kez gir, destekleyen kanala kendiliğinden iletilsin.',
        'h1' => 'Siparişler beş ayrı panelde, kargo gecikiyor.',
        'lead' => 'Her pazaryerinin siparişine kendi panelinden bakınca biri gözden kaçıyor ve kargo süresi doluyor. 34Pazar bütün kanallarının siparişini tek listeye toplar.',
        'problems' => [
            'Sabah her kanalın paneline tek tek girip yeni siparişe bakıyorsun.',
            'Takip numarasını her kanalın paneline ayrı ayrı yazıyorsun.',
            'Kargoya verilmeyi bekleyen sipariş başka bir panelde unutuluyor.',
        ],
        'solution' => [
            'Siparişler kanallardan düzenli alınır ve tek listeye düşer. Kargo bekleyeni, fazla satılanı ve eşleşmeyeni tek tıkla süzersin.',
            'Paneli açınca önce yapman gerekenleri görürsün: kargolanmayı bekleyen siparişler, fazla satılan ürün.',
            'Takip numarasını siparişin içine bir kez yazarsın; kanal destekliyorsa numara oraya iletilir. Desteklemiyorsa siparişte açıkça yazar.',
        ],
        'how' => [
            ['Siparişler tek listeye düşer', 'Bütün kanalların siparişi aynı tabloda; kargo bekleyenleri tek tıkla süzersin.'],
            ['Siparişi aç', 'Kalemler, tutar, stok durumu ve geçmiş tek ekranda.'],
            ['Takip numarasını gir', 'Kargo firması ve takip numarası bir kez girilir.'],
        ],
        'how_shots' => ['siparis-liste', 'siparis-kalemler', 'kargo-gir'],
        'shot' => 'images/site/panel-siparisler.png',
        'shot_alt' => '34Pazar sipariş listesi: farklı kanallardan gelen siparişler tek listede',
        'proof' => [
            'capabilities' => ['order_import', 'shipment'],
            'channels' => null,
            'services' => ['Yurtiçi Kargo', 'Aras Kargo'],
        ],
        'feature' => 'siparis-yonetimi',
        'en' => [
            'slug' => 'order-and-shipping-operations',
            'title' => 'Orders and shipping',
            'hint' => 'Checking every channel\'s orders in its own panel',
            'description' => 'Orders from all your channels in one list: filter what is waiting to ship, enter the tracking number once, and it reaches the channels that accept it.',
            'h1' => 'Orders in five panels, shipments running late.',
            'lead' => 'When you check each marketplace in its own panel, an order slips through and the shipping deadline passes. 34Pazar collects the orders of all your channels in one list.',
            'problems' => [
                'Every morning you log in to each channel to look for new orders.',
                'You type the tracking number into every channel\'s panel separately.',
                'An order waiting to ship is forgotten in another panel.',
            ],
            'solution' => [
                'Orders are fetched regularly and land in one list. Filter those waiting to ship, oversold or not matched to a product.',
                'The first thing you see in the panel is what needs doing: orders waiting to ship and oversold items.',
                'You enter the tracking number once, on the order. If the channel supports it, the number is passed on; if not, the order says so.',
            ],
            'how' => [
                ['Orders land in one list', 'All channels in the same table; filter what is waiting to ship with one click.'],
                ['Open the order', 'Items, total, stock status and history on one screen.'],
                ['Enter the tracking number', 'Carrier and tracking number, entered once.'],
            ],
            'shot_alt' => '34Pazar order list: orders from different channels in one list',
        ],
        'de' => [
            'slug' => 'bestellungen-und-versand',
            'title' => 'Bestellungen und Versand',
            'hint' => 'Bestellungen in jedem Kanal einzeln prüfen',
            'description' => 'Bestellungen aller Kanäle in einer Liste: offene Sendungen filtern, Sendungsnummer einmal eintragen. Sie geht an die Kanäle, die das unterstützen.',
            'h1' => 'Bestellungen in fünf Panels, der Versand verspätet sich.',
            'lead' => 'Wer jeden Marktplatz einzeln prüft, übersieht irgendwann eine Bestellung, und die Versandfrist läuft ab. 34Pazar sammelt die Bestellungen aller Kanäle in einer Liste.',
            'problems' => [
                'Jeden Morgen melden Sie sich bei jedem Kanal an, um neue Bestellungen zu suchen.',
                'Die Sendungsnummer tippen Sie in jedes Panel einzeln ein.',
                'Eine offene Sendung wird in einem anderen Panel vergessen.',
            ],
            'solution' => [
                'Bestellungen werden regelmäßig abgerufen und landen in einer Liste. Sie filtern offene Sendungen, Überverkäufe und nicht zugeordnete Artikel.',
                'Im Panel sehen Sie zuerst, was zu tun ist: offene Sendungen und Überverkäufe.',
                'Die Sendungsnummer tragen Sie einmal in der Bestellung ein. Unterstützt der Kanal das, wird sie weitergegeben. Falls nicht, steht es in der Bestellung.',
            ],
            'how' => [
                ['Bestellungen in einer Liste', 'Alle Kanäle in derselben Tabelle, offene Sendungen filtern Sie mit einem Klick.'],
                ['Bestellung öffnen', 'Positionen, Betrag, Bestandsstatus und Verlauf auf einem Bildschirm.'],
                ['Sendungsnummer eintragen', 'Versanddienst und Sendungsnummer, nur einmal.'],
            ],
            'shot_alt' => 'Bestellliste in 34Pazar: Bestellungen verschiedener Kanäle in einer Liste',
        ],
    ],

    'pazaryerine-acilma' => [
        'title' => 'Pazaryerine açılma',
        'hint' => 'Sitende satıyorsun, Trendyol ve Hepsiburada\'ya açılmak istiyorsun',
        'description' => 'Shopify, WooCommerce ya da başka bir altyapıda satıyorsan ürünlerini 34Pazar\'a al, Trendyol ve Hepsiburada\'ya gönder; stok site ile pazaryeri arasında ortak kalır.',
        'h1' => 'Siten hazır, pazaryerine açılmak istiyorsun.',
        'lead' => 'Ürünlerin zaten sitende. Her birini pazaryerinin paneline yeniden girmek ve iki ayrı stok tutmak yerine ürünü sitenden 34Pazar\'a alır, pazaryerine oradan gönderirsin.',
        'problems' => [
            'Yüzlerce ürünü pazaryerinin paneline tek tek girmek gözünü korkutuyor.',
            'Pazaryeri kategorisi ve zorunlu özellikler yüzünden ürün reddediliyor, sebebini anlamıyorsun.',
            'Site ile pazaryerinde iki ayrı stok tutmaktan çekiniyorsun.',
        ],
        'solution' => [
            'Ürünler sitenden içe aktarılır; stok ve fiyat tek yerde toplanır.',
            'Pazaryerinin kategorisi ve zorunlu özellikleri panelde eşlenir; eksik özellik varsa ürün gönderilmeden önce gösterilir.',
            'Ürün panelden pazaryerine gönderilir; kanal reddederse sebebi panelde yazar, düzeltip tekrar gönderirsin.',
            'Stok site ile pazaryeri arasında ortaktır: hangi kanalda satılırsa diğerinde de düşer.',
        ],
        'how' => [
            ['Siteni ve pazaryerini bağla', 'Bağlantı formu kanalın panelinden hangi bilgiyi alacağını tek tek gösterir.'],
            ['Ürünleri içe aktar', 'Sitendeki ürünler stok koduyla (SKU) eşleşerek gelir.'],
            ['Pazaryerine gönder', 'Ürünün hangi kanalda yayında olduğunu ve kanalın cevabını ürün ekranında görürsün.'],
        ],
        'how_shots' => ['kanal-bagla', 'ice-aktar', 'urun-kanallar'],
        'shot' => 'images/site/cozum/kanallar.jpg',
        'shot_alt' => '34Pazar kanallar ekranı: bağlı site ve pazaryerleri',
        'proof' => [
            'capabilities' => ['product_import', 'publishing'],
            'channels' => ['shopify', 'woocommerce', 'ikas', 'ticimax', 'trendyol', 'hepsiburada'],
            'services' => [],
        ],
        'feature' => null,
        'en' => [
            'slug' => 'start-selling-on-marketplaces',
            'title' => 'Start selling on marketplaces',
            'hint' => 'You have a store and want to sell on Trendyol and Hepsiburada',
            'description' => 'Selling on Shopify, WooCommerce or another platform? Bring your products into 34Pazar, send them to Trendyol and Hepsiburada, and share one stock between store and marketplace.',
            'h1' => 'Your store is ready. Now the marketplaces.',
            'lead' => 'Your products are already in your store. Instead of typing each one into the marketplace again and keeping two stock counts, import them into 34Pazar and send them to the marketplace from there.',
            'problems' => [
                'Entering hundreds of products into the marketplace one by one is a daunting job.',
                'Products get rejected over marketplace categories and required attributes, and you can\'t tell why.',
                'You don\'t want to keep separate stock for your store and the marketplace.',
            ],
            'solution' => [
                'Products are imported from your store; stock and prices come together in one place.',
                'You map the marketplace\'s categories and required attributes in the panel. Missing attributes are shown before the product is sent.',
                'You send the product from the panel. If the channel rejects it, the reason appears there; fix it and send again.',
                'Store and marketplace share the same stock: a sale on one reduces the other.',
            ],
            'how' => [
                ['Connect your store and the marketplace', 'The connection form shows which details to copy from the channel\'s panel.'],
                ['Import your products', 'Products from your store are matched by SKU.'],
                ['Send to the marketplace', 'The product screen shows where it is on sale and what the channel answered.'],
            ],
            'shot_alt' => '34Pazar channels screen: connected store and marketplaces',
        ],
        'de' => [
            'slug' => 'auf-marktplaetzen-verkaufen',
            'title' => 'Auf Marktplätzen verkaufen',
            'hint' => 'Sie haben einen Shop und möchten auf Trendyol und Hepsiburada verkaufen',
            'description' => 'Sie verkaufen über Shopify, WooCommerce oder ein anderes System? Übernehmen Sie Ihre Produkte in 34Pazar und senden Sie sie an Trendyol und Hepsiburada, mit einem gemeinsamen Bestand.',
            'h1' => 'Ihr Shop steht. Jetzt kommen die Marktplätze.',
            'lead' => 'Ihre Produkte sind bereits im Shop. Statt jedes noch einmal beim Marktplatz einzugeben und zwei Bestände zu führen, importieren Sie sie in 34Pazar und senden sie von dort an den Marktplatz.',
            'problems' => [
                'Hunderte Produkte einzeln beim Marktplatz einzugeben schreckt ab.',
                'Produkte werden wegen Kategorie oder Pflichtangaben abgelehnt, und der Grund bleibt unklar.',
                'Sie möchten für Shop und Marktplatz nicht zwei Bestände führen.',
            ],
            'solution' => [
                'Die Produkte werden aus Ihrem Shop importiert, Bestand und Preise liegen an einer Stelle.',
                'Kategorien und Pflichtangaben des Marktplatzes ordnen Sie im Panel zu. Fehlt etwas, sehen Sie es vor dem Senden.',
                'Sie senden das Produkt aus dem Panel. Lehnt der Kanal es ab, steht dort der Grund. Sie korrigieren und senden erneut.',
                'Shop und Marktplatz teilen sich denselben Bestand: Ein Verkauf hier senkt ihn auch dort.',
            ],
            'how' => [
                ['Shop und Marktplatz verbinden', 'Das Formular zeigt Schritt für Schritt, welche Angaben Sie aus dem Panel des Kanals brauchen.'],
                ['Produkte importieren', 'Die Produkte aus Ihrem Shop werden über die SKU zugeordnet.'],
                ['An den Marktplatz senden', 'In der Produktansicht sehen Sie, wo das Produkt im Verkauf ist und was der Kanal geantwortet hat.'],
            ],
            'shot_alt' => 'Kanalansicht in 34Pazar: verbundener Shop und Marktplätze',
        ],
    ],
];
