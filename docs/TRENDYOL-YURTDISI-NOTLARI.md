# Trendyol yurt dışı satış: notlar

Belgeler 2 Ocak 2027'de okundu (developers.trendyol.com). Gerçek hesapla hiçbir
şey denenmedi; aşağıda "belgede" yazan her şey yalnız belgeye dayanır.

İki özellik var, ikisi de kapalı doğar:

| `.env` | Ne açar |
|---|---|
| `TRENDYOL_EXPORT_ORDERS=true` | Türkiye hesabına gelen mikro ihracat / aracılık siparişini tanır, rozet ve uyarı gösterir, yurt içi faturasını durdurur |
| `TRENDYOL_STOREFRONTS=true` | Bağlanma formuna "Ülke mağazası kodu" alanını ekler |

Değişiklikten sonra `php artisan config:cache` ve kuyruk işçilerinin yeniden
başlatılması gerekir.

## ⚠️ Anahtar kapalıyken bugünkü durum

Mikro ihracat ve aracılık siparişleri bugün de normal sipariş olarak geliyor.
Otomatik fatura açıksa bu siparişlere **yurt içi faturası kesilir**: mikro
ihracatta kanalın gönderdiği KDV oranıyla ve istisna kodu olmadan, aracılıkta
ise entegratörün seçtiği belge türüyle (e-Arşiv olabilir, belgede yasak).
Anahtar bunu durdurur. Kapalı bırakıldı çünkü açmak canlı satıcıların fatura
akışını değiştirir.

Açılınca:
- Yeni siparişler ve durumu değişen eski siparişler işaretlenir. Geriye dönük
  doldurma yoktur.
- İşaretsiz eski siparişte de fatura taslağı canlı paketi okur ve durur.
- Daha önce kesilmiş faturalara dokunulmaz.

## Türkiye hesabındaki üç ihracat modeli

Kaynaklar:
- İş modelleri: https://developers.trendyol.com/docs/pazaryeri-i̇ş-modelleri-1
- Sipariş paketleri: https://developers.trendyol.com/docs/sipariş-paketlerini-çekme-getshipmentpackages
- SSS: https://developers.trendyol.com/docs/5-sıkça-sorulan-sorular

| Bayrak | Model | Fatura (belgede) | Bizdeki tür |
|---|---|---|---|
| `micro: true` | Mikro ihracat | Müşteriye, KDV %0, tip "İstisna", kod 301 (KDVK 11/1-a). Numara ve tarih zorunlu, menşe yazılır, etiketten önce kesilir | `micro_export` |
| `is4P: true` | Trendyol Yurt Dışı Aracılığı | `invoiceAddress`'teki DSM Grup Danışmanlık'a, yalnız e-Fatura; e-Arşiv kabul edilmez | `channel_intermediary` |
| `3pByTrendyol: true` | İhracat ortaklığı | `invoiceAddress`'teki şirkete (`micro` bu durumda false gelir) | `export_partner` |

- Aynı satıcı hesabı, aynı uç noktalar. Mikro ihracat ürünü yalnız satıcı
  panelinden açılır; Türkiye ilanına gönderilen stok ve fiyat ona da yansır,
  ayrı gönderim yoktur.
- `micro` ülke kodundan bağımsızdır, belge "eşlemeyin" der. Tür bu yüzden
  ülkeden türetilmez; bayraksız yabancı ülke siparişi işaretlenmez.
- Ülke `orderCountryCode`'dan, yoksa `shipmentAddress.countryCode`'dan okunur.
  Adres gelen kutusunda maskelendiği için ülke kodu önce dışarı kopyalanır.
- Adres ilk sorguda boş gelebilir; sonraki durum değişikliğinde dolar.

34Pazar bu faturaları **kesmez**: fatura taslağımız istisna kodu, menşe ve
ihracat senaryosu taşımıyor.

## Ülke mağazası (`storeFrontCode`)

Kaynaklar:
- Kodlar ve KDV: https://developers.trendyol.com/v3.0/docs/5-regions-and-store-front-codes
- İş modeli: https://developers.trendyol.com/v3.0/docs/marketplace-business-model
- SSS: https://developers.trendyol.com/v3.0/docs/4-frequently-asked-questions
- Sınırlar: https://developers.trendyol.com/v3.0/docs/6-service-limitations

Bu model ilgili ülkede kayıtlı satıcı içindir (ya da Romanya çıkışlı Orta
Avrupa satışı). Türkiye'den mikro ihracat yapan satıcının buna ihtiyacı yoktur.

Belgede: aynı taban adres ve yollar, her istekte `storeFrontCode` başlığı.
Başlık yoksa istek **TR sayılır**; tanınmayan değer 400 döner. Aynı satıcı
numarası birden çok ülkede geçerli olabilir.

Yazılan:
- Her ülke ayrı bağlantıdır; hesap kimliği `123456:SA` olur, Türkiye
  bağlantısı `123456` kalır.
- Başlık kategori ağacı dışındaki bütün isteklere eklenir. Ağaç bütün Trendyol
  satıcılarınca paylaşıldığı için onda gönderilmez.
- Kayıtlı kod tanınmıyorsa istek atılmaz, TR'ye düşülmez.
- Para birimi: SAR, AED, RON belgede adıyla geçer. EUR (DE, GR, SK), CZK, KWD
  "yerel para birimi" kuralından türetildi. **BG sunulmaz**, birimi belgede yok.
- Kur çevrimi yapılmaz. TL fiyat ülke mağazasına gitmez; satıcı kanal fiyatı
  ya da kur kuralı girer (mevcut koruma).
- Ürün açma ve içerik güncelleme kapalıdır: KDV, kategori ve zorunlu alanlar
  ülkeye göre değişir. Stok, fiyat, içe aktarma ve sipariş yoklaması açıktır.
- İçe aktarma aynı SKU'lu mevcut ürünün fiyatını, metnini, görselini ezmez;
  yalnız ilan bağı kurar.
- Siparişi `foreign_storefront` işaretlenir, fatura kesilmez.

Anahtarı sonradan kapatmak açılmış ülke bağlantısını değiştirmez; bağlantı
kendi ülkesinde kalır, yalnız yenisi açılamaz.

## Belgeden cevaplanamayanlar: gerçek hesapta denenecek

Türkiye hesabı (mikro ihracatı açık bir satıcı):
1. Mikro ihracat siparişinde `currencyCode` TRY mi? Belgedeki örneklerin hepsi TRY.
2. `micro`, `is4P`, `3pByTrendyol`, `orderCountryCode` `v2/orders` yanıtında
   gerçekten geliyor mu, yurt içi siparişte ne yazıyor?
3. Mikro siparişte `vatRate` 0 mı, yurt içi oranı mı?

Ülke mağazası:
4. **En önemlisi:** `v2/orders` başlığa göre süzülüyor mu? Süzülmüyorsa aynı
   paket hem TR hem SA bağlantısına düşer ve **stok iki kez azalır**. Anahtar
   genel kullanıma bu doğrulanmadan açılmamalı.
5. İade, soru ve finans uçları süzülüyor mu (aynı çift kayıt riski)?
6. Ülkeler için ayrı API anahtarı mı veriliyor?
7. EUR/CZK/KWD varsayımı doğru mu, BG'nin birimi ne?
8. Panelde "Price/Stock Sync" açıkken API güncellemesi yok sayılıyor; yanıt bunu
   söylüyor mu?
9. Hız sınırı satıcı başına mı, ülke başına mı? Bizde kova bağlantı başınadır.

Belgenin kendi çelişkileri: mikro ihracat ülke listesi iki sayfada farklı;
okuma sınırı bir sayfada 1000, diğerinde 2000 istek/dk; v3.0 referansı hâlâ
`/orders` yolunu gösteriyor, rehber `v2/orders` diyor.

## Kapsam dışı bırakılanlar

- **İhracat Merkezi (AutoFT):** ayrı API, ayrı ürün/stok/fiyat/paket uçları ve
  ayrı başvuru ister.
- İstisna kodlu (301) ve DSM'ye e-Fatura kesimi; `invoiceStatus` ve red
  sebeplerinin (`invoiceRejectedReasonKeys`) izlenmesi.
- ETGB, GTIP, menşe alanlarının gösterimi; Romanya'nın depozito (SGR) ücreti.
