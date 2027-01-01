<?php

declare(strict_types=1);

/*
 * Kanal ikilisi sayfaları (/entegrasyon/{ad}): iki kanalı birlikte kullanan
 * satıcının soruları. Okuyan: App\Support\Site\Pairs.
 *
 * Kurallar (ChannelPairTest denetler):
 *   - İki kanaldan biri kapanırsa sayfa 404 olur ve haritadan düşer.
 *   - `works` / `manual` metnin dayandığı yeteneklerdir; sertifikasyon
 *     matrisiyle ayrışırsa test kırılır ve metin düzeltilir.
 *   - Metin ikiliye ÖZGÜDÜR. Ad değiştirip kopyalanmış cümle yazılmaz;
 *     söyleyecek ayrı bir şey yoksa sayfa açılmaz.
 *   - Dil anahtarı yoksa sayfa o dilde yoktur (hreflang de yazılmaz).
 *
 * `seo` => [başlık, açıklama] · `parts` => [başlık, metin, panel kadrajı|null]
 */
return [
    'shopify-trendyol' => [
        'channels' => ['shopify', 'trendyol'],
        'works' => ['shopify' => ['product_import', 'inventory', 'price', 'order_import', 'shipment'], 'trendyol' => ['product_import', 'publishing', 'inventory', 'price', 'order_import', 'return']],
        'manual' => ['trendyol' => ['shipment']],
        'shot' => ['urunler', 'urunler-tablo'],
        'guide' => 'shopify-trendyol-entegrasyonu-nasil-yapilir',
        'tr' => [
            'seo' => ['Shopify Trendyol entegrasyonu: stok ve sipariş', "Shopify mağazanla Trendyol'u aynı stoktan yönet. Hangi bilgi ne sıklıkla gider, fiyat farkını nasıl kurarsın, kargo hangi panelde kalır? Hepsi burada."],
            'h1' => "Shopify mağazan ve Trendyol aynı raftan satsın.",
            'lead' => "Ürünlerini Shopify'dan çek, Trendyol'da olmayanları panelden gönder. Trendyol'da satılan ürün Shopify'da da düşer, Shopify'da satılan Trendyol'da.",
            'parts' => [
                ["Katalog Shopify'dan gelir, Trendyol'a seçtiğin ürün gider", "Ürünlerini Shopify'dan içe aktarırsın; yeni SKU'lar fiyatı, görselleri ve açılış stoğuyla açılır. Trendyol'da olmayan ürün için kategoriyi eşlersin, markayı Trendyol'da yazdığı gibi girersin ve göndermeye basarsın. En fazla 8 görsel gider. Ürün Trendyol'un onayından geçene kadar ona stok gönderilmez; reddedilirse sebebi panelde yazar.", 'onaylar'],
                ["Shopify siparişi anında, Trendyol siparişi beş dakikada bir", "Shopify yeni siparişi webhook ile hemen bildirir. Trendyol bildirim göndermediği için siparişler beş dakikada bir sorulur. İki sipariş de aynı listeye düşer ve aynı stoktan iner. Son bir ürün kaldıysa bu beş dakikalık arayı hesaba kat: iki kanalda aynı anda satılırsa sipariş fazla satış olarak işaretlenir.", 'siparisler-tablo'],
                ["Trendyol fiyatı Shopify fiyatından ayrı durabilir", "Shopify'da komisyon yok, Trendyol'da var. Trendyol bağlantısına bir fiyat kuralı yazarsın, örneğin yüzde 15 fazlası ve ,90'a yuvarla. Shopify'daki fiyatı değiştirince Trendyol fiyatı kurala göre yeniden hesaplanır. Alış maliyetini girdiysen kâr tabanının altında kalan fiyat gönderilmez.", 'fiyat-kurali'],
                ["Shopify kargosu panelden, Trendyol kargosu Trendyol'dan", "Shopify siparişinde kargo firmasını ve takip numarasını 34Pazar'a yazarsın, sipariş Shopify'da kargolandı olur. Trendyol siparişinde kargo adımları Trendyol'un satıcı panelinde kalır; ortak kargo etiketini 34Pazar'dan alabilirsin.", 'siparis-gonderildi'],
            ],
            'steps' => [
                ["Shopify'ı bağla", "Shopify yönetiminde kendi mağazan için bir uygulama açıp Client ID ve Client secret'ı 34Pazar'a girersin. Stok ve fiyat gönderimi açık başlar."],
                ["Ürünleri Shopify'dan çek", "Katalog önce Shopify ile kurulur, böylece başlık ve fiyatların senin sitendeki hâliyle gelir."],
                ["Trendyol'u bağla ve ilanlarını eşle", "API key, API secret ve Satıcı ID'yi girersin. Trendyol'daki stok kodu ya da barkod SKU ile aynıysa ürün yeniden açılmaz, var olan ilana bağlanır."],
                ["Trendyol'a stok gönderimini aç", "Sayıları kontrol ettikten sonra Kanallar ekranından açarsın. Açana kadar Trendyol'daki hiçbir şey değişmez."],
            ],
            'limits' => [
                "Trendyol'dan içe aktarma, var olan üründe başlığı ve fiyatı Trendyol'dakiyle günceller. Shopify fiyatını korumak istiyorsan çekmeden önce Shopify'ın fiyat gönderimini kapat.",
                "Shopify'da yapılan iadenin stoğu Shopify'ın bildirdiği iadeye göre işlenir; Trendyol iadesi kabul edildiğinde stok geri eklenir.",
                "Trendyol müşteri soruları ve kargo itirazları gibi işler Trendyol'un satıcı panelinde kalır.",
            ],
            'faqs' => [
                ['q' => "Shopify'daki bütün ürünlerim Trendyol'a gider mi?", 'a' => "Hayır, yalnız senin seçtiklerin gider. Trendyol bağlantısında ürün gönderimi kapalı başlar; açtıktan sonra da hangi ürünü göndereceğini Ürünler ekranından seçersin."],
                ['q' => "Trendyol'da zaten satıyorum, ürünlerim iki kez açılır mı?", 'a' => "Göndermeden önce aynı barkod Trendyol'da aranır. Onaylı ya da onay bekleyen ürün bulunursa yenisi açılmaz, var olan ilana bağlanır."],
                ['q' => "Trendyol kampanyasında düşürdüğüm fiyat Shopify'a yansır mı?", 'a' => "Hayır. Trendyol panelinde değiştirdiğin fiyatı 34Pazar fark olarak gösterir ve hangisinin geçerli olacağını sana sorar. Sen karar vermeden iki taraf da değişmez."],
            ],
        ],
        'en' => [
            'seo' => ['Shopify Trendyol integration: stock and orders', 'Run your Shopify store and your Trendyol seller account from one stock count. See what syncs, how often orders arrive and which steps stay on Trendyol.'],
            'h1' => 'Your Shopify store and Trendyol, selling from one shelf.',
            'lead' => 'You sell in Europe with Shopify and have a seller account on Trendyol in Turkey. Import the catalogue from your store, send the products you choose to Trendyol and let every sale lower one shared stock count.',
            'parts' => [
                ['You need a Turkish Trendyol seller account', '34Pazar connects with the API key, API secret and seller ID of your own Trendyol account. It does not open the account for you. Once connected, products you already list on Trendyol are matched by stock code or barcode instead of being created twice.', 'trendyol-bagla'],
                ['Products go to Trendyol only when you send them', 'Trendyol asks for a category, a brand name spelled exactly as in its own list, a barcode and at least one image. You map the category once in the panel. Every new product is reviewed by Trendyol, and 34Pazar checks the result hourly. Stock is sent only after approval.', 'onaylar'],
                ['Two different order rhythms', 'Shopify notifies 34Pazar of a new order right away. Trendyol has no such notification, so its orders are fetched every five minutes. Both land in the same list and reduce the same stock. If one item is left and both channels sell it within those minutes, the order is marked as oversold.', 'siparisler-tablo'],
                ['Separate prices, same product', 'Trendyol takes a commission and your own store does not. A price rule on the Trendyol connection adds a percentage or an amount and rounds the result. Enter your purchase cost and a price below your profit floor is not sent.', 'fiyat-kurali'],
            ],
            'steps' => [
                ['Connect Shopify', 'Create an app for your own store in the Shopify admin and paste its Client ID and Client secret. No coding is needed.'],
                ['Import the catalogue from Shopify', 'Titles, prices and opening stock come from your store.'],
                ['Connect Trendyol', 'The three values are on the integration page of the Trendyol seller panel. Sending starts switched off.'],
                ['Check the numbers, then switch on stock sending', 'Nothing changes on Trendyol until you do.'],
            ],
            'limits' => [
                'Shipping for Trendyol orders is handled in the Trendyol seller panel. You can download the shared shipping label from 34Pazar.',
                'Importing from Trendyol updates the title and price of products that already exist in your catalogue. Turn off price sending to Shopify first if you want to keep your store prices.',
                'Product texts are sent as you wrote them. Trendyol expects Turkish titles and descriptions, and 34Pazar does not translate them for you.',
            ],
            'faqs' => [
                ['q' => 'Can I use this if my Shopify store sells in euros or dollars?', 'a' => 'Trendyol prices are in Turkish lira. If your products are priced in another currency, the price is not sent until you enter a Trendyol price in lira for them. Stock sync works either way.'],
                ['q' => 'Do Trendyol orders appear inside Shopify?', 'a' => 'No. Orders from both channels are listed side by side in the 34Pazar panel. Shopify receives the new stock number, not a copy of the Trendyol order.'],
                ['q' => 'Which Trendyol account does this work with?', 'a' => 'A seller account on the Turkish Trendyol marketplace. Its seller panel gives you the API key, API secret and seller ID that 34Pazar asks for. We cannot apply for a Trendyol account on your behalf.'],
            ],
        ],
    ],

    'woocommerce-trendyol' => [
        'channels' => ['woocommerce', 'trendyol'],
        'works' => ['woocommerce' => ['product_import', 'publishing', 'inventory', 'price', 'order_import', 'shipment'], 'trendyol' => ['publishing', 'inventory', 'price', 'order_import']],
        'manual' => ['trendyol' => ['shipment']],
        'shot' => ['trendyol-bagla', 'trendyol-bagla'],
        'tr' => [
            'seo' => ['WooCommerce Trendyol entegrasyonu, eklentisiz', "WooCommerce mağazanı REST API anahtarıyla, Trendyol'u satıcı bilgilerinle bağla. WordPress'e eklenti kurmadan stok, fiyat ve siparişi tek yerden yönet."],
            'h1' => "WordPress'e eklenti kurmadan Trendyol'da sat.",
            'lead' => "34Pazar, WooCommerce'in kendi REST API'siyle konuşur. Siten hafif kalır; stok hesabı, Trendyol gönderimi ve sipariş takibi panelde yürür.",
            'parts' => [
                ["Siteye yük bindirmez", "Trendyol ile konuşan işler WordPress'in içinde değil 34Pazar'da çalışır. WooCommerce yönetiminde Ayarlar, Gelişmiş, REST API yolundan Okuma/Yazma izinli bir anahtar açman yeter. Siten kısa süre kapansa bile Trendyol siparişlerin panele düşmeye devam eder, stok WooCommerce'e site açılınca gider.", 'kanal'],
                ["Stok yönetimi açık olmayan ürün", "WooCommerce'te \"stok yönetimi\" kutusu kapalı bir ürün stok sayısını yok sayar. 34Pazar stok gönderirken bu ayarı da açar; yani bir ürünü bilerek stok takipsiz satıyorsan onu bu akışa sokma.", 'urunler-tablo'],
                ["Trendyol'un istediği alanlar WooCommerce'te olmayabilir", "Marka ve Trendyol kategorisini 34Pazar'da tamamlarsın. Barkod WooCommerce'ten okunmaz; bu ürünlerde SKU, Trendyol'a barkod olarak gider. Trendyol'da ürünün gerçek barkodla durmasını istiyorsan onu panelde barkoduyla sen aç, sonra WooCommerce'i çek. SKU aynıysa ikisi birleşir.", 'onaylar'],
                ["Kendi kargo anlaşman WooCommerce siparişinde geçer", "WooCommerce siparişi için Yurtiçi ya da Aras sözleşmenle panelden gönderi açıp etiketini alabilirsin. Trendyol siparişinde Trendyol'un kargo anlaşması geçerlidir, gönderi adımlarını orada tamamlarsın.", 'kargo-formu'],
            ],
            'steps' => [
                ["WooCommerce'te anahtar oluştur", "Ayarlar → Gelişmiş → REST API. İzin olarak Okuma/Yazma seç; Consumer key ve Consumer secret bir kez gösterilir."],
                ["Mağaza adresini https ile gir", "34Pazar bağlantıyı dener. WordPress güvenlik eklentin istekleri engelliyorsa sonuç aynı ekranda görünür."],
                ["WooCommerce ürünlerini içe aktar", "SKU'su olmayan ürün alınmaz ve listede adıyla gösterilir. Önce SKU'larını tamamla."],
                ["Trendyol'u bağla, kategorileri eşle, gönder", "Aynı WooCommerce kategorisindeki ürünler için eşlemeyi bir kez yaparsın."],
            ],
            'limits' => [
                "SKU'su olmayan WooCommerce ürünü iki kanalda eşleşemez. Binlerce ürünün varsa kodlamayı içe aktarmadan önce yap.",
                "Trendyol'da varyantların aynı ürün altında durması için hepsinin SKU'su ayrı olmalı.",
                "WordPress temana, sayfa düzenine ve ödeme eklentilerine dokunulmaz.",
            ],
            'faqs' => [
                ['q' => "WordPress'e eklenti kurmam gerekiyor mu?", 'a' => "Hayır. WooCommerce'in içinde gelen REST API kullanılır. Anahtarı istediğin an WooCommerce yönetiminden silebilirsin, silince bağlantı durur."],
                ['q' => "WooCommerce siparişi ne kadar sürede stoktan düşer?", 'a' => "WooCommerce yeni siparişi webhook ile hemen bildirir, stok o an düşer ve yeni sayı Trendyol'a gönderilmek üzere sıraya girer. Trendyol siparişleri beş dakikada bir alınır."],
                ['q' => "Ürünü Trendyol'dan WooCommerce'e de taşıyabilir miyim?", 'a' => "Evet. Trendyol'daki ürünleri içe aktarıp WooCommerce'e gönderebilirsin. WooCommerce'te onay süreci yoktur, ürün gönderilince mağazanda görünür."],
            ],
        ],
    ],

    'ikas-trendyol' => [
        'channels' => ['ikas', 'trendyol'],
        'works' => ['ikas' => ['product_import', 'inventory', 'price', 'order_import', 'shipment'], 'trendyol' => ['publishing', 'inventory', 'price', 'order_import']],
        'manual' => ['ikas' => ['publishing'], 'trendyol' => ['shipment']],
        'shot' => ['siparisler', 'siparisler-tablo'],
        'tr' => [
            'seo' => ['ikas Trendyol entegrasyonu: ürün ve stok akışı', "ikas mağazandaki ürünleri Trendyol'a gönder, iki tarafın stoğunu birlikte düşür. Özel uygulama kurulumu, stok lokasyonu seçimi ve bilmen gereken sınırlar."],
            'h1' => "ikas'ta hazırladığın ürün Trendyol'a da gitsin.",
            'lead' => "Ürünü ikas'ta açarsın, 34Pazar'a çekersin ve Trendyol'a gönderirsin. Sonrasında iki kanalın stoğu, fiyatı ve siparişi aynı panelden yürür.",
            'parts' => [
                ["Yön tek: ikas'tan Trendyol'a", "34Pazar ikas'a yeni ürün açmaz. Yeni ürünü önce ikas'ta oluşturursun, içe aktarırsın ve oradan Trendyol'a yollarsın. Yalnız Trendyol'da satılan bir ürün panelde durabilir ama ikas mağazanda görünmesi için onu ikas'ta elle açman gerekir.", 'ice-aktar'],
                ["Stok tek bir ikas lokasyonuna yazılır", "ikas birden çok stok lokasyonu tutabilir. Bağlarken stoğun hangisine yazılacağını seçersin ve 34Pazar yalnız onu günceller. Şube stoğun ayrı lokasyondaysa o sayıya dokunulmaz, toplam stoğa da eklenmez.", 'kanal'],
                ["Trendyol'a gidecek veriyi ikas'ta düzelt ya da panelde tamamla", "Barkod ikas'tan ürünle birlikte gelir, o yüzden onu ikas'ta tamamla. Marka eksikse panelde yazabilirsin. Kategori eşlemesini 34Pazar'da yaparsın; Trendyol'un zorunlu tuttuğu özellikler eksikse ürün gönderilmeden önce hangilerinin eksik olduğunu görürsün.", 'onaylar'],
                ["ikas siparişinin takip numarası ikas'a döner", "Panelde yazdığın kargo firması ve takip numarası ikas siparişine işlenir. Trendyol siparişinin kargosu Trendyol panelinde kalır.", 'siparis-gonderildi'],
            ],
            'steps' => [
                ["ikas'ta özel uygulama aç", "ikas yönetiminde özel uygulama oluşturup Client ID ve Client Secret alırsın. Secret yalnız bir kez gösterilir, hemen kopyala."],
                ["Stok lokasyonunu seç", "Satışa açık stoğun hangi lokasyondaysa onu seç. Sonradan Kanallar ekranından değiştirebilirsin."],
                ["ikas kataloğunu çek", "SKU'lar, fiyatlar ve açılış stoğu gelir. Aynı SKU iki üründe varsa önce ikas'ta düzelt."],
                ["Trendyol'u bağla ve ürünleri gönder", "Trendyol'da zaten olan ürünler barkod ya da stok koduyla bulunur, kopyası açılmaz."],
            ],
            'limits' => [
                "ikas'a ürün, başlık ya da görsel gönderilmez; ürün içeriğini ikas yönetiminde düzenlersin.",
                "ikas siparişleri beş dakikada bir alınır, anlık bildirim kullanılmaz.",
                "ikas'ın kendi Trendyol bağlantısını kullanıyorsan ikisini aynı anda açık tutma. İki sistem aynı ilana farklı stok yazar.",
            ],
            'faqs' => [
                ['q' => "ikas'taki ürün açıklamasını değiştirirsem Trendyol'a gider mi?", 'a' => "Kendiliğinden gitmez. ikas'tan yeniden içe aktarınca panelde güncellenir; Trendyol'a göndermek için ürün gönderimi izninin açık olması gerekir."],
                ['q' => "Client Secret'ı kaybettim, ne yapmalıyım?", 'a' => "ikas onu ikinci kez göstermez. ikas yönetiminde yeni bir secret üretip 34Pazar'daki bağlantıyı aynı mağaza için yeniden kaydedersin. Ürün eşleşmelerin yerinde kalır."],
                ['q' => "İki kanalda farklı fiyat kullanabilir miyim?", 'a' => "Evet. Trendyol bağlantısına yüzde ya da tutar farkı yazarsın, ikas'taki fiyatın olduğu gibi kalır."],
            ],
        ],
    ],

    'ticimax-trendyol' => [
        'channels' => ['ticimax', 'trendyol'],
        'works' => ['ticimax' => ['product_import', 'inventory', 'price', 'order_import', 'shipment'], 'trendyol' => ['publishing', 'inventory', 'price', 'order_import']],
        'manual' => ['ticimax' => ['publishing'], 'trendyol' => ['shipment']],
        'shot' => ['fiyat-kurali', 'fiyat-kurali'],
        'tr' => [
            'seo' => ['Ticimax Trendyol entegrasyonu: stok ve fiyat', "Ticimax siteni web servis yetki koduyla bağla, Trendyol ilanlarınla aynı stoktan sat. KDV dahil fiyat, varyasyon ve iade stoğunun nasıl işlendiği burada."],
            'h1' => "Ticimax siten ile Trendyol arasında stok farkı kalmasın.",
            'lead' => "Ticimax'taki varyasyonların Trendyol'daki ilanlarla stok kodu üzerinden buluşur. Sipariş hangisinden gelirse gelsin tek sayı düşer.",
            'parts' => [
                ["KDV dahil ve hariç fiyat karışmaz", "Ticimax'ta bazı ürünlerin fiyatı KDV hariç tutulur, Trendyol ise her zaman KDV dahil satış fiyatı ister. 34Pazar varyasyonun KDV ayarını okur, panelde KDV dahil fiyatla çalışır ve Ticimax'a geri yazarken o varyasyonun kendi biçimine çevirir.", 'fiyat-kurali'],
                ["Web servis yetki kodu gerekir", "Bağlantı Ticimax'ın web servisi üzerinden kurulur. Yönetim panelinde bir yetki kodu oluşturur, alan adınla birlikte girersin. Web servisi paketinde kapalıysa Ticimax destek ekibinden açmasını istemen gerekir; bu adım 34Pazar'dan yapılamaz.", 'kanal'],
                ["Trendyol'a ürün göndermek panelden", "Ticimax'tan çektiğin ürünü kategorisini eşleyip Trendyol'a yollarsın. Tersi yönde, yani Ticimax'ta ürün açma işi Ticimax yönetiminde kalır.", 'onaylar'],
            ],
            'steps' => [
                ["Ticimax yetki kodunu al", "Web servis kullanıcısını aç, yetki kodunu ve site adresini 34Pazar'a yaz."],
                ["Stok kodlarını kontrol et", "Ticimax'ta her varyasyonun kendi stok kodu olmalı. Ürün kartındaki tek kod bütün bedenlere kopyalandıysa önce onu ayır."],
                ["Ürünleri içe aktar ve Trendyol'u bağla", "Trendyol ilanındaki stok kodu Ticimax'takiyle aynıysa iki taraf tek üründe birleşir."],
                ["Fiyat farkını kur, gönderimi aç", "Trendyol komisyonunu karşılayan farkı kural olarak yaz. Alış maliyeti girersen zararına fiyat gönderilmez."],
            ],
            'limits' => [
                "Ticimax siparişinde stok, siparişin tamamı iptal ya da iade edildiğinde geri eklenir. Yalnız bir kalem iade edildiyse adedi panelden elle düzeltirsin.",
                "Ticimax siparişleri beş dakikada bir alınır.",
                "Ticimax'ın kendi pazaryeri modülü açıksa aynı Trendyol hesabına iki yerden stok yazma; birini kapat.",
            ],
            'faqs' => [
                ['q' => "Ticimax fiyatım KDV hariç, Trendyol'a yanlış gider mi?", 'a' => "Hayır. KDV ayarı varyasyon başına okunur ve Trendyol'a KDV dahil tutar gönderilir. Trendyol'a giden KDV oranını da bağlantı ayarından seçersin."],
                ['q' => "Web servis seçeneğini Ticimax panelinde bulamıyorum.", 'a' => "Paketinde kapalı olabilir. Ticimax desteğine web servis erişimi istediğini yaz; açıldıktan sonra yetki kodunu kendin oluşturursun."],
                ['q' => "Trendyol'dan gelen siparişi Ticimax'ta da görür müyüm?", 'a' => "Hayır, sipariş kopyalanmaz. Trendyol siparişi 34Pazar listesinde durur, Ticimax'a yalnız yeni stok sayısı gider."],
            ],
        ],
    ],

    'trendyol-hepsiburada' => [
        'channels' => ['trendyol', 'hepsiburada'],
        'works' => ['trendyol' => ['product_import', 'publishing', 'inventory', 'price', 'order_import', 'return'], 'hepsiburada' => ['product_import', 'publishing', 'inventory', 'price', 'order_import', 'return']],
        'manual' => ['trendyol' => ['shipment'], 'hepsiburada' => ['shipment']],
        'shot' => ['siparisler-tablo', 'siparisler-tablo'],
        'tr' => [
            'seo' => ['Trendyol Hepsiburada stok eşitleme ve ürün aktarma', "Trendyol ve Hepsiburada stoklarını tek sayıdan yürüt. İki pazaryerinin farklı barkod, onay ve fiyat kuralları ile ürün aktarırken takılınan yerler."],
            'h1' => "İki büyük pazaryeri, tek stok sayısı.",
            'lead' => "Kendi siten olmasa da olur. Trendyol ve Hepsiburada hesaplarını bağla; birinde satılan ürün ötekinde de eksilsin, siparişler tek listede sıralansın.",
            'parts' => [
                ["Aynı ürün, iki ayrı kimlik", "Trendyol ilanı stok kodu ya da barkodla, Hepsiburada ilanı satıcı stok koduyla bulunur. İki panelde aynı kodu kullanıyorsan eşleşme kendiliğinden olur. Kodlar farklıysa ürünler panelde iki ayrı kayıt olarak görünür ve stokları birbirini etkilemez; önce kodu birleştirmen gerekir.", 'urunler-tablo'],
                ["Trendyol'daki ürünü Hepsiburada'ya taşırken", "Hepsiburada her varyant için geçerli bir EAN-13 barkod ister ve barkod yerine SKU kabul etmez. Trendyol'da kendi ürettiğin bir kodla satıyorsan ürün burada takılır. Açıklama da zorunludur. Satıcı stok kodunda boşluk ve Türkçe karakter bulunamaz.", 'onaylar'],
                ["İkisinin de onay sırası var", "Yeni ürün iki pazaryerinde de incelemeden geçer. Onaylanan ilan stok almaya başlar, ötekinde beklemesi bunu geciktirmez. Hepsiburada'da onaylanmış ürünün içeriği 34Pazar'dan değiştirilemez, o düzeltmeyi Hepsiburada panelinde yaparsın.", null],
                ["Komisyonlar farklı, kural da farklı", "Her bağlantının kendi fiyat kuralı var. Alış maliyetini bir kez girersin; iki pazaryerinde de kâr tabanının altına inen fiyat gönderilmez.", 'zarar'],
            ],
            'steps' => [
                ["Trendyol'u bağla, ürünleri çek", "Hangi pazaryerinde daha çok ürünün varsa oradan başla. Açılış stoğu ilk çektiğin kanaldan alınır."],
                ["Hepsiburada'da entegratör yetkisi ver", "Hepsiburada önce entegratör yetkilendirmesi ister. Ardından servis anahtarını, Merchant ID'yi ve entegratör kullanıcı adını girersin."],
                ["Hepsiburada ürünlerini çek", "Kodu aynı olanlar var olan ürüne bağlanır, stok sayın değişmez."],
                ["KDV oranını seç, gönderimleri aç", "Hepsiburada'ya ürün göndermeden önce bağlantı ayarından KDV oranı seçilir."],
            ],
            'limits' => [
                "Kargo süreci iki pazaryerinin kendi panelinde yürür. Trendyol ortak kargo etiketini 34Pazar'dan alabilirsin, Hepsiburada takip bilgisi Hepsiburada panelinde kalır.",
                "İki pazaryerinin siparişleri de beş dakikada bir alınır. Son adetlerde çakışma olabilir; böyle sipariş kırmızı işaretlenir.",
                "Mağaza puanı, müşteri soruları ve reklam yönetimi pazaryerlerinin panelinde kalır.",
            ],
            'faqs' => [
                ['q' => "Trendyol'daki barkodum Hepsiburada'da kabul edilmedi, neden?", 'a' => "Hepsiburada geçerli bir EAN-13 bekler. Son rakamı yanlış olan ya da harf içeren kod geçmez. Kodunu barkod kontrol aracımızla denetleyebilirsin; kendi uydurduğun kod yerine markanın ya da GS1'in verdiği barkodu kullanman gerekir."],
                ['q' => "Kendi e-ticaret sitem yok, yine de kullanabilir miyim?", 'a' => "Evet. 34Pazar'daki katalog merkezdir, bir web sitesi şart değildir. Siteni sonradan açarsan aynı kataloğa eklersin."],
                ['q' => "İki pazaryerinden fatura nasıl gider?", 'a' => "Nilvera hesabını bağlarsan faturayı sipariş ekranından kesersin. Trendyol'a fatura dosyası, Hepsiburada'ya kalıcı fatura bağlantısı gönderilir."],
                ['q' => "Trendyol'daki indirim Hepsiburada fiyatımı düşürür mü?", 'a' => "Hayır. Panelden kampanya planlarken hangi kanalda geçerli olacağını seçersin. Trendyol panelinde elle yaptığın indirim ise fark olarak gösterilir ve sana sorulur."],
            ],
        ],
    ],

    'shopify-hepsiburada' => [
        'channels' => ['shopify', 'hepsiburada'],
        'works' => ['shopify' => ['product_import', 'inventory', 'price', 'order_import', 'shipment'], 'hepsiburada' => ['publishing', 'inventory', 'price', 'order_import', 'return']],
        'manual' => ['hepsiburada' => ['shipment']],
        'shot' => ['onaylar', 'onaylar'],
        'guide' => 'hepsiburada-entegrasyonu-nasil-yapilir',
        'tr' => [
            'seo' => ['Shopify Hepsiburada entegrasyonu: ürün ve stok', "Shopify kataloğunu Hepsiburada'ya gönder ve stoğu birlikte yönet. Entegratör yetkisi, EAN-13 şartı, test ortamı ve Hepsiburada tarafında kalan işler."],
            'h1' => "Shopify kataloğun Hepsiburada'nın kurallarına hazır mı?",
            'lead' => "Shopify'da barkod ve açıklama boş kalabilir, Hepsiburada'da kalamaz. 34Pazar ikisini aynı stoğa bağlar ve eksik alanı ürün gitmeden önce gösterir.",
            'parts' => [
                ["Shopify'daki barkod alanını önce doldur", "Shopify'da barkod isteğe bağlıdır, Hepsiburada'da her varyant için geçerli EAN-13 şarttır. Varyantların barkodu Shopify'dan ürünle birlikte gelir ve ürün panelde açıldıktan sonra değiştirilmez. Bu yüzden boş ya da hatalı barkodları içe aktarmadan önce Shopify'da düzelt.", 'ice-aktar'],
                ["SKU biçimi Shopify'dakinden katı", "Hepsiburada satıcı stok kodunda boşluk ve Türkçe karakter istemez. Shopify'da \"Kırmızı Tişört M\" gibi kodlar kullandıysan bunları göndermeden önce düzelt; SKU'yu sonradan değiştirmek eşleşmeleri koparır.", null],
                ["Önce test, sonra canlı", "Hepsiburada entegrasyonu entegratör yetkisiyle başlar ve ilk denemeler test ortamında yapılır. Bu süre boyunca Shopify mağazan etkilenmez; canlıya geçtiğinde stok gönderimini ayrıca açarsın.", 'kanal'],
                ["Onaydan sonra içerik Hepsiburada'da kalır", "Onaylanmış ürünün başlığını ya da görselini Shopify'da değiştirmek Hepsiburada ilanını değiştirmez. Stok ve fiyat ise panelden gitmeye devam eder.", 'urunler-tablo'],
            ],
            'steps' => [
                ["Barkodları tamamla, sonra içe aktar", "Shopify'da varyant barkodlarını doldurup ürünleri panele çek. Açıklaması eksik olanı panelde de yazabilirsin."],
                ["Hepsiburada'da 34Pazar'ı yetkilendir", "Satıcı panelinden entegratör yetkisi verip servis anahtarını, Merchant ID'yi ve entegratör kullanıcı adını girersin."],
                ["Kategori ve KDV'yi ayarla", "İç kategorini Hepsiburada kategorisiyle eşler, bağlantı ayarında KDV oranını seçersin."],
                ["Birkaç ürünle dene", "İlk gönderimi az ürünle yap. Onay sonucunu Kanal onayları ekranında gördükten sonra kalanları yolla."],
            ],
            'limits' => [
                "Hepsiburada siparişinin kargo ve takip işlemleri Hepsiburada satıcı panelinde yapılır. Shopify siparişinin takip numarasını 34Pazar'dan gönderirsin.",
                "Hepsiburada siparişleri beş dakikada bir alınır; Shopify siparişleri anında gelir.",
                "Aynı satıcı stok koduyla Hepsiburada'da bir ilanın varsa yenisi açılmaz, ona bağlanır.",
            ],
            'faqs' => [
                ['q' => "EAN-13 barkodum yoksa Hepsiburada'da satamaz mıyım?", 'a' => "Panelden yeni ürün gönderemezsin. Ürün Hepsiburada'da zaten listeliyse içe aktarıp stok ve fiyatını yönetebilirsin. Yeni barkod için GS1 Türkiye üyeliği gerekir."],
                ['q' => "Hepsiburada iadesi Shopify stoğunu artırır mı?", 'a' => "Evet. Kabul edilen iade ortak stoğa geri eklenir ve yeni sayı Shopify'a gönderilir. Ürün hasarlıysa adedi panelden düşmen gerekir."],
                ['q' => "Shopify uygulama mağazasından bir şey yüklüyor muyum?", 'a' => "Hayır. Kendi mağazan için Shopify yönetiminde bir uygulama açıp kimlik bilgilerini girersin."],
            ],
        ],
    ],

    'woocommerce-hepsiburada' => [
        'channels' => ['woocommerce', 'hepsiburada'],
        'works' => ['woocommerce' => ['product_import', 'inventory', 'price', 'order_import', 'shipment'], 'hepsiburada' => ['product_import', 'publishing', 'inventory', 'price', 'order_import']],
        'manual' => ['hepsiburada' => ['shipment']],
        'shot' => ['excel', 'excel'],
        'tr' => [
            'seo' => ['WooCommerce Hepsiburada entegrasyonu', "WooCommerce ürünlerini Hepsiburada'da sat, stoğu iki yerde elle düzeltme. Barkodlar nasıl getirilir, hangi ürün gönderilmez, kargo hangi panelde yürür?"],
            'h1' => "WooCommerce stoğun Hepsiburada siparişini de bilsin.",
            'lead' => "Hepsiburada'dan gelen sipariş WordPress sitendeki sayıyı da düşürür. Sen iki ekran arasında gidip gelmeden kargoyu hazırlarsın.",
            'parts' => [
                ["Barkodu önce dosyayla getir", "34Pazar barkodu WooCommerce'ten okumaz, Hepsiburada ise barkodsuz ürün kabul etmez. Hepsiburada'da yeni açacağın ürünleri SKU, ad, fiyat ve barkod kolonlu bir CSV dosyasıyla panele yükle. Ardından WooCommerce'i bağlayıp çektiğinde SKU'su aynı olanlar bu kayıtlarla birleşir.", 'ice-aktar'],
                ["Hepsiburada'da zaten satıyorsan", "Ters yönden de başlayabilirsin: Hepsiburada ilanlarını çek, WooCommerce'teki SKU ile aynı olanlar birleşsin. Bu yolda barkod derdi kalmaz, çünkü barkodlar Hepsiburada'dan ürünle gelir. Sitende olmayan ürünü de WooCommerce'e gönderebilirsin; orada onay beklemez.", 'urunler-tablo'],
                ["Site siparişine kendi kargon, pazaryerine onların kargosu", "WooCommerce siparişinde Yurtiçi ya da Aras sözleşmenle panelden gönderi açılır, etiketi oradan basılır. Hepsiburada siparişinin kargosunu Hepsiburada panelinden hazırlarsın. Listede iki sipariş türü yan yana durur, hangisinin beklediğini filtreyle görürsün.", 'kargo-formu'],
            ],
            'steps' => [
                ["WooCommerce REST API anahtarını gir", "Okuma/Yazma izniyle açılan anahtar yeter. Yalnız okuma izni verirsen stok siteye yazılamaz."],
                ["Barkodlu dosyayı yükle, sonra kataloğu çek", "EAN-13'ün son rakamı hesapla tutmuyorsa ürün Hepsiburada'ya gönderilmez. Kodları yüklemeden önce topluca denetle; ürün açıldıktan sonra barkod değişmez."],
                ["Hepsiburada hesabını yetkilendirip bağla", "Entegratör yetkisi Hepsiburada satıcı panelinden verilir."],
                ["Stok gönderimini iki tarafta da aç", "İkisi de kapalı başlar. Önce WooCommerce'i, sayılar doğruysa Hepsiburada'yı aç."],
            ],
            'limits' => [
                "WooCommerce açıklamandaki kısa kodlar ve sayfa oluşturucu parçaları ürün açıklaması olarak işe yaramaz. Hepsiburada'ya gidecek üründe düz metin açıklama kullan.",
                "Hepsiburada'da onaylanmış ürünün içeriğini WooCommerce'ten güncelleyemezsin.",
                "SKU'su olmayan WooCommerce ürünü içe alınmaz.",
            ],
            'faqs' => [
                ['q' => "WooCommerce'teki GTIN/EAN alanını doldurdum, yeterli mi?", 'a' => "Şu an değil. 34Pazar o alanı okumaz. Barkodu panelde ürün açarken ya da yüklediğin CSV dosyasında vermen gerekir."],
                ['q' => "Sitemi bakıma alırsam Hepsiburada satışı durur mu?", 'a' => "Durmaz. Hepsiburada siparişleri panele gelmeye ve stoktan düşmeye devam eder. Siten açılınca güncel sayı WooCommerce'e gönderilir."],
                ['q' => "Hepsiburada komisyonunu fiyata nasıl eklerim?", 'a' => "Hepsiburada bağlantısına bir fiyat kuralı yazarsın. Kaç lira ya da yüzde kaç eklemen gerektiğini satış fiyatı hesaplama aracıyla bulabilirsin."],
            ],
        ],
    ],

    'ticimax-hepsiburada' => [
        'channels' => ['ticimax', 'hepsiburada'],
        'works' => ['ticimax' => ['product_import', 'inventory', 'price', 'order_import', 'shipment'], 'hepsiburada' => ['publishing', 'inventory', 'price', 'order_import', 'return']],
        'manual' => ['ticimax' => ['publishing'], 'hepsiburada' => ['shipment']],
        'shot' => ['kontrol', 'kontrol'],
        'tr' => [
            'seo' => ['Ticimax Hepsiburada entegrasyonu: adım adım', "Ticimax kataloğunu Hepsiburada'ya taşı, iki tarafın stok farkını panelde gör. Varyasyon kodları, EAN-13 barkod, iade farkı ve kurulum sırası bir arada."],
            'h1' => "Ticimax'taki sayı ile Hepsiburada'daki sayı aynı olsun.",
            'lead' => "İki sistem arasında kayan stok çoğu zaman sessizdir. 34Pazar kanaldaki sayıyı düzenli okur, farkı bulunca düzeltir ve neyi düzelttiğini gösterir.",
            'parts' => [
                ["Farkı siparişten önce yakalar", "Ticimax yönetiminde elle yapılan bir stok değişikliği ya da Hepsiburada panelinden girilen bir sayı panelin hesabını bozmaz. Kontrol turu iki kanalı okur ve 34Pazar'daki sayıyı yeniden yazar. Bu yüzden sayım düzeltmelerini Ticimax'ta değil 34Pazar'da yapmalısın.", 'kontrol'],
                ["Beden ve renk kodları iki tarafta ayrı düşünülür", "Ticimax varyasyonu ile Hepsiburada ilanı tek tek eşleşir. Satıcı stok kodunda boşluk ve Türkçe harf kullanılamadığından Ticimax'ta \"MAVİ-42\" gibi kodların varsa önce \"MAVI-42\" biçimine getir. Kodu iki panelde de aynı gün değiştir, yoksa arada gelen sipariş eşleşmeden bekler.", 'urunler-tablo'],
                ["İade iki kanalda farklı işler", "Hepsiburada'da tek kalem iade edildiğinde yalnız o adet stoğa döner. Ticimax'ta ise stok, sipariş tümüyle iptal ya da iade olduğunda geri eklenir. Ticimax siparişinde kısmi iade varsa adedi panelden eklemen gerekir.", 'iade'],
            ],
            'steps' => [
                ["Ticimax web servisini açtır", "Yetki kodu ekranı görünmüyorsa Ticimax desteğinden iste. Alan adını yönetim paneli adresiyle değil sitenin adresiyle yaz."],
                ["Varyasyon kodlarını ve barkodları düzelt", "Hepsiburada'ya gidecek ürünlerde bu iki alan eksiksiz olmalı."],
                ["Hepsiburada'yı bağla, kategori ve KDV seç", "Entegratör yetkisini Hepsiburada satıcı panelinden verirsin."],
                ["Ürünleri gönder, onaylananları izle", "Reddedilen ürünün sebebi Kanal onayları ekranında yazar; düzeltip yeniden gönderirsin."],
            ],
            'limits' => [
                "Ticimax'a ürün açılmaz; yeni ürünü Ticimax'ta oluşturup içe aktarırsın.",
                "Fiyat farkı stok farkı gibi kendiliğinden düzeltilmez, hangi fiyatın geçerli olacağı sana sorulur.",
                "Hepsiburada siparişinin kargo kodu ve takip bilgisi Hepsiburada panelinde kalır.",
            ],
            'faqs' => [
                ['q' => "Ticimax'ta stoğu değiştirdim ama eski sayı geri geldi, neden?", 'a' => "Merkez 34Pazar'daki stoktur. Bağlı kanalda elle değiştirilen sayı kontrol turunda geri yazılır. Sayım sonucunu 34Pazar'daki Stok ekranından girersen iki kanala birden gider."],
                ['q' => "Hepsiburada'dan gelen siparişte eşleşmeyen ürün olursa?", 'a' => "Sipariş kaybolmaz, o kalem stok düşülmeden bekler. Eksik SKU'yu kataloğa ekleyince stok düşülür."],
                ['q' => "Ticimax'ın hazır XML çıktısını kullanabilir miyim?", 'a' => "Bu bağlantıda gerek yok, veriler web servisten okunur. XML, tedarikçinden gelen stok ve fiyat listesini içeri almak içindir."],
            ],
        ],
    ],

    'trendyol-n11' => [
        'channels' => ['trendyol', 'n11'],
        'works' => ['trendyol' => ['product_import', 'publishing', 'inventory', 'price', 'order_import'], 'n11' => ['product_import', 'publishing', 'inventory', 'price', 'order_import', 'cancellation']],
        'manual' => ['trendyol' => ['shipment'], 'n11' => ['shipment', 'return']],
        'shot' => ['kampanyalar', 'kampanyalar'],
        'guide' => 'n11-entegrasyonu-nasil-yapilir',
        'tr' => [
            'seo' => ['Trendyol ürünlerini n11’e aktarma ve stok', "Trendyol ilanlarını n11'e taşı, iki mağazanın stoğunu birlikte düşür. n11 için gereken teslimat şablonu, başlık uzunluğu ve sipariş onayı bilgileri."],
            'h1' => "Trendyol ilanların n11'de ikinci bir vitrin bulsun.",
            'lead' => "Ürün bilgilerin zaten Trendyol'da hazır. Onları panele çek, n11'in istediği birkaç ayarı ekle ve aynı stokla ikinci pazaryerine çık.",
            'parts' => [
                ["Trendyol'da olmayan üç ayar", "n11 ürün göndermek için KDV oranı, teslimat şablonu ve hazırlık süresi ister. Üçünü de bağlantı ayarında bir kez girersin. Teslimat şablonunun adı n11 mağazanda tanımlı olanla aynı olmalı. Yalnız stok ve fiyat eşitleyeceksen bu alanları boş bırakabilirsin.", 'kanal'],
                ["Kısa başlık n11'den döner", "n11 başlıkta en az 15 karakter arar. Trendyol'da \"Basic Tişört\" diye sattığın ürün bu yüzden gönderilmez. Panelde başlığı uzatabilirsin; marka ve ürün türünü eklemek çoğu zaman yeter.", 'urunler-tablo'],
                ["Sipariş onayı n11'de verilir", "n11 siparişi panele düşer ve stok iner. Siparişi onaylama ve kargo adımlarını n11 Satıcı Ofisi'nde tamamlarsın. Trendyol tarafında da kargo Trendyol panelindedir, 34Pazar hangisinin beklediğini tek listede gösterir.", 'siparisler-tablo'],
                ["Kampanyayı pazaryeri başına planla", "Aynı ürüne Trendyol'da hafta sonu, n11'de ay sonu indirimi verebilirsin. Panelde planladığın kampanya bitince fiyat eski hâline döner.", 'kampanyalar'],
            ],
            'steps' => [
                ["Trendyol ürünlerini çek", "Stok kodu boş olan ilanlarda barkod kod yerine geçer."],
                ["n11 anahtarlarını al", "appKey n11 ekranında görünür, appSecret e-postayla gelir. Mağaza adını da girersin."],
                ["n11'deki ilanlarını çek", "n11'de stok kodu boş olan ürün içe alınmaz. Önce Satıcı Ofisi'nde kodlarını doldur."],
                ["Kalanları Trendyol'dan gelen bilgiyle gönder", "Kategoriyi n11 ağacından eşler, göndermeye basarsın."],
            ],
            'limits' => [
                "n11depom üzerinden satılan ürün ve siparişler bu akışın dışındadır.",
                "n11'de bir iadeyi onayladıktan sonra ürünün stok sayısını panelden kontrol et. Hasarlı gelen ürünün adedini oradan düşersin.",
                "İki pazaryerinin siparişi de beş dakikada bir sorulur.",
            ],
            'faqs' => [
                ['q' => "Trendyol görsellerim n11'e de gider mi?", 'a' => "Trendyol'dan içe aktarılan görseller ürünle birlikte durur ve n11'e gönderilirken kullanılır. Hangi görselin hangi kanala gideceğini ürün ekranından seçersin."],
                ['q' => "appSecret e-postası gelmedi, ne yapabilirim?", 'a' => "Bu bilgiyi n11 gönderir, 34Pazar göremez. n11 satıcı desteğine API bilgilerinin yeniden iletilmesi için yazman gerekir."],
                ['q' => "n11'de satmayı bırakırsam Trendyol etkilenir mi?", 'a' => "Hayır. n11 bağlantısının gönderimlerini kapatırsın ya da bağlantıyı kaldırırsın. Trendyol ilanların ve stok kaydın olduğu gibi kalır."],
            ],
        ],
    ],

    'shopify-ebay' => [
        'channels' => ['shopify', 'ebay'],
        'works' => ['shopify' => ['product_import', 'inventory', 'price', 'order_import', 'shipment'], 'ebay' => ['publishing', 'inventory', 'price', 'order_import', 'shipment']],
        'manual' => ['ebay' => ['product_import']],
        'shot' => ['urunler-tablo', 'urunler-tablo'],
        'en' => [
            'seo' => ['Shopify eBay integration: list and sync stock', 'List your Shopify products on eBay and keep both quantities in step. What you need from eBay, which fields are required and what 34Pazar does not do.'],
            'h1' => 'List Shopify products on eBay without a second stock sheet.',
            'lead' => 'Your Shopify catalogue is the starting point. Pick products in the 34Pazar panel, publish them to an eBay site and let orders from both sides reduce one count.',
            'parts' => [
                ['Made for new eBay listings', 'Products travel from Shopify to eBay. 34Pazar creates the inventory item and the offer and then publishes the listing. Listings you created by hand on eBay are not imported, so plan which products start fresh and which stay outside this connection.', 'onaylar'],
                ['What eBay asks for before the first listing', 'An offer on eBay needs a shipping, a payment and a return policy, plus a stock location. You create these in your eBay seller account and enter their IDs once. If one is missing, 34Pazar names it during the connection check instead of failing on every product.', null],
                ['Category details are checked before sending', 'eBay categories have required item specifics such as brand, size or material. You map your Shopify category and options to them once. A product with a missing required value is held back and the missing field is shown by name.', 'urunler-tablo'],
                ['Shipping confirmation in both directions', 'Enter the carrier and tracking number in 34Pazar and it is sent to the channel the order came from, Shopify or eBay. The same number does not open a second shipment.', 'siparis-gonderildi'],
            ],
            'steps' => [
                ['Connect Shopify and import products', 'You create an app in your own Shopify admin; stock and price sending to Shopify start switched on.'],
                ['Create eBay developer keys', 'You need the App ID, the Cert ID and the RuName from your own eBay developer account.'],
                ['Choose the eBay site', 'Enter the marketplace, for example EBAY_US, EBAY_GB or EBAY_DE, with the location and policy IDs. Each eBay site is a separate connection.'],
                ['Approve access on eBay and publish', 'eBay opens its own permission page. After that you send a few products, check them on eBay and then send the rest.'],
            ],
            'limits' => [
                'Products are listed as new. Used or refurbished items are not covered.',
                'Listings are fixed price. Auctions stay in eBay.',
                'eBay orders are fetched every five minutes, Shopify orders arrive right away.',
                'eBay access has to be renewed by you from time to time. The panel warns you before it runs out.',
            ],
            'faqs' => [
                ['q' => 'My store is in pounds and I want to sell on eBay Germany. What happens to prices?', 'a' => 'eBay Germany only takes euros. If your product price is in another currency, it is not sent until you enter an eBay price in euros. Automatic conversion is available for prices kept in Turkish lira. A number in the wrong currency is never sent.'],
                ['q' => 'Does a stock update change my eBay title or description?', 'a' => 'No. Stock, price and product content are sent separately, and each can be switched off on its own.'],
                ['q' => 'Can I sell on eBay UK and eBay Germany at the same time?', 'a' => 'Yes. Add one connection per eBay site, each with its own policies, category mapping and prices. All of them use the same stock.'],
            ],
        ],
        'de' => [
            'seo' => ['Shopify mit eBay verbinden: Bestand abgleichen', 'Shopify-Produkte bei eBay einstellen und den Bestand gemeinsam führen. Welche eBay-Daten Sie brauchen, welche Angaben Pflicht sind und wo die Grenzen liegen.'],
            'h1' => 'Shopify-Produkte bei eBay verkaufen, mit einem Bestand.',
            'lead' => 'Sie wählen im 34Pazar-Panel Produkte aus Ihrem Shopify-Katalog und stellen sie bei eBay ein. Jede Bestellung senkt danach denselben Bestand.',
            'parts' => [
                ['Die Richtung ist Shopify zu eBay', '34Pazar legt bei eBay den Lagerartikel und das Angebot an und veröffentlicht es. Angebote, die Sie bei eBay von Hand erstellt haben, werden nicht importiert. Entscheiden Sie vorab, welche Produkte Sie neu einstellen.', 'onaylar'],
                ['Rahmenbedingungen gehören zum Konto', 'Für ein Angebot verlangt eBay Rahmenbedingungen für Versand, Zahlung und Rückgabe sowie einen Lagerstandort. Sie legen sie in Ihrem eBay-Verkäuferkonto an und tragen die IDs einmal ein. Fehlt etwas, nennt die Verbindungsprüfung genau dieses Feld.', null],
                ['Pflichtmerkmale vor dem Senden klären', 'Viele eBay-Kategorien verlangen Merkmale wie Marke, Größe oder Material. Sie ordnen Kategorie und Optionen einmal zu. Fehlt bei einem Produkt ein Pflichtwert, bleibt es im Panel stehen und der fehlende Wert wird genannt.', 'urunler-tablo'],
                ['Sendungsnummer einmal eintragen', 'Versanddienst und Sendungsnummer geben Sie in 34Pazar ein. Die Nummer geht an den Kanal, von dem die Bestellung stammt, also an Shopify oder an eBay.', 'siparis-gonderildi'],
            ],
            'steps' => [
                ['Shopify verbinden und Katalog importieren', 'Dafür legen Sie in Ihrer Shopify-Verwaltung eine eigene App an. Programmieren müssen Sie nicht.'],
                ['eBay-Entwicklerdaten bereitlegen', 'Gebraucht werden App ID, Cert ID und RuName aus Ihrem eigenen eBay-Entwicklerkonto.'],
                ['Marktplatz festlegen', 'Für eBay Deutschland tragen Sie EBAY_DE ein, dazu Standort und Rahmenbedingungen. Österreich oder Großbritannien sind jeweils eigene Verbindungen.'],
                ['Zugriff bei eBay freigeben und testen', 'Stellen Sie zunächst wenige Produkte ein und prüfen Sie diese bei eBay.'],
            ],
            'limits' => [
                'Artikel werden als neu eingestellt. Gebrauchte oder generalüberholte Ware ist nicht vorgesehen.',
                'Es gibt nur Festpreisangebote, Auktionen verwalten Sie weiter bei eBay.',
                'eBay-Bestellungen werden alle fünf Minuten abgerufen, Shopify-Bestellungen kommen sofort an.',
                'Rechtstexte und Herstellerangaben für Ihre Angebote pflegen Sie selbst. 34Pazar prüft sie nicht.',
            ],
            'faqs' => [
                ['q' => 'Mein Shop rechnet in Euro. Werden die Preise umgerechnet?', 'a' => 'Für eBay Deutschland ist das nicht nötig, der Preis geht in Euro hinaus. Verkaufen Sie auf einem eBay-Marktplatz mit anderer Währung, tragen Sie dort einen eigenen Preis ein. Ohne passenden Preis wird nichts gesendet.'],
                ['q' => 'Kann ich bei eBay teurer verkaufen als im eigenen Shop?', 'a' => 'Ja. Eine Preisregel für die eBay-Verbindung schlägt einen Prozentsatz oder Betrag auf und rundet das Ergebnis.'],
                ['q' => 'Was passiert, wenn das letzte Stück zweimal verkauft wird?', 'a' => 'Beide Bestellungen werden erfasst und der Artikel wird als Überverkauf markiert. An die Kanäle geht Bestand null. Ganz ausschließen lässt sich das wegen des Abrufs alle fünf Minuten nicht.'],
            ],
        ],
    ],

    'woocommerce-ebay' => [
        'channels' => ['woocommerce', 'ebay'],
        'works' => ['woocommerce' => ['product_import', 'inventory', 'price', 'order_import', 'shipment'], 'ebay' => ['publishing', 'inventory', 'price', 'order_import', 'shipment']],
        'manual' => ['ebay' => ['product_import']],
        'shot' => ['siparisler', 'siparisler-tablo'],
        'en' => [
            'seo' => ['WooCommerce eBay integration without a plugin', 'Connect WooCommerce through its REST API and publish products to eBay from a separate panel. How SKUs, stock settings and order tracking are handled.'],
            'h1' => 'Sell on eBay from WooCommerce, with nothing added to WordPress.',
            'lead' => '34Pazar runs outside your site. It reads your WooCommerce catalogue with a REST API key, publishes to eBay and writes the new stock number back to WordPress.',
            'parts' => [
                ['No extra plugin to keep updated', 'The key is created under Settings, Advanced, REST API with read and write permission. Listing and order work happens on our side, so a WordPress or theme update does not interrupt eBay. Delete the key and the connection ends.', 'kanal'],
                ['SKUs carry the whole connection', 'Each WooCommerce variation needs its own SKU. It becomes the key of the eBay item, and it is how an eBay order finds the right size or colour. Products without a SKU are skipped on import and listed by name so you can fix them.', 'urunler-tablo'],
                ['Stock management is switched on for synced products', 'WooCommerce ignores a quantity when "manage stock" is off. 34Pazar turns it on when it writes stock. Leave made-to-order products that you sell without a count out of the sync.', null],
                ['One dispatch list', 'WooCommerce and eBay orders are sorted together. Add the tracking number in the order and it goes back to the shop or to eBay.', 'siparisler-tablo'],
            ],
            'steps' => [
                ['Create the WooCommerce key', 'Your site has to be reachable over https. The connection is tested when you save it.'],
                ['Import the catalogue', 'Check titles and images at this point. eBay listings need at least one image.'],
                ['Connect your eBay developer keys', 'Enter App ID, Cert ID, RuName, the eBay site, your stock location and the three business policy IDs, then approve access on eBay.'],
                ['Map categories and publish', 'Map a WooCommerce category once and use it for every product in it.'],
            ],
            'limits' => [
                'Existing eBay listings are not pulled into WooCommerce.',
                'The GTIN/EAN field of WooCommerce is not read. If your eBay category requires an EAN, create those products in the panel or by CSV with their barcode first. The WooCommerce import then joins them by SKU.',
                'Shortcodes and page builder blocks in a WooCommerce description are of no use on eBay. Keep a plain description for products you list there.',
                'eBay messages, returns and disputes are handled in eBay.',
            ],
            'faqs' => [
                ['q' => 'Will the sync slow down my WordPress site?', 'a' => 'Products are read in pages and stock is written only when a number changes. Nothing is loaded on the pages your customers see.'],
                ['q' => 'What happens to eBay orders while my site is down?', 'a' => 'They still arrive in 34Pazar and reduce the stock. The current number is sent to WooCommerce when the site answers again.'],
                ['q' => 'Can I set a higher price on eBay to cover fees?', 'a' => 'Yes. Add a percentage or an amount to the eBay connection. Your WooCommerce price stays as it is.'],
            ],
        ],
        'de' => [
            'seo' => ['WooCommerce eBay Schnittstelle ohne Plugin', 'WooCommerce per REST-API anbinden und Produkte aus einem eigenen Panel bei eBay einstellen. So laufen Artikelnummern, Bestandsführung und Sendungsnummern.'],
            'h1' => 'Aus WooCommerce bei eBay verkaufen, ohne Plugin in WordPress.',
            'lead' => '34Pazar läuft außerhalb Ihrer Website. Es liest den Katalog über einen REST-API-Schlüssel, stellt Produkte bei eBay ein und schreibt den neuen Bestand zurück.',
            'parts' => [
                ['WordPress bleibt schlank', 'Den Schlüssel erstellen Sie in WooCommerce unter Einstellungen, Erweitert, REST-API mit Lese- und Schreibrechten. Ein Update von WordPress oder Theme unterbricht den Verkauf bei eBay nicht, weil dort nichts installiert ist.', 'kanal'],
                ['Jede Variante braucht ihre Artikelnummer', 'Über die Artikelnummer (SKU) findet eine eBay-Bestellung die richtige Größe oder Farbe. Produkte ohne Artikelnummer werden beim Import übersprungen und namentlich aufgeführt.', 'urunler-tablo'],
                ['Lagerverwaltung wird eingeschaltet', 'Ist die Lagerverwaltung bei einem Produkt aus, ignoriert WooCommerce jede Menge. 34Pazar schaltet sie beim Schreiben des Bestands ein. Produkte, die Sie bewusst ohne Menge verkaufen, lassen Sie besser außen vor.', null],
                ['Eine Liste für den Versand', 'Bestellungen aus dem Shop und von eBay stehen untereinander. Die Sendungsnummer tragen Sie in der Bestellung ein, sie wird an den jeweiligen Kanal übermittelt.', 'siparisler-tablo'],
            ],
            'steps' => [
                ['REST-API-Schlüssel anlegen', 'Ihr Shop muss über https erreichbar sein. Beim Speichern wird die Verbindung getestet.'],
                ['Katalog importieren', 'Prüfen Sie dabei Titel und Bilder. Ohne Bild nimmt eBay kein Angebot an.'],
                ['eBay-Zugang eintragen', 'App ID, Cert ID und RuName stammen aus dem eBay-Entwicklerkonto, Rahmenbedingungen und Standort aus Ihrem Verkäuferkonto.'],
                ['Kategorien zuordnen und einstellen', 'Eine WooCommerce-Kategorie ordnen Sie einmal zu, danach gilt das für alle Produkte darin.'],
            ],
            'limits' => [
                'Bestehende eBay-Angebote werden nicht nach WooCommerce übernommen.',
                'Das GTIN/EAN-Feld von WooCommerce wird nicht gelesen. Verlangt Ihre eBay-Kategorie eine EAN, legen Sie diese Produkte zuerst im Panel oder per CSV mit EAN an. Der Import aus WooCommerce führt sie danach über die Artikelnummer zusammen.',
                'Shortcodes und Bausteine aus Page-Buildern gehören nicht in die Beschreibung für eBay. Hinterlegen Sie dafür einen schlichten Text.',
                'Nachrichten, Rückgaben und Fälle bearbeiten Sie weiterhin direkt bei eBay.',
            ],
            'faqs' => [
                ['q' => 'Kann ich die Verbindung mit wenigen Produkten testen?', 'a' => 'Ja. Das Senden ist nach dem Verbinden ausgeschaltet. Sie schalten es ein, wählen einzelne Produkte aus und stellen erst diese ein.'],
                ['q' => 'Was geschieht mit Bestellungen, wenn mein Shop nicht erreichbar ist?', 'a' => 'eBay-Bestellungen werden trotzdem abgerufen und senken den Bestand in 34Pazar. Sobald der Shop wieder antwortet, erhält WooCommerce die aktuelle Menge.'],
                ['q' => 'Werden Mehrwertsteuer und Gebühren von eBay berechnet?', 'a' => '34Pazar sendet den Verkaufspreis, den Sie festlegen. Steuern und eBay-Gebühren rechnet das Panel nicht für Sie ab. Einen Aufschlag für Gebühren hinterlegen Sie als Preisregel.'],
            ],
        ],
    ],

    'shopify-kaufland' => [
        'channels' => ['shopify', 'kaufland'],
        'works' => ['shopify' => ['product_import', 'inventory', 'price', 'order_import', 'shipment'], 'kaufland' => ['product_import', 'inventory', 'price', 'order_import', 'shipment']],
        'manual' => ['kaufland' => ['publishing']],
        'shot' => ['kaufland', 'kaufland'],
        'en' => [
            'seo' => ['Shopify Kaufland integration for existing offers', 'Keep your Kaufland marketplace offers in step with Shopify stock and prices. How offers are matched, how countries work and what stays in the Seller Portal.'],
            'h1' => 'Keep your Kaufland offers supplied from Shopify stock.',
            'lead' => 'For sellers in Europe who already have offers on a Kaufland marketplace and update quantities by hand. 34Pazar joins them with your Shopify products and collects the orders.',
            'parts' => [
                ['Offers are created in the Seller Portal', 'Kaufland offers belong to an EAN in the Kaufland catalogue, and you create them there. 34Pazar then imports the offers you have. An offer with the same SKU as a Shopify product joins that product; a different SKU stays separate.', 'ice-aktar'],
                ['One connection per country', 'Germany, Austria, Czechia, Slovakia, Poland, France, Italy, Spain and the Netherlands can each be added as a storefront. They draw on the same stock, and each has its own price settings.', 'kaufland'],
                ['Currencies are never guessed', 'A euro price goes to a euro storefront as it is. For Poland or Czechia you enter a price in the local currency. Without one, no price is sent, so the offer keeps its current price.', 'fiyat-kurali'],
                ['Tracking goes back to Kaufland', 'Enter the carrier and the tracking number on the order page. Kaufland orders are reported to Kaufland, Shopify orders to Shopify.', 'siparis-gonderildi'],
            ],
            'steps' => [
                ['Import your Shopify catalogue', 'This sets SKUs, prices and the opening stock.'],
                ['Create a Kaufland API key', 'You find the Client Key and the Secret Key in the Seller Portal settings, under API configuration.'],
                ['Pick the storefront and import offers', 'Review products that did not join. In most cases the SKU differs by a space or a letter.'],
                ['Compare quantities, then switch on sending', 'Sending is off after connecting, so nothing changes on Kaufland while you check.'],
            ],
            'limits' => [
                'New offers, titles, descriptions and images are managed in the Kaufland Seller Portal.',
                'Kaufland orders are collected every five minutes. Two sales of the last item within that window are marked as oversold.',
                'Kaufland returns and customer messages stay in the Seller Portal.',
            ],
            'faqs' => [
                ['q' => 'Do I need a separate Shopify store per country?', 'a' => 'No. One Shopify store can supply several Kaufland storefronts. Each storefront is a separate connection in 34Pazar and uses the same stock count.'],
                ['q' => 'What if I change a price in the Seller Portal?', 'a' => 'It is not overwritten. 34Pazar shows both prices and you choose which one should apply.'],
                ['q' => 'Can I hold back some stock from Kaufland?', 'a' => 'The number sent is your available stock. If you want to stop selling on one storefront for a while, switch off stock sending for that connection and set the quantity in the Seller Portal.'],
            ],
        ],
        'de' => [
            'seo' => ['Shopify mit Kaufland verbinden: Bestand und Preis', 'Bestehende Angebote auf dem Kaufland-Marktplatz mit Ihrem Shopify-Bestand führen. Zuordnung, Länderauswahl, Versandmeldung und was Sie bei Kaufland anlegen.'],
            'h1' => 'Kaufland-Angebote aus dem Shopify-Bestand bedienen.',
            'lead' => 'Sie verkaufen bereits auf dem Marktplatz von Kaufland und führen die Mengen noch von Hand? 34Pazar hält Bestand und Preis Ihrer Angebote mit Shopify zusammen und holt die Bestellungen ab.',
            'parts' => [
                ['Für vorhandene Angebote gedacht', '34Pazar legt bei Kaufland keine neuen Produkte an. Ein Angebot erstellen Sie im Kaufland Seller Portal zu einer EAN aus dem dortigen Katalog. Danach importieren Sie Ihre Angebote, und was dieselbe Artikelnummer wie in Shopify trägt, wird zusammengeführt.', 'ice-aktar'],
                ['Jedes Land ist eine eigene Verbindung', 'Kaufland betreibt Marktplätze in mehreren Ländern. Beim Verbinden wählen Sie eines davon, etwa de, at, cz oder pl. Verkaufen Sie in zwei Ländern, richten Sie zwei Verbindungen ein, die denselben Bestand nutzen.', 'kaufland'],
                ['Preise mit Aufschlag statt Kopie', 'Die Verkaufsgebühr bei Kaufland muss in den Preis. Eine Preisregel schlägt dafür einen Prozentsatz oder Betrag auf Ihren Shopify-Preis auf. Ändern Sie einen Preis direkt im Seller Portal, zeigt das Panel die Abweichung und fragt, welcher Preis gelten soll.', 'fiyat-kurali'],
                ['Versandmeldung aus dem Panel', 'Nach dem Versand tragen Sie Versanddienst und Sendungsnummer in der Bestellung ein. 34Pazar übermittelt beides an Kaufland beziehungsweise an Shopify.', 'siparis-gonderildi'],
            ],
            'steps' => [
                ['Shopify-Katalog importieren', 'Shopify liefert Artikelnummern, Preise und den Anfangsbestand.'],
                ['API-Schlüssel bei Kaufland erstellen', 'Im Seller Portal finden Sie Client Key und Secret Key unter Einstellungen, API-Konfiguration.'],
                ['Land wählen und Angebote importieren', 'Die Artikelnummer Ihres Angebots bei Kaufland sollte der SKU in Shopify entsprechen. Abweichende Nummern gleichen Sie vorher an.'],
                ['Senden einschalten', 'Nach dem Verbinden ist es aus. Vergleichen Sie erst die Mengen, dann schalten Sie Bestand und Preise ein.'],
            ],
            'limits' => [
                'Neue Produkte und Produktdaten wie Titel oder Bilder pflegen Sie im Seller Portal.',
                'Bestellungen von Kaufland werden alle fünf Minuten abgerufen, nicht in Echtzeit.',
                'In Ländern ohne Euro brauchen Sie einen eigenen Preis in der Landeswährung, sonst wird kein Preis gesendet.',
            ],
            'faqs' => [
                ['q' => 'Kann ich meine Shopify-Produkte automatisch bei Kaufland einstellen?', 'a' => 'Nein. Angebote legen Sie im Kaufland Seller Portal an. 34Pazar übernimmt danach Bestand, Preis, Bestellungen und Versandmeldung.'],
                ['q' => 'Meine Artikelnummern sind in beiden Systemen verschieden. Geht das trotzdem?', 'a' => 'Die Zuordnung läuft über die Artikelnummer. Unterschiedliche Nummern erscheinen als zwei Produkte mit getrenntem Bestand. Gleichen Sie die Nummern an, bevor Sie das Senden einschalten.'],
                ['q' => 'Woran erkenne ich, dass der Bestand bei Kaufland stimmt?', 'a' => '34Pazar liest den Bestand regelmäßig aus und vergleicht ihn mit dem eigenen. Weicht er ab, wird er korrigiert und die Korrektur im Panel angezeigt.'],
            ],
        ],
    ],

    'woocommerce-kaufland' => [
        'channels' => ['woocommerce', 'kaufland'],
        'works' => ['woocommerce' => ['product_import', 'inventory', 'price', 'order_import', 'shipment'], 'kaufland' => ['product_import', 'inventory', 'price', 'order_import', 'shipment']],
        'manual' => ['kaufland' => ['publishing']],
        'shot' => ['siparisler-tablo', 'siparisler-tablo'],
        'de' => [
            'seo' => ['WooCommerce Kaufland Schnittstelle für Bestand', 'WooCommerce und den Kaufland-Marktplatz aus einem Bestand führen. Ohne WordPress-Plugin, mit Abgleich über die Artikelnummer und Versandmeldung aus dem Panel.'],
            'h1' => 'WooCommerce-Shop und Kaufland teilen sich ein Lager.',
            'lead' => 'Ein Verkauf bei Kaufland senkt die Menge in Ihrem WooCommerce-Shop, ein Verkauf im Shop die Menge bei Kaufland. Die Verbindung läuft über die Schnittstellen beider Systeme, in WordPress wird nichts installiert.',
            'parts' => [
                ['Erst die Artikelnummern, dann die Verbindung', 'WooCommerce lässt Varianten ohne Artikelnummer zu, Kaufland-Angebote führen oft eine andere Nummer als der Shop. Beides verhindert die Zuordnung. Vergeben Sie deshalb vor dem Import für jede Variante eine SKU und tragen Sie dieselbe Nummer bei Ihrem Kaufland-Angebot ein.', 'urunler-tablo'],
                ['Die EAN bleibt bei Kaufland', 'Ihr Angebot hängt im Kaufland-Katalog an einer EAN, angelegt wird es im Seller Portal. Für den laufenden Bestandsabgleich braucht WooCommerce keine EAN, hier zählt nur die Artikelnummer.', null],
                ['Bestand aus einem Lager, Preise getrennt', 'Im Shop verkaufen Sie ohne Verkaufsgebühr, bei Kaufland mit. Hinterlegen Sie für Kaufland einen Aufschlag. Der Preis im Shop bleibt unverändert, auch wenn Sie den Aufschlag später anpassen.', 'fiyat-kurali'],
                ['Bestellungen nach Kanal filtern', 'Shop- und Marktplatzbestellungen stehen in einer Liste. Filtern Sie nach offenen Sendungen und tragen Sie die Sendungsnummer ein. Sie wird an WooCommerce oder Kaufland gemeldet, je nachdem, woher die Bestellung kam.', 'siparis-gonderildi'],
            ],
            'steps' => [
                ['REST-API-Schlüssel in WooCommerce anlegen', 'Mit Lese- und Schreibrechten, sonst kann der Bestand nicht zurückgeschrieben werden.'],
                ['Shop-Katalog importieren', 'Produkte ohne Artikelnummer werden übersprungen und in der Auswertung genannt. Ergänzen Sie die Nummer und importieren Sie erneut.'],
                ['Kaufland-Schlüssel eintragen und Land wählen', 'Client Key und Secret Key erstellen Sie im Seller Portal. Für Deutschland wählen Sie de.'],
                ['Angebote importieren und Mengen vergleichen', 'Maßgeblich ist der Bestand im Panel, beim Import wird er nicht überschrieben. Danach schalten Sie das Senden ein.'],
            ],
            'limits' => [
                '34Pazar erstellt keine neuen Angebote bei Kaufland und überträgt keine Produkttexte dorthin.',
                'WooCommerce meldet Bestellungen sofort, Kaufland wird alle fünf Minuten abgefragt.',
                'Rechnungen für deutsche Kunden und die Übergabe an die Buchhaltung erledigen Sie mit Ihrem bisherigen Programm.',
            ],
            'faqs' => [
                ['q' => 'Belastet die Anbindung meinen WordPress-Server?', 'a' => 'Die Verarbeitung läuft auf unserer Seite. Ihr Shop beantwortet nur einzelne Anfragen über die REST-API, etwa beim Import oder wenn sich eine Menge ändert.'],
                ['q' => 'Kann ich später auch eBay anschließen?', 'a' => 'Ja. eBay kommt als weitere Verbindung hinzu und greift auf denselben Bestand zu. Anders als bei Kaufland können Sie dort neue Angebote aus dem Panel einstellen.'],
                ['q' => 'Was passiert bei einer stornierten Kaufland-Bestellung?', 'a' => 'Die Menge wird dem Bestand wieder gutgeschrieben und an WooCommerce gesendet. Dieselbe Stornierung wird nur einmal gezählt.'],
            ],
        ],
    ],
];
