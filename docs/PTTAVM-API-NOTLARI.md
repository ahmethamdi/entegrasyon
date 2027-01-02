# PttAVM (ePttAVM) satıcı API'si: notlar (2 Ocak 2027)

Kod: `app/Domain/Channels/Adapters/Pttavm/`, test
`tests/Feature/Channels/PttavmAdapterTest.php`. Kanal **KAPALI**
(`is_active = false`): gerçek satıcı hesabıyla denenmedi.

## Kaynakların durumu

| Kaynak | Durum |
|---|---|
| https://ws.pttavm.com:93/service.svc?singleWsdl | **Okundu.** Resmi SOAP servisinin herkese açık WSDL'i. Kodun dayandığı tek tam kaynak. |
| https://developers.pttavm.com (yeni belge sitesi) | Otomatik okumaya kapalı (Cloudflare 403). Yalnız arama motorunun dizine aldığı alıntılar görüldü. |
| developer.pttavm.com | DNS kaydı yok. |

Aşağıda **DOĞRULANMADI** yazan her şey okunabilir bir resmi belgede
bulunamadı.

## İki API var, biri kaldırılacak

- **SOAP** (`ws.pttavm.com:93`): kullanıcı adı ve şifre. Bu sürüm bunu kullanır.
- **REST** (`integration-api.pttavm.com`): `Api-Key` + `access-token` +
  `X-Correlation-Id` başlıkları.
- Duyuru sayfasının alıntısı (https://developers.pttavm.com/tr/duyurular):
  token ile doğrulama zorunlu oldu, SOAP geçiş süresince çalışmaya devam
  ediyor, sonra kaldırılacak. **Tarih DOĞRULANMADI.** Açmadan önce PttAVM'ye
  sorulmalı; SOAP kapanacaksa adaptör REST'e taşınmalı.

REST'ten bilinenler (yalnız alıntı, kodda kullanılmıyor):

- `POST https://integration-api.pttavm.com/api/v1/products/upsert`: istekte en
  çok 1000 ürün, aynı istek 5 dakika içinde tekrarlanamaz. Yeni üründe
  kategori, ad, KDV, stok ve en az bir görsel zorunlu. `barcode` alanı
  satıcının stok kodu, `ean` ise barkod olarak tarif ediliyor.
  (https://developers.pttavm.com/tr/katalog-entegrasyonu/ueruen-ekleme-guncelleme)
- Kargo: `https://shipment.pttavm.com/api/v1/create-barcode`,
  `barcode-status`, `get-warehouse`.
  (https://developers.pttavm.com/tr/kargo-entegrasyonu/barkod-olustur,
  `/barkod-olusturma-kontrolu`, `/depo-listeleme`)
- Ürün listeleme, stok/fiyat ve sipariş yolları: **DOĞRULANMADI**.

## SOAP: taşıma ve kimlik (WSDL)

- Adres `https://ws.pttavm.com:93/service.svc`, SOAP 1.1,
  `SOAPAction: "http://tempuri.org/IService/<İşlem>"`.
- WS-Security: `UsernameToken` (PasswordText) + `Timestamp`, HTTPS üzerinden.
- Kalem alanları (DataContract) alfabetik sırada gönderilir.
- **93 numaralı port** standart dışıdır. `OutboundUrlGuard` yalnız
  `ws.pttavm.com:93` çiftine izin verir; adresin genel IP'ye çözülmesi şartı
  sürer. Sunucunun güvenlik duvarında bu porta ÇIKIŞ açık olmalıdır.
- Hız sınırı ve parti sınırı: **DOĞRULANMADI**. Saniyede 2 istek, istekte 50
  kalem kullanılıyor.
- Kimlik reddinin Fault kodu: WS-Security standardının kodları
  (`FailedAuthentication`, `InvalidSecurity`, `InvalidSecurityToken`) tanınır.
  Servisin gerçekte hangisini döndüğü **DOĞRULANMADI**.

## Kullanılan işlemler (hepsi WSDL'den)

| İş | İşlem | Not |
|---|---|---|
| Sağlık | `KullaniciTedarikciBilgisiGetir` | `TedarikciId` 0 ise sağlıksız. |
| İçe aktarma | `StokKontrolListesi(SearchPage)` | Sayfa tabanı (0/1), sayfa boyu ve diğer `Search*` değerleri **DOĞRULANMADI**. Kod iki tabanı da kaldırır, tekrarlanan sayfada durur. Pasif ve varyantlı ürünler alınmaz. |
| Okuma | `BarkodKontrolBulk(Barkod[])` | Yalnız birebir eşleşen barkod kullanılır. |
| Stok, fiyat | `UpdateProductsStockPrice(items)` | Tek kalemde stok ve fiyat birlikte. Yanıt `TrackingId`. |
| Sonuç | `GetProductsTrackingResult(trackingId)` | Ürün başına `FailureReasons`. `Status` metinleri **DOĞRULANMADI**, karar sayaçlara dayanır. |

### Stok ve fiyat neden oku-birleştir-yaz

Kalemde boş bırakılan alanın korunup korunmadığı belgede yok. Boş bırakmak
ürünü 0 TL'ye ya da 0 stoka düşürebilirdi. Bu yüzden önce kanaldaki satır
okunur, yalnız değişen alan üstüne yazılır. Okuma başarısızsa yazılmaz.

Kalem bazında gönderilmeyen durumlar (satıcıya sebebiyle gösterilir):

- barkod kanalda yok,
- ürün varyantlı (`Variants` kaleminde barkod alanı yok, varyant hedeflenemiyor),
- kanal fiyat, KDV oranı ya da stok dönmedi,
- ürün iskontolu ve fiyat gönderilecek (`Iskonto`'nun yüzde mi tutar mı
  olduğu **DOĞRULANMADI**).

Okuma ile yazma arasında kanal panelinden yapılan değişiklik ezilir; iki
çağrı arasındaki süre kadar kaçınılmaz bir risktir.

## Yazılmayan yetenekler

| Yetenek | Neden |
|---|---|
| Sipariş | `SiparisKontrolListesiV2` ve `SiparisDetay` WSDL'de var, ama sipariş durumu serbest metin ve değerleri hiçbir okunabilir belgede yok. Yanlış yorumlanan iptal stoğu kalıcı bozar. |
| Kargo bildirimi | Takip numarası bildiren işlem bulunamadı. PttAVM barkodu kendisi üretir (REST `create-barcode`). |
| Ürün yayınlama, kategori, onay | `UpdateProductsV3` ve `GetCategoryTree` WSDL'de var. Ancak `UpdateProductsV3`'ün YENİ ürün açtığı, `Barcode` alanının barkod mu stok kodu mu beklediği ve kategori yanıtının tam ağaç mı tek seviye mi olduğu doğrulanamadı. |
| Webhook | Belgede yok; `verifyWebhookSignature` daima `false`. |

## Açmadan önce

1. Satıcı hesabının web servis kullanıcı adı ve şifresi.
2. developers.pttavm.com'daki sipariş, ürün listeleme ve stok/fiyat
   sayfalarının PDF ya da metin hâli (tarayıcıdan kaydedilebilir).
3. SOAP'ın kapanış tarihi ve sunucu IP'sinin izin listesine girip girmediği.
4. Tek ürünle deneme: içe aktar, stok değiştir, `GetProductsTrackingResult`
   çıktısını ve fiyatın değişmediğini kontrol et.
