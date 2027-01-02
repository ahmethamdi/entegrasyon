# Wix Stores — API notları

2 Ocak 2027 · kaynak: dev.wix.com ve support.wix.com · **gerçek mağazada denenmedi, kanal kapalı doğar**

Kod: `app/Domain/Channels/Adapters/Wix/`. Testler: `tests/Feature/Channels/WixAdapterTest.php`,
`tests/Feature/Orders/WixOrderSliceTest.php`.

## Özet

| Yetenek | Durum | Not |
|---|---|---|
| Ürün içe aktarma | var | varyant başına, stok varsayılan konumdan |
| Stok | var | mutlak, `revision` ile, yalnız varsayılan konum |
| Fiyat | var | mutlak; ürünün tamamı okunup geri yazılır |
| Sipariş, iptal, stoğa iade | var | yoklama |
| Kargo bildirimi | var | kalan adetler tek gönderi |
| Ürün açma (`SupportsCatalog`) | yok | yazılmadı; Wix'te açılan ürün içe aktarılır |
| Kategori, onay | yok | mağaza kanalında gerek yok |
| İade talebi (`SupportsReturns`) | yok | kullanılan sipariş uçları talep taşımıyor, yalnız sonucu taşıyor |
| Webhook | yok | API anahtarıyla kurulumu belgede yok |
| Catalog V1 | yok | bağlanırken açık mesajla reddedilir |

## Satıcı kurulum adımları

1. `manage.wix.com/account/api-keys` adresi açılır. Sayfayı hesap sahibi (ya da ortak sahip) açar; Wix SMS kodu isteyebilir.
2. Yeni anahtar oluşturulur, ad olarak "34Pazar" yazılır.
3. Wix Stores ve eCommerce izinleri okuma ve yazma olarak seçilir. Gereken kapsamlar:
   - `SCOPE.STORES.CATALOG_READ_LIMITED`, `SCOPE.STORES.PRODUCT_READ`, `SCOPE.STORES.PRODUCT_READ_ADMIN` (gizli ürün ve maliyet), `SCOPE.STORES.PRODUCT_WRITE`
   - `SCOPE.STORES.INVENTORY_ITEM_READ`, `SCOPE.STORES.INVENTORY_ITEM_WRITE`, `SCOPE.STORES.LOCATION_READ_LIMITED`
   - `SCOPE.DC-STORES.READ-ORDERS`, `SCOPE.DC-STORES.MANAGE-ORDERS`
4. Site erişiminde mağazanın bulunduğu site seçilir. Anahtar bir kez gösterilir.
5. Site kimliği, site paneli açıkken adresteki `/dashboard/` sonrasındaki koddur.
6. 34Pazar'da Kanallar → Wix: anahtar, site kimliği ve para birimi girilir.
7. Wix mağaza ayarında stoğun **"When the order is placed"** anında düşmesi seçilir (gerekçe aşağıda).

## Doğrulananlar (belgeden)

### Kimlik

- Ortak başvurusu ve Wix uygulaması **gerekmez**. Satıcının kendi API anahtarı mağaza verisine yetiyor.
- Başlıklar: `Authorization: <anahtar>` (`Bearer` yok) ve `wix-site-id`. Site, anahtarın hesabına ait olmalı.
- Anahtar süresizdir; iptal edilene ya da yenilenene kadar geçerlidir. Token yenileme yazılmadı.

### Katalog sürümü

- `GET /stores/v3/provision/version` → `V1_CATALOG`, `V3_CATALOG`, `STORES_NOT_INSTALLED`. Yanlış sürümün ucu hata verir.
- Yalnız V3 desteklenir. Sağlık kontrolü V3 görmeden bağlantıyı açmaz.

### Ürün ve fiyat

- `PATCH /stores/v3/products/{id}` güncel `revision` ister. Dizi alanları **birleştirilmez, ezilir**; `options` ile `variantsInfo.variants` birlikte gider. Yalnız bir varyant gönderilirse ötekiler silinir.
- Bu yüzden ürün okunur, yalnız fiyat değişir, tamamı geri yazılır. Okunan varyant sayısı `variantSummary.variantCount` ile tutmuyorsa yazılmaz.
- `actualPrice` satış fiyatı, `compareAtPrice` üstü çizili fiyattır. Bizde üstü çizili fiyat yoksa Wix'teki **korunur**. Yeni fiyat onun üstüne çıkarsa kalem nedeniyle reddedilir; kampanya sessizce silinmez.
- Maliyet `MERCHANT_DATA` alanıyla okunur. İzin yoksa Wix 403 `NO_PERMISSION_TO_READ_MERCHANT_DATA` döner; fiyat yazılmaz, yoksa maliyetler silinirdi.
- Ürünün para birimi bağlantıdakiyle aynı değilse fiyat yazılmaz.

### SKU

- Varyant SKU'su boş olabilir. Boş ya da aynı sayfada tekrarlı SKU yerine `WIX-…` üretilir.
- Eşleşme her yerde `{ürün}:{varyant}` kimliğiyledir. Bağlı ürünün siparişinde Wix SKU'su değil kimlik esas alınır. Kimlik bulunamazsa ilk varyanta düşülmez.

### Stok

- `POST /stores/v3/bulk/inventory-items/update`: kalem başına `revision` ve mutlak `quantity` (üst sınır 99.999).
- Wix satışı varsayılan konumdan düşer; biz de yalnız oraya yazarız.
- Takibi kapalı ürüne yazılmaz: adet göndermek takibi açar. Kalem nedeniyle düşer. İçe aktarma ve mutabakatta adet "bilinmiyor" sayılır, 0 değil.
- Sonuç kimlikle eşlenir. Yanıtta bulunmayan kalem başarılı sayılmaz. Çakışan kalem bir kez yeniden okunup denenir, sürerse geçici hata olarak kalır.

### Sipariş

- `POST /ecom/v1/orders/search`, `updatedDate` süzgeci ve imleç.
- Stoğu yalnız `APPROVED` (ya da sonradan `CANCELED`) sipariş düşürür. `INITIALIZED`, `PENDING`, `REJECTED` ve `demo` (test) sipariş atlanır. Bilinmeyen durum kalemsiz `updated` olur, stok oynatmaz.
- Çevrimdışı ödemeli sipariş `APPROVED` + `NOT_PAID` gelir; satıştır, stok düşer.
- `refundQuantity` yalnız para iadesidir. Stoğa dönen adet `restockQuantity`'dir ve toplamdır; farkı çekirdek alır.
- Olay kimlikleri: `{id}:created`, `{id}:CANCELED`, `{id}:restock:{özet}`, `{id}:{durum}:{ödeme}:{kargo}`.
- Bağlantıdan önce verilmiş sipariş atlanır; o satış açılış stoğundadır.
- Alıcı adı, e-posta, telefon ve adres gelen kutusuna yazılmaz.

### Çift düşüm

Wix satışta kendi stoğunu düşer, biz siparişi kendi defterimizden düşeriz, sonra Wix'e **mutlak** değer yazarız. Fark değil değer gittiği için iki kez düşmez (`a_sale_is_counted_once_on_both_sides`).

**Ödeme ayarı:** satıcı "Only after the order is paid" seçtiyse, ödenmemiş siparişte biz önce yazarız, Wix ödeme gelince bir kez daha düşebilir. Wix geçici olarak eksik gösterir, mutabakat düzeltir. Bu yüzden "When the order is placed" istenir.

### Kargo

- `POST /ecom/v1/fulfillments/orders/{id}/create-fulfillment`. Önce sipariş ve mevcut gönderiler okunur, yalnız kalan adet gönderilir. Aynı takip numarası ikinci gönderi açmaz.
- Hazır firma kodları: fedex, ups, usps, dhl, canadaPost, hermes. Diğer firmalar adıyla gider.

## Doğrulanamayanlar

- Hız sınırının sayısı belgede yok. 429'da "bir dakika bekle" deniyor; temkinli 2 istek/sn seçildi.
- Anahtarın uzunluğu yazmıyor; form 4096 karaktere kadar kabul eder.
- İzinlerin anahtar sayfasında hangi adla göründüğü.
- Toplu stok yanıtında `revision` çakışmasının hata kodu. Bilinmeyen kod yeniden denenebilir sayılır.
- `$in` süzgecinin üst sınırı.
- Ürün okuma yanıtı önbellekten gelebilir; eski `revision` 409 üretir ve iş yeniden denenir.
- Geri yazmada boş `physicalProperties: {}` ve seçenek görsellerinin (`media`, `displayImage`) aynen kabul edilip edilmediği.

## Bilinen sınırlar

- Wix'te iptalde "stoğa geri koy" seçilmese bile biz iptali stoğa ekler ve mutlak değeri yazarız.
- Sipariş sonradan düzenlenip adedi değişirse stok düzeltilmez.
- Stoğa dönmeyen para iadesi ayrı iade kaydı açmaz; ödeme durumunda görünür.
- Tekrarlı SKU yalnız aynı içe aktarma sayfasında (100 varyant) fark edilir.
- Birden çok konumda stok tutan mağazada yalnız varsayılan konum okunur ve yazılır.

## Gerçek mağazada denenecekler (kanalı açmadan önce)

1. Bağlantı `active` oluyor mu; V1 mağaza ve eksik izin anlaşılır mesaj veriyor mu.
2. İçe aktarma: seçenekli, seçeneksiz, gizli, SKU'suz ve takipsiz ürün.
3. Stok yaz, panelden kontrol et; aynı anda panelden değiştirip çakışmayı gör.
4. **Yedek bir üründe** tek varyantın fiyatını değiştir. Sonra öteki varyantlar, üstü çizili fiyat, maliyet, ağırlık, barkod, seçenek renkleri ve görselleri aynı mı bak. En riskli adım budur.
5. Sipariş: çevrimiçi ve çevrimdışı ödeme, iptal, stoğa iadeli ve iadesiz para iadesi, kısmi iade.
6. Kargo: kısmi gönderi, Türk kargo firması adı, elle "gönderildi" işaretlenmiş sipariş.
7. Yanıt başlıklarında hız sınırı bilgisi var mı.

Denemeden sonra: `channel_types.is_active` açılır ve sonuç `CertificationEvidence`'a yazılır.

## Logo

Wix'in kendi [Design Assets](https://www.wix.com/about/design-assets) sayfasındaki siyah logo ve sitesindeki kare ikon, değiştirilmeden kullanıldı. Ayrıntı `public/images/channels/KAYNAKLAR.md`.

## Kaynaklar

- Anahtar: https://dev.wix.com/docs/go-headless/authentication/admin/generate-an-api-key · https://dev.wix.com/docs/go-headless/authentication/admin/make-rest-api-calls-with-an-api-key
- Catalog V3 (ürün, salt okunur varyant, stok kalemi, konum, V1→V3 geçişi): https://dev.wix.com/docs/api-reference/business-solutions/stores
- Sipariş ve gönderi: https://dev.wix.com/docs/api-reference/business-solutions/e-commerce
- Stok düşme zamanı: https://support.wix.com/en/article/wix-stores-setting-when-inventory-gets-updated
- Stok yönetimi: https://support.wix.com/en/article/wix-stores-about-inventory-management
- Sipariş gönderme: https://support.wix.com/en/article/wix-stores-fulfilling-store-orders
