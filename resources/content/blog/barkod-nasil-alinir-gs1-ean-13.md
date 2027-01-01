---
title: "Ürüne barkod nasıl alınır? GS1, EAN-13 ve pazaryeri"
seo_title: "Ürün barkodu nasıl alınır? GS1 ve EAN-13"
description: "Ürün barkodu nereden alınır, kimler almalı, EAN-13 hanesi nasıl hesaplanır? GS1 Türkiye başvurusu, hazır barkod riski ve pazaryeri için pratik bilgiler."
published_at: 2026-12-22
tags: [pazaryerine ürün yükleme, sku]
---

Barkod almak zorunda olup olmadığın, ürünü kimin ürettiğine bağlıdır. Başka bir markanın ürününü satıyorsan barkod zaten kutunun üstündedir ve onu kullanırsın. Kendi markanla üretiyor ya da ürettiriyorsan numarayı senin alman gerekir.

## Barkodu kim verir?

Dünyada bu numaraları GS1 kuruluşları dağıtır. Türkiye'de başvuru GS1 Türkiye'ye yapılır. Firma önce kendisine özel bir önek alır, sonra ürün numaralarını bu önekin arkasına kendisi yazar.

GS1 Türkiye'nin sitesinde (1 Ocak 2027'de baktık) anlatılan sıra şöyle:

1. Firma bilgileriyle çevrim içi üyelik başvurusu yaparsın.
2. Giriş ücreti ciroya ve numara vereceğin ürün sayısına göre belirlenir; her yıl ayrıca kullanım ücreti ödenir.
3. Üyelik tamamlanınca 7 ile 12 hane arasında bir firma öneki tanımlanır.

Ücret tarifesi değiştiği için burada tutar yazmıyoruz. Güncel tutarı GS1 Türkiye'nin kendi sayfasından öğren.

## EAN-13'ün içinde ne var?

EAN-13, GTIN ailesinin perakendede kullanılan 13 haneli üyesidir. 5901234123457 numarasını parçalayalım:

| Parça | Anlamı |
|---|---|
| 590 | Numarayı veren GS1 kuruluşunun öneki (Polonya) |
| 1234 12345 | Firma öneki ve ürün numarası |
| 7 | Kontrol hanesi |

Türkiye'nin öneki 868 ve 869'dur. Baştaki önek ürünün üretildiği ülkeyi değil, firmanın üye olduğu kuruluşu söyler. 869 ile başlayan bir ürün başka ülkede üretilmiş olabilir.

### Kontrol hanesi nasıl bulunur?

İlk 12 haneyi soldan başlayarak sırayla 1 ve 3 ile çarpıp toplarsın. Toplamı bir üst onluğa tamamlayan sayı son hanedir. 590123412345 için toplam 83 çıkar, 90'a 7 eksik kalır; son hane 7'dir.

Elle uğraşmak istemiyorsan listeni [barkod kontrol aracına](/araclar/barkod-kontrol) yapıştır. Hatalı haneyi ve Excel'in bozduğu numaraları gösterir. Araç yalnız hesabı denetler; numaranın gerçekten hangi firmaya ait olduğunu GS1 kaydı bilir.

## Varyantlar aynı barkodu paylaşır mı?

Hayır. Kırmızı M ile kırmızı L ayrı ayrı satıldığı için ayrı numara alır. Altı renk ve beş bedenli bir model 30 barkod ister. Başvurudan önce ürün sayısını değil, satılabilir seçenek sayısını topla.

İçeriği aynı kalan bir ürünün fiyatı değiştiğinde yeni numara gerekmez. Üçlü paket ise tekli üründen ayrı bir satış birimidir ve kendi numarasını alır.

## Ucuz "hazır barkod" almak neden sorun olur?

İnternette tek tek satılan numaralar çoğunlukla başka bir firmanın önekinden gelir. Numara hesap olarak geçerli görünür, ama kayıtta sahibi sen değilsindir. Aynı numara pazaryerinin kataloğunda başka ürünle eşleşirse ilanın o ürünün altında açılabilir. Kendi markanı büyütmeyi düşünüyorsan öneki kendi firmana al.

## Pazaryerine girerken

Trendyol'un ürün dokümanı (16 Aralık 2026 sürümü) barkod alanında en çok 40 karakter kabul eder; harf, rakam, nokta, tire ve alt çizgi yazılabilir. Yani teknik olarak kendi kodun da geçer. Hepsiburada, n11 ya da yurt dışı pazaryerleri aynı esnekliği göstermeyebilir; kategorinin ne istediğine kendi satıcı panelinden bak.

34Pazar'da barkodu **ürünü açarken** girersin ya da içe aktarma dosyandaki `barkod` sütunuyla getirirsin. Ürün açıldıktan sonra barkod panelden değiştirilmez, bu yüzden listeyi yüklemeden önce denetlemek vakit kazandırır. Trendyol, Hepsiburada, Shopify, ikas ve Ticimax'tan çekilen ürünlerin barkodu ürünle birlikte gelir. WooCommerce'in barkod alanı şu an okunmaz; bu ürünleri dosyayla eklemek daha doğrudur.

Stok kodu ile barkodun farkını [SKU düzeni yazısında](/blog/stok-kodu-sku-duzeni-cok-kanalli-satis) bulursun.
