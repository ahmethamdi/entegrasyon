---
title: "N11 entegrasyonu nasıl yapılır? API hesabı, mağaza ayarları ve Shopify ile kullanım"
seo_title: "N11 entegrasyonu nasıl yapılır? API ve ayarlar"
description: "N11 Satıcı Ofisi'nde API hesabı aç, appKey ve appSecret ile mağazanı 34Pazar'a bağla. KDV, teslimat şablonu, hazırlık süresi ve Shopify ile ortak stok."
published_at: 2026-12-16
tags: [n11, n11 api, entegrasyon, pazaryeri, shopify]
---

N11 entegrasyonu için N11 Satıcı Ofisi'nde bir API hesabı açarsın. Oradan gelen API anahtarı (appKey) ve API şifresi (appSecret) ile N11 mağaza adını 34Pazar'da Kanallar ekranına girersin. Bağlantı kaydedilirken N11'de denenir.

Alanların tek tek açıklaması [N11 bağlama rehberinde](/yardim/n11). Bu yazı kurulumu sırayla anlatır, ürün göndermek için gereken üç ayarı ve Shopify ile birlikte kullanımı açıklar.

## Başlamadan önce gerekenler

- Bir 34Pazar hesabı. Yoksa [kayıt ol](/register).
- N11 Satıcı Ofisi'ne (so.n11.com) erişim.
- Ürünlerinde düzenli bir stok kodu. N11'deki stok kodu (stockCode) 34Pazar'daki SKU ile eşleşir. Kod düzeni için [SKU rehberine](/blog/stok-kodu-sku-duzeni-cok-kanalli-satis) bak.

## Adım 1: N11'de API hesabı aç

1. N11 Satıcı Ofisi'nde Hesabım → API Hesapları sayfasına gir.
2. Yeni Hesap Oluştur'a bas.
3. API anahtarı ekranda görünür, kopyala.
4. API şifresini N11 ekranda göstermez, hesabının e-posta adresine gönderir. Postayı aç ve şifreyi al.

## Adım 2: 34Pazar'da bağla

1. Panelde Kanallar → Mağaza bağla → N11.
2. API anahtarı (appKey) ve API şifresi (appSecret) alanlarını doldur.
3. N11 mağaza adını yaz. Bu ad bağlantını ayırt etmek için kullanılır, çünkü N11'in API adresini bütün satıcılar paylaşır.
4. Kaydet. 34Pazar bağlantıyı N11'de dener ve sonucu Kanallar ekranında gösterir.

API şifresi şifreli saklanır ve panelde bir daha gösterilmez.

## Adım 3: KDV, teslimat şablonu ve hazırlık süresini seç

Kanallar ekranında N11 kartındaki Ayarlar düğmesine bas. Üç ayar var ve hiçbirinin varsayılanı yok:

- **KDV oranı:** %0, %1, %10 ya da %20. N11'e açılan ve güncellenen ürünler bu oranla gider.
- **Teslimat şablonu:** Liste N11 mağazandan okunur. Şablonları N11 Satıcı Ofisi'nde Hesabım → Teslimat Bilgileri'nden yönetirsin. Listede yoksa önce orada oluştur, sonra sayfayı yenile.
- **Hazırlık süresi:** Siparişi kargoya verme sözün. 1 ile 10 gün arası ya da 14, 15, 20, 30 gün seçebilirsin. N11, mağaza ayarındaki asgari süreden kısa değeri reddeder.

Bu üç ayar yalnız N11'e ürün açarken gerekir. Eksikse yeni ürün gönderimi durur; stok ve sipariş yine çalışır.

## Adım 4: N11'deki ürünleri çek

Ürünler → Toplu içe aktarma → Kanaldan çek bölümünde N11 bağlantını seç ve Ürünleri çek'e bas.

- N11'deki stok kodu katalogdaki bir SKU ile aynıysa yeni ürün açılmaz, ilan o ürüne bağlanır. Var olan SKU'da stoğa dokunulmaz.
- Katalogda olmayan stok kodu yeni ürün olarak açılır, açılış stoğu N11'deki sayıdır.
- Stok kodu boş olan N11 ürünü içe alınmaz, çünkü ona stok yazılamaz.
- n11depom ürünleri bu bağlantıya gelmez.

## Adım 5: N11'e yeni ürün gönder

N11'de henüz olmayan ürün için şunlar tamam olmalı:

- **Kategori eşleştirme:** Ürünün iç kategorisi bir N11 kategorisine eşlenmiş ve zorunlu özellikleri doldurulmuş olmalı.
- **Başlık:** En az 15 karakter.
- **Açıklama:** Boş olamaz.
- **Marka:** Boş olamaz. Kategori markayı listeden seçtiriyorsa ürünündeki marka N11 listesindeki adla aynı olmalı.
- **Görsel:** En az bir HTTPS görsel. En fazla 8 görsel gider.
- **Fiyat ve para birimi:** Fiyat sıfırdan büyük olmalı; para birimi TL, USD ya da EUR.
- **Ayarlar:** Adım 3'teki KDV, teslimat şablonu ve hazırlık süresi.

Sonra N11 kartındaki "Kanala yazma izinleri" bölümünden Ürün yayını iznini aç ve Ürünler ekranında Kanala gönder'e bas. Göndermeden önce aynı stok kodu N11'de aranır. Varsa yeni ürün açılmaz.

## Adım 6: Stok ve fiyat gönderimini aç

Yeni N11 bağlantısında ürün yayını, fiyat ve stok gönderimi kapalı başlar. Bağlantıyı kurmak N11'e tek bir şey yazmaz. Ürünler eşleştikten sonra Stok gönderimi ve Fiyat gönderimi'ni aç. N11'de farklı fiyat istiyorsan kartın Fiyat kuralı ekranını kullan.

## Shopify N11 entegrasyonu: iki kanal tek stok

Shopify ile N11 arasında doğrudan bir bağ kurulmaz. İkisini de 34Pazar'a bağlarsın, ürünler SKU ile tek katalogda buluşur, stok o katalogdan iki kanala gider.

1. Shopify'ı bağla. Shopify'da kendi mağazan için bir uygulama açıp Client ID ve Client secret'ı 34Pazar'a girersin. Adımlar [Shopify bağlama rehberinde](/yardim/shopify) ve [Shopify Trendyol yazısındaki](/yardim/shopify-trendyol-entegrasyonu-nasil-yapilir) birinci adımda.
2. N11'i bu yazıdaki gibi bağla.
3. Önce Shopify'dan ürünleri çek. Ürünlerin N11'de de varsa ardından N11'den çek. Stok kodu aynı olan N11 ilanı Shopify'dan gelen ürüne bağlanır.
4. N11 kartında Stok gönderimi'ni aç.

Shopify'da satış olunca stok 34Pazar'da düşer ve yeni sayı N11'e gider. N11'de satış olunca da aynısı Shopify için olur.

## Bağlandıktan sonra ne olur?

- N11 bildirim (webhook) göndermez. Siparişler beş dakikada bir yoklanır.
- Bir sipariş birden çok pakete bölünmüşse bütün paketleri okunur; her kalemin stoğu düşer.
- İptal edilen siparişler ve onayladığın iadeler stoğu geri ekler.
- n11depom siparişleri 34Pazar stoğunu düşürmez. O ürünler zaten N11'in deposundadır.
- Siparişi N11'de onaylamayı 34Pazar yapmaz. Yeni siparişi N11 Satıcı Ofisi'nden onaylarsın; onaylanmayan sipariş N11'de gecikmiş sayılır.
- Kargo takip numarasını N11'in kendi panelinde girersin.
- Gönderdiğin ürün önce N11 onayından geçer. Onay durumu saatte bir kontrol edilir; red sebebi Kanal onayları ekranında yazar.
- Ürünü N11'de satıştan kaldırmak bu sürümde 34Pazar'dan yapılmaz.
- Nilvera hesabını bağladıysan kestiğin faturanın kalıcı bağlantısı N11'e gider. Ayrıntı [e-fatura sayfasında](/cozumler/e-fatura).

Her işin gerçek bir satıcı hesabında mı yoksa yalnız testte mi doğrulandığı [N11 entegrasyonu sayfasında](/entegrasyonlar/n11) satır satır yazar.

## Sık takılınan yerler

- **"Teslimat şablonları N11'den okunamadı."** API anahtarı ya da şifresi geçersizdir. Bilgileri kontrol edip bağlantıyı yeniden kaydet, sonra Ayarlar sayfasını yenile.
- **"N11 mağazanda teslimat şablonu yok."** Satıcı Ofisi → Hesabım → Teslimat Bilgileri'nden bir şablon oluştur ve sayfayı yenile.
- **Hazırlık süresi reddedildi.** Seçtiğin süre N11 mağaza ayarındaki asgari süreden kısadır. Daha uzun bir süre seç.
- **Bazı ürünler içe gelmedi.** N11'de stok kodu boş olan ürünler alınmaz. N11'de stok kodunu girip yeniden çek.
- **n11depom ürünlerim görünmüyor.** Bilinçli bir karar: N11 deposundaki stok senin deponda değil. O ürünler bu bağlantıya gelmez.
- **Ürün başlığı reddedildi.** N11 başlığı en az 15 karakter olmalı.
- **Onaylanmış ürünü güncelleyemiyorum.** N11 yalnız yayındaki ürünün güncellenmesine izin verir. Onay bekleyen ya da reddedilen üründe güncelleme gitmez.

## Sık sorulanlar

### N11 API şifresini nereden bulurum?

N11 şifreyi ekranda göstermez. API hesabını açtığında hesabının e-posta adresine gönderir.

### N11 siparişleri ne kadar sürede gelir?

Siparişler beş dakikada bir yoklanır. Yeni sipariş en geç bir sonraki turda listeye düşer ve stoğu düşürür.

### Stok hangi kanaldaki sayıya göre tutulur?

34Pazar'daki defterdeki sayıya göre. N11'deki stok yalnız katalogda hiç olmayan yeni bir ürün içe aktarılırken açılış stoğu olarak yazılır. Eksiye düşen stok için [fazla satış yazısına](/blog/fazla-satis-overselling-nedir-nasil-onlenir) bak.
