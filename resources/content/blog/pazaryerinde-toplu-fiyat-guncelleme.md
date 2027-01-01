---
title: "Pazaryerinde toplu fiyat güncellemeden önce bakılacak 7 şey"
seo_title: "Pazaryerinde toplu fiyat güncelleme rehberi"
description: "Toplu fiyat güncelleme için Excel dosyasını nasıl hazırlarsın, hangi hatalar zarar ettirir? Gönderimden önce yapılacak 7 kontrol ve örnek fiyat hesabı."
published_at: 2026-12-18
tags: [toplu fiyat, fiyat]
---

Kur arttı, tedarikçi listeyi yeniledi, 600 ürünün fiyatı bugün değişecek. Böyle bir günde en pahalı hata, virgülü yanlış yere yazılmış tek bir satırdır. 1.299 TL'lik ürün 129,90 TL'ye düşerse siparişler sen fark etmeden gelir.

Aşağıdaki yedi kontrol dosya hangi araçtan geçerse geçsin işe yarar.

## 1. Eski fiyatların kopyasını al

Dokunmadan önce bugünkü fiyat listesini tarihli bir dosyaya kaydet. Bir şey ters giderse neye döneceğini bilirsin. Kampanyadaki ürünleri ayrıca işaretle; onların geçici fiyatını kalıcı fiyat sanmak kolaydır.

## 2. Zammı satış fiyatına mı, maliyete mi yapıyorsun?

Alış fiyatı yüzde 20 arttı diye satış fiyatına yüzde 20 eklemek her zaman doğru sonucu vermez. Kargo sabit bir tutardır, komisyon ise satış fiyatıyla büyür. Örnek:

- Eski alış 200 TL, yeni alış 240 TL.
- Kargo ve paket 60 TL, ikisinde de aynı.
- Artan maliyet 40 TL'dir; satış fiyatının bu 40 TL'yi komisyon ve KDV'den sonra karşılaması gerekir.

Kendi komisyon oranınla yeni fiyatı [satış fiyatı hesaplama aracında](/araclar/satis-fiyati-hesaplama) bulabilirsin. Mevcut fiyatın ne bıraktığını da [kâr hesaplama](/araclar/kar-hesaplama) gösterir.

## 3. Sayı biçimini denetle

Türkçe Excel'de ondalık ayırıcı virgül, binlik ayırıcı noktadır. Başka dilde açılan bir dosya 1.299 değerini bir lira otuz kuruş gibi okuyabilir. Fiyat sütununu en küçükten büyüğe sırala. Listenin başında tanımadığın kadar ucuz bir ürün varsa dosyayı göndermeden düzelt.

## 4. Satırları ada göre değil koda göre eşle

İki tabloyu ürün adıyla birleştirirsen "Siyah Tişört M" ile "Tişört Siyah M" farklı ürün sayılır. Eşlemeyi stok kodu ya da barkodla yap. Excel'in uzun barkodu 8,69E+12 biçimine çevirmediğini de kontrol et; sütunu metin olarak biçimlendirmek bunu önler.

## 5. Liste fiyatı satış fiyatından düşük kalmasın

Trendyol ürün dokümanı (16 Aralık 2026 sürümü) liste fiyatının satış fiyatına eşit ya da ondan yüksek olmasını ister. Yalnız satış fiyatını yükseltirsen eski liste fiyatı altta kalabilir ve satır reddedilir.

## 6. Değişimi yüzde olarak gör

Yeni fiyatın yanına "değişim %" sütunu ekle. Zam haftasında eksi görünen satırlar ve yüzde 50'yi aşanlar elle bakılacak listedir. Genellikle birkaç satır çıkar, o birkaç satır da gerçek hatadır.

## 7. Önce on ürünle dene

Dosyanın tamamını göndermeden on ürünlük bir parçayı yükle. Pazaryerinin satıcı panelinde yeni fiyatı gördükten sonra kalanını gönder.

## Bu işi 34Pazar'da nasıl yaparsın?

Ürünlerini Excel olarak indirir, **Yeni fiyat** sütununu doldurup geri yüklersin. Yüklemeden sonra önce bir önizleme açılır: hangi fiyatın neye döneceğini satır satır görür, sonra onaylarsın. Dosyayı indirdikten sonra değişmiş bir ürün varsa o satır atlanır, yeni değerin üzerine yazılmaz. Bir dosyada en çok 10.000 satır olabilir.

Her kanala farklı fiyat istiyorsan ayrı dosya hazırlaman gerekmez. [Fiyat kuralları](/cozumler/fiyat-kurallari) kanala yüzde ya da tutar ekler, sonucu ,90 gibi bir küsurata yuvarlar. Alış maliyetini girip zarar korumasını açtıysan tabanın altına düşen fiyat kanala gitmez. Dosya düzeni ve önizleme [Excel ile toplu düzenleme sayfasında](/cozumler/excel-toplu-duzenleme).
