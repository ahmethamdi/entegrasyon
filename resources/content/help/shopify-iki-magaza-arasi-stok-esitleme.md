---
title: "Shopify'da iki mağaza arası stok eşitleme nasıl yapılır?"
seo_title: "Shopify iki mağaza arası stok eşitleme"
description: "İki Shopify mağazasını aynı 34Pazar hesabına bağla, ürünleri SKU ile eşleştir, stoğu tek defterden iki mağazaya gönder. Adımlar ve dikkat edilecekler."
published_at: 2026-12-16
tags: [shopify, stok yönetimi, çoklu mağaza, stok senkronizasyonu]
---

Shopify iki ayrı mağazanın stoğunu kendisi eşitlemez. İki mağazayı da aynı 34Pazar hesabına ayrı bağlantı olarak bağlarsın; aynı SKU'yu taşıyan ürünler tek ürünün iki ilanı olur ve stok tek bir defterden iki mağazaya gider.

## Gerekenler

- Bir 34Pazar hesabı. Yoksa [kayıt ol](/register).
- Her iki Shopify mağazasında yönetici erişimi.
- İki mağazada aynı ürünün aynı SKU'yu taşıması. Eşleşme SKU ile yapılır. Kod düzeni için [SKU rehberine](/blog/stok-kodu-sku-duzeni-cok-kanalli-satis) bak.
- Planında iki kanal bağlantısına yer. Her mağaza ayrı bir bağlantı sayılır ve planın kanal bağlantısı sayısını sınırlar. Kota dolarsa ikinci mağaza bağlanmaz, panel sebebini yazar.

## Neden iki ayrı bağlantı?

34Pazar'da bir Shopify bağlantısının kimliği mağazanın xxx.myshopify.com adresidir. Farklı adresli iki mağaza iki ayrı bağlantı olur ve aynı hesapta yan yana durur. Bağlarken Etiket alanına ayırt edici bir ad yaz (örneğin "TR Mağaza" ve "DE Mağaza"). Etiketi yalnız sen görürsün.

Bir mağaza yalnız tek bir 34Pazar hesabına bağlanabilir.

## Adım 1: Birinci mağazayı bağla

Birinci mağazanın Shopify yönetiminde kendi uygulamanı aç:

1. Ayarlar → Uygulamalar → Uygulama geliştir → Dev Dashboard'da uygulama oluştur.
2. Uygulama oluştur'a bas, ad olarak "34Pazar" yaz, Oluştur'a bas.
3. Uygulama adresi alanını olduğu gibi bırak, Webhook API sürümü olarak 2026-01'i seç, İzinler kutusuna şunu yapıştır: `write_products,write_inventory,read_locations,read_orders,write_merchant_managed_fulfillment_orders`
4. Yayınla'ya, sonra açılan pencerede bir kez daha Yayınla'ya bas.
5. Kurulumlar bölümünde Uygulamayı kur'a bas, mağazanı seç ve onayla.
6. Ayarlar sekmesinden Client ID ve Client secret'ı kopyala.
7. 34Pazar'da Kanallar → Mağaza bağla → Shopify. Etiketi, mağaza adresini ve iki değeri gir, kaydet.

Mağazada birden fazla depo varsa stoğun hangi depoya yazılacağını Kanallar ekranında seç. Ayrıntılar [Shopify bağlama rehberinde](/yardim/shopify).

## Adım 2: Ürünleri birinci mağazadan çek

Ürünler → Toplu içe aktarma → Kanaldan çek bölümünde birinci mağazanın bağlantısını seç ve Ürünleri çek'e bas. Her SKU bir ürün olarak açılır. Açılış stoğu bu mağazadaki sayıdır.

Bu yüzden stok sayısı daha doğru olan mağazayı birinci sıraya al. Emin değilsen önce rafta say ve sayıyı o mağazada düzelt.

## Adım 3: İkinci mağazayı bağla

İkinci mağazanın Shopify yönetiminde aynı uygulama adımlarını tekrarla. Her mağaza kendi uygulamasını ve kendi Client ID ile Client secret'ını kullanır. Sonra 34Pazar'da ikinci bir Shopify bağlantısı aç.

Shopify bağlantısında stok ve fiyat gönderimi açık başlar. İkinci mağazadan ürün çekmeden önce bu bağlantının ve birinci mağazanın Fiyat gönderimi ayarına bak (aşağıdaki "Sık takılınan yerler").

## Adım 4: İkinci mağazadan ürünleri çek

Aynı ekrandan bu kez ikinci mağazanın bağlantısını seç ve Ürünleri çek'e bas.

- Katalogda olan bir SKU yeniden açılmaz. İkinci mağazadaki ilan aynı ürüne bağlanır ve stoğa dokunulmaz.
- Katalogda olmayan bir SKU yeni ürün olarak açılır. Açılış stoğu ikinci mağazadaki sayıdır.
- SKU'su boş ürün için 34Pazar bir SKU üretir ve ilanı ona bağlar. Ama bu ürün diğer mağazadakiyle eşleşmez. Eşleşmesini istediğin ürünlere içe aktarmadan önce iki mağazada aynı SKU'yu yaz.

## Bağlandıktan sonra ne olur?

- Stok tek defterden yönetilir. İki mağazaya aynı sayı gider.
- Bir mağazada sipariş gelince stok düşer ve yeni sayı diğer mağazaya gönderilir. Shopify siparişleri webhook ile gelir; kaçan webhook için sipariş mutabakatı otuz dakikada bir çalışır.
- İptal ve iade stoğu geri ekler.
- Stok mutabakatı her mağazadaki sayıyı bizdekiyle karşılaştırır ve farkı düzeltir. Turlar otomatik çalışır: sıcak beş dakikada, ılık saatlik, soğuk günlük. Bulunan farklar Fiyat ve stok kontrolü ekranında görünür.
- İçe aktarma, bağladığı ilana o an stok göndermez. İkinci mağazadaki sayı, ürünün stoğu bir sonraki değiştiğinde ya da mutabakat farkı bulduğunda defterdeki sayıya çekilir. Başta iki mağazanın sayısı farklıysa beklemek yerine ikinci mağazada elle düzelt.
- Stok eksiye düşerse satır fazla satış olarak işaretlenir ve iki mağazaya da sıfır gider. Ayrıntı [fazla satış yazısında](/blog/fazla-satis-overselling-nedir-nasil-onlenir).

## Yalnız bir mağazada olan ürünler

Birinci mağazada olup ikinci mağazada olmayan bir ürünü ikinci mağazada açmak için o bağlantıda Ürün yayını iznini aç ve ürünü Kanala gönder ile gönder. Ürün yayını iki bağlantıda da kapalı başlar. Gönderimden önce aynı SKU ile bir ürün o mağazada aranır; bulunursa yenisi yaratılmaz.

## Sık takılınan yerler

- **İçe aktarma fiyatları değiştirdi.** Var olan SKU'da içe aktarma başlığı, açıklamayı, markayı ve fiyatı çekilen mağazadakiyle günceller. Fiyat değişince birinci mağazanın Fiyat gönderimi açıksa yeni fiyat oraya da gider. İki mağazada farklı fiyat istiyorsan ikinci mağazadan çekmeden önce birinci mağazanın Fiyat gönderimi'ni kapat. Kalıcı fark için her bağlantıda Fiyat kuralı tanımla.
- **"Bu mağaza başka bir hesaba bağlı."** Mağaza başka bir 34Pazar hesabına bağlı. Bir mağaza yalnız tek hesaba bağlanabilir.
- **Kota hatası.** İkinci mağaza yeni bir kanal bağlantısı sayılır. Var olan bir bağlantının anahtarını yenilemek kotadan düşmez.
- **Stok bir depoya yazılıyor, diğerine yazılmıyor.** Her bağlantı tek bir Shopify deposuna yazar. Doğru depoyu Kanallar ekranında seç.
- **Bağlantı bir gün sonra durdu.** Client secret'ı Shopify'da değiştirdiysen 34Pazar'da da güncelle.

## Sık sorulanlar

### Shopify'ın kendi ayarlarıyla iki mağazanın stoğunu eşitleyebilir miyim?

Her Shopify mağazası kendi stoğunu tutar. Bu yazıdaki yöntemde iki mağaza da stoğu 34Pazar'daki tek defterden alır.

### İki mağazada farklı para birimi var, sorun olur mu?

Stok için olmaz; stok adet olarak gider. Fiyatı iki mağazada ayrı tutmak için her bağlantıda Fiyat kuralı kullan ya da fiyat gönderimini bir mağazada kapat.

### Üçüncü bir kanal eklersem ne olur?

Aynı SKU ile eşleşir ve stoğu aynı defterden alır. Trendyol eklemek için [Shopify Trendyol entegrasyonu](/yardim/shopify-trendyol-entegrasyonu-nasil-yapilir) ve [Trendyol API entegrasyonu](/yardim/trendyol-api-entegrasyonu-nasil-yapilir) yazılarına bak.

### Bir mağazanın bağlantısı sağlıksız olursa ürünlerim silinir mi?

Hayır. Sağlıksız bağlantıya yeni iş gönderilmez ama bağlantı ve geçmişi silinmez. Sorunu giderip sağlık kontrolünü yeniden çalıştır.
