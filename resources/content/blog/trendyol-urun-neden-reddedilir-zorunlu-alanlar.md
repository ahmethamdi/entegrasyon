---
title: "Trendyol'a ürün yüklerken zorunlu alanlar ve sık hatalar"
seo_title: "Trendyol ürün yükleme: zorunlu alanlar, hatalar"
description: "Trendyol'a ürün yüklerken başlık, barkod, görsel, KDV ve menşei için geçerli sınırlar. Resmî geliştirici dokümanına göre hazırlanmış kontrol tablosu."
published_at: 2026-12-27
tags: [trendyol, pazaryerine ürün yükleme]
---

Trendyol'a gönderilen bir ürün iki eşikten geçer. Önce alanların biçimi denetlenir: barkod çok uzunsa ya da KDV oranı tanınmıyorsa ürün kayda bile girmez. Biçimi doğru olan ürün onay bekler ve ancak onaylanınca satışa açılır.

*Sınırlar Trendyol'un geliştirici sitesindeki "Ürün Yaratma v2" sayfasının 16 Aralık 2026 tarihli hâlinden alındı. Trendyol bunları değiştirebilir.*

## Gönderimden önce kontrol tablosu

| Alan | Sınır | Sık yapılan hata |
|---|---|---|
| Barkod | En çok 40 karakter; özel karakter olarak yalnız nokta, tire, alt çizgi | Boşluk ya da eğik çizgi kalması |
| Başlık | En çok 100 karakter | Mağaza sitesindeki uzun başlığı kopyalamak |
| Ana ürün kodu | En çok 40 karakter | Her bedene ayrı kod verip ürünü bölmek |
| Açıklama | En çok 30.000 karakter | Başka siteden taşınmış karmaşık HTML |
| Görsel | En çok 8 adet, https adresi, 1200x1800 piksel | http ile başlayan ya da parola isteyen adres |
| Liste fiyatı | Satış fiyatına eşit ya da yüksek | Yalnız satış fiyatını güncellemek |
| KDV | 0, 1, 10 ya da 20 | Eski yüzde 8 ve 18 oranlarının dosyada kalması |
| Menşei | Zorunlu | Hiç doldurulmaması |

## Renk ve beden neden ayrı ürün gibi açılıyor?

Trendyol varyantları **ana ürün kodu** ile birleştirir. Siyah tişörtün S, M ve L bedenleri aynı ana ürün kodunu, her biri farklı bir barkodu taşır. Ana ürün kodu her satırda değişirse müşteri üç ayrı ilan görür. Ters hata da olur: farklı iki model aynı kodu alırsa tek ilanda toplanır.

## Kategori özellikleri

Her kategorinin kendi özellik listesi vardır. Tişörtte kalıp ve kumaş, telefon kılıfında uyumlu model sorulur. Bazı özellikler zorunludur ve bazılarında yalnız Trendyol'un listesindeki değer kabul edilir. Dosyanda "Saf pamuk" yazarken listede "Pamuk" varsa değeri eşlemen gerekir.

Doğru yaprak kategoriyi seçmek bu yüzden ilk adımdır. Kategori sonradan değişirse özellikleri baştan doldurursun.

## Ürün reddedildiyse

1. Satıcı panelindeki red sebebini oku ve hangi alana ait olduğunu bul.
2. Aynı sebep başka ürünlerde de varsa önce kaynağı düzelt. 40 üründe menşei boşsa tek tek değil topluca doldur.
3. Düzeltip yeniden gönder. Aynı ürünü yeni barkodla ikinci kez açma; ileride stok ve yorumlar ikiye bölünür.

## 34Pazar'dan gönderirken

Kategori eşleşmesi ya da zorunlu özellik eksikse 34Pazar ürünü göndermez ve eksik alanı adıyla yazar. Gönderilen ürünün onayı saatte bir kontrol edilir; red sebebi **Kanal onayları** ekranına düşer. Onay beklerken ürünün stoğu Trendyol'a gönderilmez, onaylanınca başlar.

Bağlantı adımları [Trendyol API rehberinde](/yardim/trendyol-api-entegrasyonu-nasil-yapilir), ürünlerin kendi sitende duruyorsa izleyeceğin yol [pazaryerine açılma sayfasında](/cozumler/pazaryerine-acilma). Barkodlarını göndermeden önce [barkod kontrol aracıyla](/araclar/barkod-kontrol) denetleyebilirsin.
