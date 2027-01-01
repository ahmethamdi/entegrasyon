<?php

use App\Support\Site\SiteUrl;

/**
 * /sozluk terimleri: kısa tanım + varsa konunun asıl sayfası. `id` adrestir
 * (/sozluk#sku) ve dışarıdan bağlanır, yeniden adlandırılmaz. Alfabetik
 * sırayı görünüm verir. Yazıda ayrıntı gerekiyorsa buraya değil o sayfaya
 * yazılır; sözlük kısa cevaptır.
 */
$cozum = fn (string $slug): string => (string) SiteUrl::find('solution', 'tr', $slug);
$arac = fn (string $slug): string => (string) SiteUrl::find('tool', 'tr', $slug);

return [
    ['id' => 'ana-urun-kodu', 'term' => 'Ana ürün kodu (model kodu)', 'text' => 'Bir ürünün renk ve beden seçeneklerini aynı ilanda toplayan ortak kod. Siyah S ile siyah M aynı ana ürün kodunu, ayrı barkodları taşır. Kod satırdan satıra değişirse seçenekler ayrı ilan olarak açılır.', 'link' => ['Trendyol zorunlu alanları', '/blog/trendyol-urun-neden-reddedilir-zorunlu-alanlar']],
    ['id' => 'api', 'term' => 'API', 'text' => 'İki yazılımın birbirine doğrudan istek gönderdiği kapı. Pazaryeri API bilgileri (satıcı numarası, anahtar, parola), bir panelin senin adına stok göndermesini ve sipariş okumasını sağlar. Bu bilgiler parola gibi korunur.', 'link' => ['Trendyol API bilgileri nereden alınır?', '/yardim/trendyol-api-entegrasyonu-nasil-yapilir']],
    ['id' => 'barkod', 'term' => 'Barkod', 'text' => 'Ürünün kasada ya da depoda okutulan numarası ve çizgileri. Aynı ürünü satan herkes aynı barkodu kullanır. Her renk ve bedenin barkodu ayrıdır.', 'link' => ['Ürün barkodu nasıl alınır?', '/blog/barkod-nasil-alinir-gs1-ean-13']],
    ['id' => 'buybox', 'term' => 'Buybox', 'text' => 'Aynı ürünü birkaç satıcı satıyorsa ürün sayfasında öne çıkan satıcının yeri. "Sepete ekle" düğmesine basan müşteri varsayılan olarak bu satıcıdan alır. Kimin öne çıkacağını pazaryeri kendi ölçütleriyle belirler; fiyat bunlardan yalnız biridir.', 'link' => null],
    ['id' => 'cayma-hakki', 'term' => 'Cayma hakkı', 'text' => 'Tüketicinin mesafeli satışta 14 gün içinde sebep göstermeden ürünü iade edebilmesi. Kişiye özel üretilen ya da ambalajı açılınca hijyen açısından iadesi uygun olmayan ürünler gibi istisnaları vardır.', 'link' => ['İade süresi ve stok', '/blog/iade-gelen-urun-stoga-nasil-alinir']],
    ['id' => 'desi', 'term' => 'Desi', 'text' => 'Paketin kapladığı hacmin kargo ölçüsü. Yurt içi kargoda yaygın hesap en x boy x yükseklik (cm) / 3000 şeklindedir. 30 x 20 x 15 cm bir koli 3 desi eder. Kargo firması ağırlık ile desiden büyük olanı ücretlendirir; böleni kendi sözleşmenden doğrula.', 'link' => ['Kargoyu kâra kat', $arac('kar-hesaplama')]],
    ['id' => 'e-arsiv-fatura', 'term' => 'E-arşiv fatura', 'text' => 'E-fatura uygulamasına kayıtlı olmayan alıcıya kesilen elektronik fatura. İnternetten alışveriş yapan bireysel müşterinin faturası çoğunlukla budur.', 'link' => ['2027 e-arşiv kuralları', '/blog/internetten-satista-e-arsiv-fatura-2027']],
    ['id' => 'e-fatura', 'term' => 'E-fatura', 'text' => 'Satıcının da alıcının da e-fatura uygulamasına kayıtlı olduğu satışta kesilen belge. Gelir İdaresi sistemi üzerinden alıcının kutusuna düşer.', 'link' => ['Siparişten fatura kesmek', $cozum('e-fatura')]],
    ['id' => 'ean-13', 'term' => 'EAN-13', 'text' => 'Perakende ürünlerdeki 13 haneli barkod. Son hane, öncekilerden hesaplanan kontrol hanesidir; tek bir rakam yanlış yazıldığında hesap tutmaz.', 'link' => ['EAN-13 kontrol et', $arac('barkod-kontrol')]],
    ['id' => 'entegrator', 'term' => 'Özel entegratör', 'text' => 'Elektronik faturayı senin adına oluşturup Gelir İdaresi sistemine ileten, izinli firma. Pazaryeri entegrasyonu yapan yazılımla karıştırılır; ikisi ayrı hizmettir.', 'link' => null],
    ['id' => 'erp', 'term' => 'ERP', 'text' => 'Satın alma, stok, üretim, muhasebe gibi işleri tek kayıtta tutan şirket yazılımı. Pazaryeri siparişini ERP\'ye taşımak çoğunlukla ayrı bir bağlantı ister.', 'link' => null],
    ['id' => 'fazla-satis', 'term' => 'Fazla satış (overselling)', 'text' => 'Elde olandan çok ürün satmak. Son ürün iki kanalda aynı dakikalarda satılınca ya da bir kanaldaki stok geç güncellenince olur.', 'link' => ['Fazla satış nasıl önlenir?', '/blog/fazla-satis-overselling-nedir-nasil-onlenir']],
    ['id' => 'gs1', 'term' => 'GS1', 'text' => 'Barkod numaralarını dağıtan uluslararası kuruluş. Firma, ülkesindeki GS1 üyeliğiyle kendine ait bir önek alır ve ürün numaralarını bu önekle kurar.', 'link' => null],
    ['id' => 'gtin', 'term' => 'GTIN', 'text' => 'Küresel ticari ürün numarası. EAN-13, EAN-8 ve UPC bu ailenin farklı uzunluktaki üyeleridir. Bir pazaryeri GTIN istiyorsa ürünün üzerindeki EAN numarasını yazarsın.', 'link' => null],
    ['id' => 'katalog-eslesmesi', 'term' => 'Katalog eşleşmesi', 'text' => 'Ürünün pazaryerinde zaten kayıtlı olan ürün sayfasına barkodla bağlanması. Yeni sayfa açılmaz; fiyatın ve stoğun var olan sayfaya eklenir.', 'link' => null],
    ['id' => 'kategori-esleme', 'term' => 'Kategori eşleme', 'text' => 'Kendi kategorinin pazaryerinin kategori ağacındaki karşılığını seçmek. Seçtiğin kategori, doldurman gereken zorunlu özellikleri de belirler.', 'link' => ['Siteden pazaryerine açılmak', $cozum('pazaryerine-acilma')]],
    ['id' => 'komisyon', 'term' => 'Komisyon', 'text' => 'Pazaryerinin satıştan aldığı pay. Oran kategoriye ve satıcıya göre değişir; güncel oranın satıcı panelinde yazar. Kâr hesabında satış fiyatı üzerinden düşülür.', 'link' => ['Pazaryeri kâr hesaplama', $arac('kar-hesaplama')]],
    ['id' => 'kar-marji', 'term' => 'Kâr marjı', 'text' => 'Kârın satış fiyatına oranı. 500 TL\'lik satıştan 100 TL kalıyorsa marj yüzde 20\'dir. Aynı ürünün maliyeti 400 TL ise maliyete göre kâr yüzde 25 eder; iki oranı karıştırmak fiyatı olduğundan düşük kurdurur.', 'link' => ['Satış fiyatı hesaplama', $arac('satis-fiyati-hesaplama')]],
    ['id' => 'mutabakat', 'term' => 'Mutabakat', 'text' => 'İki kaydın birbirini tutup tutmadığını denetlemek. Stokta kanaldaki sayıyla asıl sayıyı, ödemede pazaryerinin yatırdığı tutarla siparişlerini karşılaştırırsın.', 'link' => ['Stok senkronu nasıl denetlenir?', $cozum('stok-senkronu')]],
    ['id' => 'sku', 'term' => 'SKU (stok kodu)', 'text' => 'Satıcının kendi ürününe verdiği kod. Barkoddan farkı, kuralını senin koymandır. Aynı ürün bütün kanallarda aynı SKU\'yu taşırsa sipariş doğru ürünün stoğunu düşürür.', 'link' => ['SKU düzeni nasıl kurulur?', '/blog/stok-kodu-sku-duzeni-cok-kanalli-satis']],
    ['id' => 'stok-senkronizasyonu', 'term' => 'Stok senkronizasyonu', 'text' => 'Bir kanaldaki satıştan sonra öteki kanallardaki sayının da düşürülmesi. Kanalın siparişi bildirme süresi kadar gecikme içerir, tam anlamıyla aynı anda olmaz.', 'link' => ['Stok senkronu', $cozum('stok-senkronu')]],
    ['id' => 'varyant', 'term' => 'Varyant', 'text' => 'Bir ürünün ayrı satılan seçeneği: renk, beden, hacim. Her varyantın stoğu ayrı tutulur. Toplamda 10 adet görünen bir tişörtün M bedeni bitmiş olabilir.', 'link' => null],
    ['id' => 'webhook', 'term' => 'Webhook', 'text' => 'Bir olay olduğunda sistemin karşı tarafa kendiliğinden haber vermesi. Shopify yeni siparişi böyle bildirir. Bu bildirimi vermeyen kanala siparişler belli aralıklarla sorulur.', 'link' => null],
    ['id' => 'xml', 'term' => 'XML ürün beslemesi', 'text' => 'Tedarikçinin ürün, fiyat ve stok listesini yayımladığı, yazılımların okuduğu dosya. Adresini panele verirsin, liste değiştikçe ürünlerin güncellenir.', 'link' => ['Tedarikçi XML\'i bağlamak', $cozum('tedarikci-xml')]],
    ['id' => 'yeniden-siparis-noktasi', 'term' => 'Yeniden sipariş noktası', 'text' => 'Tedarikçiye sipariş vermen gereken stok seviyesi. Günlük ortalama satışı tedarik süresiyle çarpıp emniyet payını eklersin.', 'link' => ['Örnek hesap', '/blog/e-ticaret-stok-takibi-nasil-yapilir']],
];
