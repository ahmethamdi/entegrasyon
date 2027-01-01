<?php

declare(strict_types=1);

/*
| Hizmetler — 34Devs'in 34Pazar çevresinde VERDİĞİ işler (6 Kas 2026 · site
| sprint 1, kullanıcı kararı). 34Devs bir Shopify Partner ajansıdır.
|
| KURALLAR:
|   - Fiyat YAZILMAZ: her hizmet "Teklif al" ile iletişim formuna gider
|     (konu = Hizmet teklifi, hizmet ön seçili).
|   - Süre, müşteri sayısı, "X mağaza kurduk" gibi ölçülmemiş rakam YOK.
|   - Ücretli paketteki ücretsiz kurulum sözü fiyat sayfasındakiyle AYNI
|     cümledir (ilk kanal + ilk ürün aktarımı); burada genişletilmez.
|   - 34Pazar'ın yapabildiği iş (CSV içe aktarma, kanaldan ürün çekme)
|     koddaki ekranlara dayanır; olmayan araç ("tek tıkla rakipten taşıma")
|     yazılmaz.
|
| `en` / `de`: o dildeki metin ve adres (`App\Support\Site\Services`).
|
| `detail` = ayrı sayfası var (/hizmetler/{slug}); yoksa /hizmetler'deki
| bölümü yeterlidir.
*/

return [
    'kurulum-ve-veri-tasima' => [
        'title' => 'Kurulum ve veri taşıma',
        'hint' => 'Excel\'den ya da başka entegratörden geçiş',
        'summary' => 'Ürünlerini, stok kodlarını ve kanal bağlantılarını 34Pazar\'a birlikte taşırız. Başka bir entegratörden ya da Excel tablosundan geliyorsan eski düzenini bozmadan geçersin.',
        'items' => [
            'Eski sisteminden ya da Excel\'den aldığın ürün listesini 34Pazar\'ın içe aktarma şablonuna uyarlarız',
            'Ürünlerin kanallarda zaten açıksa onları kanaldan içe aktarır, stok koduyla (SKU) eşleriz',
            'Kanallarını seninle birlikte bağlarız; anahtarları kendi hesabından sen girersin',
            'İlk sipariş panele düşüp stok diğer kanallarda düşene kadar eşlik ederiz',
        ],
        'detail' => true,
        'en' => [
            'slug' => 'setup-and-data-migration',
            'title' => 'Setup and data migration',
            'hint' => 'Moving from Excel or another integration tool',
            'summary' => 'We move your products, SKUs and channel connections to 34Pazar together with you. Coming from another tool or an Excel sheet, you switch without breaking the setup you have.',
            'items' => [
                'We fit the product list from your old system or Excel into 34Pazar\'s import template',
                'If your products are already on your channels, we import them from there and match them by SKU',
                'We connect your channels with you; you enter the keys from your own account',
                'We stay with you until the first order arrives and stock goes down on the other channels',
            ],
        ],
        'de' => [
            'slug' => 'einrichtung-und-datenuebernahme',
            'title' => 'Einrichtung und Datenübernahme',
            'hint' => 'Umstieg von Excel oder einem anderen System',
            'summary' => 'Wir übernehmen Ihre Produkte, Artikelnummern und Kanalverbindungen gemeinsam mit Ihnen in 34Pazar. Kommen Sie aus einem anderen System oder einer Excel-Tabelle, bleibt Ihre bisherige Ordnung erhalten.',
            'items' => [
                'Wir passen die Produktliste aus Ihrem alten System oder aus Excel an die Importvorlage von 34Pazar an',
                'Sind Ihre Produkte bereits auf den Kanälen, importieren wir sie von dort und ordnen sie über die SKU zu',
                'Wir verbinden die Kanäle gemeinsam, die Schlüssel geben Sie aus Ihrem eigenen Konto ein',
                'Wir begleiten Sie, bis die erste Bestellung eingeht und der Bestand auf den anderen Kanälen sinkt',
            ],
        ],
    ],
    'shopify-magaza-kurulumu' => [
        'title' => 'Shopify mağaza kurulumu',
        'hint' => 'Shopify Partner ajansı olarak mağaza açılışı',
        'summary' => '34Devs bir Shopify Partner ajansıdır. Shopify mağazanı tema, ürün, ödeme ve kargo ayarlarıyla kurar, ardından 34Pazar\'a bağlarız.',
        'items' => [
            'Mağaza ayarları: ödeme, kargo, vergi ve dil',
            'Tema kurulumu ve markana göre düzenleme',
            'Ürün, koleksiyon ve menü yapısının hazırlanması',
            'Mağazanın 34Pazar\'a bağlanması ve stok akışının kontrolü',
        ],
        'detail' => false,
        'en' => [
            'slug' => 'shopify-store-setup',
            'title' => 'Shopify store setup',
            'hint' => 'Your store opened by a Shopify Partner agency',
            'summary' => '34Devs is a Shopify Partner agency. We set up your Shopify store with theme, products, payments and shipping, then connect it to 34Pazar.',
            'items' => [
                'Store settings: payments, shipping, taxes and languages',
                'Theme setup, adapted to your brand',
                'Products, collections and menus prepared',
                'Store connected to 34Pazar and stock flow checked',
            ],
        ],
        'de' => [
            'slug' => 'shopify-shop-einrichten',
            'title' => 'Shopify-Shop einrichten',
            'hint' => 'Ihr Shop, eröffnet von einer Shopify-Partner-Agentur',
            'summary' => '34Devs ist eine Shopify-Partner-Agentur. Wir richten Ihren Shopify-Shop mit Theme, Produkten, Zahlung und Versand ein und verbinden ihn danach mit 34Pazar.',
            'items' => [
                'Shop-Einstellungen: Zahlung, Versand, Steuern und Sprachen',
                'Einrichtung des Themes, angepasst an Ihre Marke',
                'Produkte, Kollektionen und Menüs vorbereiten',
                'Verbindung mit 34Pazar und Prüfung des Bestandsflusses',
            ],
        ],
    ],
    'woocommerce-magaza-ve-entegrasyon' => [
        'title' => 'WooCommerce mağaza ve entegrasyon',
        'hint' => 'WordPress sitesi kurulumu ya da bağlantısı',
        'summary' => 'WooCommerce mağazanı kurar ya da mevcut siteni düzenler, REST API anahtarlarıyla 34Pazar\'a bağlarız.',
        'items' => [
            'Yeni WooCommerce mağazası ya da mevcut sitenin düzenlenmesi',
            'Ürün ve varyant yapısının stok koduyla (SKU) eşlenmeye hazırlanması',
            'REST API anahtarı ve 34Pazar bağlantısı',
        ],
        'detail' => false,
        'en' => [
            'slug' => 'woocommerce-store-and-integration',
            'title' => 'WooCommerce store and integration',
            'hint' => 'A new WordPress store or a connection to yours',
            'summary' => 'We build your WooCommerce store or tidy up the one you have, and connect it to 34Pazar with REST API keys.',
            'items' => [
                'A new WooCommerce store, or improvements to your current site',
                'Products and variations prepared for matching by SKU',
                'REST API keys and the 34Pazar connection',
            ],
        ],
        'de' => [
            'slug' => 'woocommerce-shop-und-anbindung',
            'title' => 'WooCommerce: Shop und Anbindung',
            'hint' => 'Neuer WordPress-Shop oder Anbindung Ihres bestehenden',
            'summary' => 'Wir bauen Ihren WooCommerce-Shop auf oder überarbeiten den bestehenden und verbinden ihn über REST-API-Schlüssel mit 34Pazar.',
            'items' => [
                'Neuer WooCommerce-Shop oder Überarbeitung Ihrer bestehenden Website',
                'Produkte und Varianten für die Zuordnung über die SKU vorbereiten',
                'REST-API-Schlüssel und Verbindung mit 34Pazar',
            ],
        ],
    ],
    'ozel-entegrasyon' => [
        'title' => 'Özel entegrasyon',
        'hint' => 'ERP, depo ya da tedarikçi API\'si',
        'summary' => 'Paneldeki hazır kanalların dışında kalan bir sistemin varsa (ERP, depo yazılımı, tedarikçinin API\'si) ihtiyacını dinler, yapılabilirliğini ve kapsamını yazılı teklifle çıkarırız.',
        'items' => [
            'ERP ya da muhasebe yazılımıyla stok ve sipariş alışverişi',
            'Depo yazılımı ya da kargo çıkış sürecine bağlantı',
            'Tedarikçinin API\'sinden ya da dosyasından ürün ve stok çekme',
        ],
        'detail' => false,
        'en' => [
            'slug' => 'custom-integration',
            'title' => 'Custom integration',
            'hint' => 'ERP, warehouse or supplier API',
            'summary' => 'If you use a system that is not among the channels in the panel (an ERP, warehouse software, a supplier\'s API), we listen to what you need and put feasibility and scope in a written quote.',
            'items' => [
                'Stock and order exchange with your ERP or accounting software',
                'Connection to warehouse software or your shipping process',
                'Products and stock from a supplier\'s API or file',
            ],
        ],
        'de' => [
            'slug' => 'individuelle-anbindung',
            'title' => 'Individuelle Anbindung',
            'hint' => 'ERP, Lager oder Lieferanten-API',
            'summary' => 'Sie arbeiten mit einem System, das nicht zu den fertigen Kanälen gehört, etwa ERP, Lagersoftware oder die API eines Lieferanten? Wir klären Ihren Bedarf und halten Machbarkeit und Umfang in einem schriftlichen Angebot fest.',
            'items' => [
                'Austausch von Bestand und Bestellungen mit ERP oder Buchhaltung',
                'Anbindung an Lagersoftware oder Ihren Versandprozess',
                'Produkte und Bestand aus der API oder Datei eines Lieferanten',
            ],
        ],
    ],
    'egitim' => [
        'title' => 'Eğitim',
        'hint' => 'Sana ve ekibine panel kullanımı',
        'summary' => 'Panelin günlük kullanımını sana ve ekibine çevrim içi gösteririz: sipariş, stok, fiyat kuralı ve toplu düzenleme.',
        'items' => [
            'Sipariş ve kargo akışının günlük kullanımı',
            'Stok, fiyat kuralı ve kampanya ekranları',
            'Excel ile toplu düzenleme ve içe aktarma',
            'Ekip üyelerinin davet edilmesi ve yetkileri',
        ],
        'detail' => false,
        'en' => [
            'slug' => 'training',
            'title' => 'Training',
            'hint' => 'Using the panel, for you and your team',
            'summary' => 'We show you and your team the day-to-day use of the panel online: orders, stock, price rules and bulk editing.',
            'items' => [
                'Orders and shipping in daily use',
                'Stock, price rules and campaigns',
                'Bulk editing with Excel and importing products',
                'Inviting team members and setting their roles',
            ],
        ],
        'de' => [
            'slug' => 'schulung',
            'title' => 'Schulung',
            'hint' => 'Das Panel, für Sie und Ihr Team erklärt',
            'summary' => 'Wir zeigen Ihnen und Ihrem Team online, wie Sie täglich mit dem Panel arbeiten: Bestellungen, Bestand, Preisregeln und Massenbearbeitung.',
            'items' => [
                'Bestellungen und Versand im Alltag',
                'Bestand, Preisregeln und Aktionen',
                'Massenbearbeitung mit Excel und Produktimport',
                'Teammitglieder einladen und Rollen vergeben',
            ],
        ],
    ],
];
