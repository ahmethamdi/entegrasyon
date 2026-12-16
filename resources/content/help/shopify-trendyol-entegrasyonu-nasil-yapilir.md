---
title: "Shopify Trendyol entegrasyonu nasıl yapılır?"
description: "Shopify mağazanı ve Trendyol hesabını 34Pazar'a bağla, ürünleri SKU ile eşleştir, stoğu tek yerden yönet. Adım adım kurulum ve sık takılınan yerler."
published_at: 2026-12-16
tags: [shopify, trendyol, entegrasyon, stok yönetimi]
---

Shopify ile Trendyol arasında doğrudan bir bağ kurulmaz. İki kanalı da 34Pazar'a bağlarsın, ürünler SKU ile tek bir katalogda buluşur ve stok o katalogdan iki kanala gider.

## Başlamadan önce gerekenler

- Bir 34Pazar hesabı. Yoksa [kayıt ol](/register).
- Shopify yönetimine erişim (uygulama oluşturabilen bir kullanıcı).
- Trendyol Satıcı Paneli'nde Hesap Bilgilerim → Entegrasyon Bilgileri sayfasına erişim.
- Ürünlerinde düzenli bir stok kodu. Eşleşme SKU ile yapılır; iki kanalda aynı ürün aynı kodu taşımalı. Kod düzeni için [SKU rehberine](/blog/stok-kodu-sku-duzeni-cok-kanalli-satis) bak.

## Adım 1: Shopify'ı bağla

Shopify'da kendi mağazan için bir uygulama açıp 34Pazar'a bağlarsın. Kodlama gerekmez.

1. Shopify yönetiminde sol altta Ayarlar'a, sonra Uygulamalar'a gir.
2. Uygulama geliştir'e, ardından Dev Dashboard'da uygulama oluştur'a bas.
3. Uygulama oluştur'a bas, ad olarak "34Pazar" yaz ve Oluştur'a bas.
4. Sürüm sayfasında Uygulama adresi alanını olduğu gibi bırak, Webhook API sürümü olarak 2026-01'i seç. İzinler kutusuna şunu aynen yapıştır: `write_products,write_inventory,read_locations,read_orders,write_merchant_managed_fulfillment_orders`
5. Yayınla'ya, açılan pencerede bir kez daha Yayınla'ya bas.
6. Kurulumlar bölümünde Uygulamayı kur'a bas, mağazanı seç ve onayla.
7. Ayarlar sekmesindeki Client ID ve Client secret'ı kopyala.
8. 34Pazar panelinde Kanallar → Mağaza bağla → Shopify. Mağaza adresini xxx.myshopify.com biçiminde yaz, Client ID ve Client secret'ı yapıştır, kaydet.

Mağazanda birden fazla depo varsa Kanallar ekranı stoğun hangi depoya yazılacağını sorar. Seçmeden bağlantı tamamlanmaz. Ayrıntılar [Shopify bağlama rehberinde](/yardim/shopify).

## Adım 2: Trendyol'u bağla

1. Trendyol Satıcı Paneli → Hesap Bilgilerim → Entegrasyon Bilgileri sayfasını aç.
2. API key, API secret ve Satıcı ID değerlerini al.
3. 34Pazar'da Kanallar → Mağaza bağla → Trendyol. Üç değeri gir.
4. İsteğe bağlı alanları doldur ya da boş bırak: entegratör adı (boşsa "SelfIntegration"), varsayılan KDV (boşsa %20), varsayılan desi (boşsa 1), sevkiyat ve iade adresi kimliği (boşsa Trendyol'daki varsayılan adresin).
5. Bağla ve doğrula'ya bas. 34Pazar bağlantıyı Trendyol'da dener ve sonucu Kanallar ekranında gösterir.

Alanların tek tek açıklaması [Trendyol bağlama rehberinde](/yardim/trendyol) ve [Trendyol API entegrasyonu yazısında](/yardim/trendyol-api-entegrasyonu-nasil-yapilir).

## Adım 3: Ürünleri tek katalogda topla

Ürünler → Toplu içe aktarma → Kanaldan çek bölümünde Shopify bağlantını seç ve Ürünleri çek'e bas. Yeni SKU'lar ürün olarak açılır, açılış stoğu Shopify'daki sayıdır.

Ürünlerin Trendyol'da da varsa aynı ekrandan Trendyol bağlantısını seçip bir kez daha çek. Trendyol'daki stok kodu (yoksa barkod) katalogdaki bir SKU ile aynıysa ürün yeniden açılmaz, Trendyol'daki ilana bağlanır. Var olan SKU'da stoğa dokunulmaz.

## Adım 4: Trendyol'a yeni ürün gönder

Trendyol'da henüz olmayan ürün için şunlar tamam olmalı:

- **Kategori eşleştirme:** Ürünün iç kategorisi Trendyol'da bir kategoriye eşlenmiş olmalı. Eksikse Kategori eşleştirme ekranından tamamla.
- **Marka:** Boş olamaz ve Trendyol'daki marka adıyla harfi harfine aynı olmalı.
- **Barkod:** Yoksa SKU barkod olarak kullanılır. İkisi de yoksa gönderim durur.
- **Görsel:** En az bir HTTPS görsel. En fazla 8 görsel gider.

Sonra Kanallar ekranında Trendyol kartındaki "Kanala yazma izinleri" bölümünden Ürün yayını iznini aç ve Ürünler ekranında Kanala gönder'e bas.

## Adım 5: Gönderim izinlerini kontrol et

Shopify bağlantısında stok ve fiyat gönderimi açık başlar, ürün yayını kapalı kalır. Trendyol bağlantısında ürün yayını, fiyat ve stok gönderimi kapalı başlar. Trendyol'a stok gitmesi için Stok gönderimi'ni açman gerekir.

## Bağlandıktan sonra ne olur?

- Stok 34Pazar'daki defterden yönetilir. Bir kanalda satış olunca stok düşer, yeni sayı diğer kanala gider.
- Shopify siparişleri webhook ile gelir. Kaçan webhook için sipariş mutabakatı otuz dakikada bir çalışır.
- Trendyol webhook göndermez. Trendyol siparişleri beş dakikada bir yoklanır.
- İptal ve iade stoğu geri ekler.
- Stok mutabakatı kanaldaki sayıyı bizdekiyle karşılaştırır ve farkı düzeltir. Fiyatta fark bulunursa düzeltilmez, sana sorulur. Farklar Fiyat ve stok kontrolü ekranında görünür.
- İçe aktarma, bağladığı Trendyol ilanına o an stok göndermez. Trendyol'daki sayı, ürünün stoğu bir sonraki değiştiğinde ya da mutabakat farkı bulduğunda düzelir.
- Trendyol'a gönderilen ürün önce onaydan geçer. Onay durumu saatte bir kontrol edilir. Onaylanmamış ürüne stok gönderilmez.

## Sık takılınan yerler

- **Trendyol'dan içe aktarma fiyatı değiştirdi.** Var olan SKU'da içe aktarma başlık, açıklama, marka ve fiyatı kanaldakiyle günceller. Shopify'da fiyat gönderimi açıksa bu fiyat Shopify'a da gider. İki kanalda farklı fiyat istiyorsan Trendyol'dan çekmeden önce Shopify'ın Fiyat gönderimi'ni kapat ve Kanallar ekranındaki Fiyat kuralı ile Trendyol fiyatını ayrıca tanımla.
- **"Bu mağaza başka bir hesaba bağlı."** Bir mağaza ya da Trendyol satıcı hesabı yalnız tek bir 34Pazar hesabına bağlanabilir.
- **Shopify "erişim anahtarı vermedi" diyor.** Uygulamanın yayınlanmış ve mağazana kurulu olduğunu kontrol et. Client secret'ı Shopify'da değiştirirsen 34Pazar'da da güncelle; yoksa bağlantı bir gün içinde durur.
- **Entegratör adı 403 aldı.** Kayıtlı bir entegratör firması değilsen alanı boş bırak.
- **Ürün Trendyol'da görünmüyor.** Onay bekliyordur. Reddedilirse sebebi Kanal onayları ekranında yazar.

## Sık sorulanlar

### Shopify App Store'dan bir uygulama kurmam gerekiyor mu?

Hayır. Bağlantı kendi Shopify yönetiminde açtığın uygulamayla kurulur. Client ID ve Client secret'ı 34Pazar'a verirsin, erişim anahtarını 34Pazar kendisi alır.

### Trendyol'daki ürünlerim kopya açılır mı?

Gönderimden önce aynı barkodlu ürün Trendyol'da aranır. Onaylı ya da onay bekleyen bir ürün varsa yenisi yaratılmaz.

### Stok hangi kanaldaki sayıya göre tutulur?

34Pazar'daki defterdeki sayıya göre. Kanaldaki stok yalnız katalogda hiç olmayan yeni bir ürün içe aktarılırken açılış hareketi olarak yazılır.

### Stok eksiye düşerse ne olur?

Bakiye eksiye düşer ve satır fazla satış olarak işaretlenir. Kanallara sıfır gider. Konunun ayrıntısı [fazla satış yazısında](/blog/fazla-satis-overselling-nedir-nasil-onlenir).
