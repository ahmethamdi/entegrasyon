---
title: "Trendyol entegrasyonu nasıl yapılır? Trendyol API bilgileriyle adım adım bağlantı"
seo_title: "Trendyol entegrasyonu nasıl yapılır? Adım adım"
description: "Trendyol API key, API secret ve Satıcı ID ile mağazanı 34Pazar'a bağla. Hangi alan ne işe yarar, ürün nasıl gönderilir, sipariş nasıl gelir."
published_at: 2026-12-16
tags: [trendyol, trendyol api, entegrasyon, pazaryeri]
---

Trendyol entegrasyonu için Trendyol Satıcı Paneli'nden üç bilgi alırsın: API key, API secret ve Satıcı ID. Bunları 34Pazar'da Kanallar ekranına girersin, bağlantı kaydedilirken Trendyol'da denenir.

## Gerekenler

- Bir 34Pazar hesabı. Yoksa [kayıt ol](/register).
- Trendyol Satıcı Paneli'nde Hesap Bilgilerim → Entegrasyon Bilgileri sayfasına erişim.
- Trendyol'a ürün göndereceksen: ürünlerde marka, barkod (ya da SKU) ve en az bir HTTPS görsel.

## Trendyol API bilgilerini nereden alırsın?

1. Trendyol Satıcı Paneli'ne gir.
2. Hesap Bilgilerim → Entegrasyon Bilgileri sayfasını aç.
3. API anahtarını (API key), gizli anahtarı (API secret) ve Satıcı ID değerini kopyala.

Satıcı ID yalnız rakamdan oluşur. Bütün Trendyol çağrıları bu kimlik üzerinden yapılır ve 34Pazar'da bağlantının kimliği de odur. Mağaza adresi sorulmaz.

## 34Pazar'da bağlantıyı kur

1. Panelde Kanallar → Mağaza bağla → Trendyol.
2. Etiket alanına kendin için bir ad yaz (örneğin "Trendyol").
3. API key, API secret ve Satıcı ID (Cari ID) alanlarını doldur.
4. İsteğe bağlı alanlara karar ver (aşağıda).
5. Bağla ve doğrula'ya bas. Sonuç Kanallar ekranında görünür. Bağlantı sağlık kontrolünü geçince aktif olur.

API secret şifreli saklanır ve panelde bir daha gösterilmez.

### İsteğe bağlı alanlar

- **Entegratör adı:** Boş bırakırsan "SelfIntegration" gönderilir. Trendyol'a kayıtlı bir entegratör firmasıysan kayıtlı adını yaz. Yanlış ad 403 ile reddedilir.
- **Varsayılan KDV oranı:** Boş bırakırsan %20. Trendyol 0, 1, 10 ve 20 kabul eder.
- **Varsayılan desi:** Boş bırakırsan 1. Desi hacimden hesaplanır (en × boy × yükseklik / 3000), ağırlık değildir. Kargo ücretini belirler.
- **Sevkiyat adresi kimliği:** Boş bırakırsan Trendyol'daki varsayılan sevkiyat adresin kullanılır.
- **İade adresi kimliği:** Boş bırakırsan Trendyol'daki varsayılan iade adresin kullanılır.

KDV, desi ve adresler 34Pazar'dan Trendyol'a ürün gönderirken kullanılır.

## Gönderim izinlerini aç

Yeni Trendyol bağlantısında ürün yayını, fiyat ve stok gönderimi kapalı başlar. Bağlantı kurmak Trendyol'a tek bir şey yazmaz. Hazır olduğunda Kanallar ekranında bağlantının kartındaki "Kanala yazma izinleri" bölümünden ihtiyacın olanı aç:

- **Stok gönderimi:** 34Pazar'daki stok Trendyol'a gider.
- **Fiyat gönderimi:** Fiyat Trendyol'a gider. Trendyol'da farklı fiyat istiyorsan Kanallar ekranındaki Fiyat kuralı ile yüzde ya da tutar ekleyip yuvarlama seçebilirsin.
- **Ürün yayını:** 34Pazar'dan Trendyol'a yeni ürün gönderebilirsin.

## Mevcut Trendyol ürünlerini içe aktar

Ürünlerin zaten Trendyol'daysa Ürünler → Toplu içe aktarma → Kanaldan çek bölümünde Trendyol bağlantını seç ve Ürünleri çek'e bas.

- Yalnız onaylı ürünler okunur. Arşivlenmiş varyantlar alınmaz.
- SKU olarak Trendyol'daki stok kodu kullanılır, boşsa barkod.
- Aynı içeriğin bedenleri ve renkleri tek ürünün varyantları olarak gelir.
- Katalogda olmayan SKU yeni ürün olarak açılır ve Trendyol'daki stok açılış stoğu olur. Var olan SKU'da stoğa dokunulmaz.

Çok büyük bir katalogda tek tur bütün ürünleri okuyamayabilir. Rapor bunu söyler; içe aktarmayı bir kez daha çalıştır, kalanlar gelir.

## Trendyol'a yeni ürün gönder

Gönderimden önce şunlar tamam olmalı:

1. **Kategori eşleştirme:** Ürünün iç kategorisini Kategori eşleştirme ekranında bir Trendyol kategorisine eşle. Trendyol kategorisiz ürün kabul etmez.
2. **Marka:** Boş olamaz. Trendyol'daki marka adıyla harfi harfine aynı olmalı; benzer adlı bir marka seçilmez.
3. **Barkod:** Trendyol ürünü barkodla tanır. Barkod yoksa SKU kullanılır.
4. **Görsel:** En az bir HTTPS görsel. En fazla 8 görsel gider; varyanta ait görseller önce gelir.

Sonra ürünün kanal ekranında Kanala gönder'e bas. Aynı barkodla onaylı ya da onay bekleyen bir ürün Trendyol'da zaten varsa yenisi yaratılmaz.

## Bağlandıktan sonra ne olur?

- **Siparişler:** Trendyol webhook göndermez. Siparişler beş dakikada bir yoklanır. Başarısız bir turda kaçan sipariş sonraki turda alınır.
- **Stok:** Sipariş gelince stok 34Pazar'daki defterden düşer ve yeni sayı bağlı diğer kanallara gider. İptal ve iade stoğu geri ekler.
- **Gönderim sonucu:** Trendyol stok, fiyat ve ürün yükünü kuyruğa alıp bir iş kimliği döner. 34Pazar bu işlerin sonucunu beş dakikada bir okur. Reddedilen satır "Sorun var" olarak işaretlenir.
- **Onay:** Gönderilen ürün önce Trendyol'un incelemesinden geçer. Onay durumu saatte bir kontrol edilir. Onaylanmamış ürüne stok gönderilmez.
- **Mutabakat:** Trendyol'daki stok bizdekiyle karşılaştırılır ve fark düzeltilir. Fiyat farkı düzeltilmez, karar sana bırakılır.

## Sık takılınan yerler

- **Bağlantı beklemede kaldı.** Sağlık kontrolü geçmedi. API key, API secret ve Satıcı ID'yi Entegrasyon Bilgileri sayfasıyla karşılaştır.
- **"Bu mağaza başka bir hesaba bağlı."** Bir Trendyol satıcı hesabı yalnız tek bir 34Pazar hesabına bağlanabilir.
- **Marka bulunamadı.** Ürünün markası Trendyol'daki adla aynı değil. Ürün durur ve sana kanaldaki adaylar gösterilir.
- **Ürün reddedildi.** Sebep Kanal onayları ekranında yazar. Ürünü düzeltip yeniden gönder; reddedilen satır kendiliğinden düzelmez.
- **İçe aktarmada ürünüm eksik.** Onay bekleyen ve arşivlenmiş ürünler içe aktarılmaz.

## Sık sorulanlar

### Trendyol API bilgilerim değişti, yeni bağlantı mı açmalıyım?

Hayır. Aynı Satıcı ID ile yeniden bağla; var olan bağlantı güncellenir ve ürün ile sipariş geçmişin yerinde kalır.

### Entegratör adını doldurmam gerekiyor mu?

Kendi hesabını bağlıyorsan hayır. Boş bırakınca "SelfIntegration" gider.

### Trendyol'daki stoğum içe aktarmada 34Pazar'daki stoğu ezer mi?

Hayır. Var olan bir SKU'da kanalın stoğu yazılmaz. Kanal stoğu yalnız katalogda hiç olmayan yeni üründe açılış stoğu olur.

### Shopify mağazamla birlikte kullanabilir miyim?

Evet. İki kanalı da bağlarsın, ürünler SKU ile eşleşir. Adımlar [Shopify Trendyol entegrasyonu yazısında](/yardim/shopify-trendyol-entegrasyonu-nasil-yapilir).
