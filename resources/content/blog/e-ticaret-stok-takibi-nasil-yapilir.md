---
title: "E-ticarette stok takibi: tablodan başlayıp nereye kadar gidilir?"
seo_title: "E-ticaret stok takibi nasıl yapılır? Örnekli"
description: "E-ticarette stok takibi için hangi bilgileri tutmalısın, yeniden sipariş noktası nasıl hesaplanır, sayım ne sıklıkta yapılır? Örnek hesap ve tablo düzeni."
published_at: 2026-12-08
tags: [stok yönetimi, sku]
---

Stok takibi, rafta kaç ürün olduğunu bilmekten fazlasını ister. Siparişi gelmiş ama henüz paketlenmemiş ürün hâlâ raftadır, fakat artık satılık değildir. Tedarikçiden yola çıkmış koli ise satılıktır gibi görünür, ama elinde yoktur. Takibi bozan şey çoğunlukla bu ara hâllerdir.

## Hangi sayıları tutman gerekir?

Her satılabilir ürün için (siyah M ve siyah L ayrı ayrı) şu dört sayıyı birbirinden ayır:

| Sayı | Ne demek | Örnek |
|---|---|---|
| Eldeki | Rafta fiziksel olarak duran | 20 |
| Ayrılmış | Siparişi gelmiş, henüz çıkmamış | 6 |
| Satılabilir | Eldeki eksi ayrılmış | 14 |
| Yolda | Tedarikçiye verilmiş, gelmemiş | 50 |

Mağazada ve pazaryerinde görünmesi gereken sayı **satılabilir** olandır. Yoldaki 50 adedi satışa açarsan teslimat gecikince siparişleri iptal etmek zorunda kalırsın.

## Tabloyla başlıyorsan

Günde birkaç siparişin varsa Excel yeter. Tek sayfada stok miktarını değiştirmek yerine iki sayfa kullan:

1. **Ürünler:** stok kodu, ürün adı, raf yeri, alış fiyatı, tedarikçi.
2. **Hareketler:** tarih, stok kodu, adet (giriş artı, çıkış eksi), sebep.

Eldeki sayı, hareketlerin toplamıdır. Böylece "bu ürün neden 3 eksik?" sorusunun cevabını satır satır bulursun. Sayıyı doğrudan değiştirirsen sebep kaybolur. Stok kodlarını nasıl kuracağını [SKU düzeni yazısında](/blog/stok-kodu-sku-duzeni-cok-kanalli-satis) anlattık.

## Ne zaman yeniden sipariş vermelisin?

Yeniden sipariş noktası basit bir hesaptır:

**Günlük ortalama satış × tedarik süresi + emniyet stoğu**

Günde 4 adet satan bir ürünü tedarikçin 7 günde getiriyorsa 28 adet yalnız bekleme süresinde gider. Teslimat bazen 2 gün gecikiyorsa 8 adet de emniyet payı bırakırsın. Stok 36'ya indiğinde siparişi vermen gerekir.

Ortalamayı kampanya haftasından alma; satışın sıradan olduğu son dört haftaya bak. Sezon ürününde ise geçen yılın aynı dönemi daha doğru sonuç verir.

## Sayımı ne sıklıkta yapmalısın?

Yılda bir kez bütün depoyu saymak, hatayı aylar sonra bulmak demektir. Parça parça saymak daha kolaydır:

- Cironun büyük kısmını getiren ürünleri her hafta,
- orta hızda satanları ayda bir,
- nadir satanları üç ayda bir say.

Sayarken depoda sipariş hazırlanmasın. Fark çıkarsa önce hazırlanmış ama çıkışı işlenmemiş kolilere bak, sonra iadeler rafına. Farkı düzeltirken sebebini de yaz.

## Birden çok yerde satıyorsan ne değişir?

Kendi sitende ve bir pazaryerinde aynı ürünü satınca tablo bir anda yetersiz kalır. Trendyol'dan gelen siparişi tabloya işlemen, sonra sitendeki sayıyı düşürmen gerekir. Gece gelen siparişte bu iş sabaha kalır.

Bu noktada stoğu tek yerde tutan bir panel işini görür. 34Pazar'da her satış, iade ve elle düzeltme ayrı bir stok hareketi olarak kaydedilir; yeni sayı bağlı kanallara gönderilir. Mağazandan elden sattığın ürünü ya da sayım farkını panelden sen girersin, çünkü hiçbir kanal bunu bilemez. Nasıl çalıştığını [çok kanallı stok yönetimi sayfasında](/cozumler/cok-kanalli-stok-yonetimi) görebilirsin.

## Başlamak için bir haftalık plan

1. İlk gün en çok satan 20 ürününü say.
2. Her birine tek bir stok kodu ver, kanallarda aynı kodu yaz.
3. Her ürün için tedarik süresini ve yeniden sipariş noktasını hesapla.
4. Hafta sonunda aynı 20 ürünü yeniden say. Fark varsa kaydedilmeyen hareketi bul.

İkinci sayımda fark sıfıra yaklaştıysa düzenin tutuyor demektir. Kalan ürünleri aynı yolla eklersin.
