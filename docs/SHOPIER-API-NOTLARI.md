# Shopier — API notları (2 Ocak 2027)

Kod: `app/Domain/Channels/Adapters/Shopier/ShopierAdapter.php`.
Kanal **kapalı** tohumlanır (`is_active = false`): yalnız belgedeki biçimlerle sahte HTTP üzerinde
denendi, gerçek Shopier hesabında denenmedi. Açma kararı kullanıcınındır.

## 1. Kaynaklar

Hepsi 2 Ocak 2027'de okundu. Dizin: https://developer.shopier.com/llms.txt (her sayfanın sonuna
`.md` eklenince düz metni ve OpenAPI şeması gelir).

| Konu | Adres (`https://developer.shopier.com` +) |
|---|---|
| Kişisel erişim anahtarı (PAT) | /docs/creating-and-using-pats · /docs/pats-and-apps |
| OAuth uygulaması, inceleme | /docs/oauth-20-flow · /docs/introduction-to-app-reviews |
| İzinler | /docs/permission-scopes |
| Ürün | /reference/get-products · /post-products · /put-products-id · /the-product-model |
| Sipariş | /reference/orders · /get-orders · /put-orders-id · /the-order-model |
| İade | /reference/get-refunds · /post-refunds · /the-refund-model |
| Kargo kodu | /reference/post-shippings |
| Webhook | /reference/webhook-configuration · /events-headers-payloads |
| Sınır, sayfalama, hata | /reference/rate-limits · /pagination · /response-codes |

## 2. Bağlantı

Kök `https://api.shopier.com/v1/`, `Authorization: Bearer {PAT}`. Satıcı iki adımlı doğrulamayı açar,
hesabında kişisel erişim anahtarı üretir (bir kez gösterilir) ve mağaza adıyla birlikte girer.

- Sağlık kontrolü `GET shop/settings` → `name` ile girilen mağaza adını karşılaştırır; sonra ürün,
  sipariş ve iade listelerini okur. Yazma izni ancak ilk yazmada anlaşılır.
- `GET shop/owner` kullanılmaz: IBAN ve kişisel veri döndürür.
- ⚠️ **Belge PAT'ı başkasına vermeyi önermiyor**: anahtar hesabın tamamına erişir ve "geliştirici
  isterse uygulama kaydetmesini söyle" deniyor. Doğru uzun vadeli yol **OAuth uygulamasıdır**
  (erişim anahtarı 3 gün, yenileme anahtarı tek kullanımlık). 34Pazar'ın geliştirici kaydı ve Shopier
  incelemesi gerekir; yazılmadı. Kanalı açmadan önce bu karar verilmeli.

Gerekli izinler (OAuth'a geçilirse): `products:read/write`, `orders:read/write`, `refunds:read`,
`shop:read`.

## 3. Uç noktalar

| İş | Uç | Not |
|---|---|---|
| İçe aktarma | `GET products?sort=dateAsc&page&limit=50` | Sayfa sayısı `Shopier-Pagination-Total-Pages` başlığında |
| Stok, fiyat | `GET products/{id}` → `PUT products/{id}` | Toplu uç yok; iş başına iki istek |
| Mutabakat | 40 ürüne kadar `GET products/{id}`, fazlasında liste | |
| Ürün açma | `POST products` | §5 |
| Sipariş | `GET orders?dateStart&sort=dateAsc` | `dateStart` **verilme** tarihi; değişiklik süzgeci yok |
| İade | `GET refunds?status=succeeded&dateStart` | `dateStart` işlenme tarihi |
| Kargo | `GET orders/{id}` → `PUT orders/{id}` `{fulfillments: {productType, shippingCompany, trackingNumber}}` | Firma sabit liste; bilinmeyen `other` |

Sınır: kullanıcı başına dakikada 200 istek, 429 + `Retry-After`. 403 eksik izindir ve `VALIDATION`
sayılır; kimlik hatası sayılsaydı devre kesici bütün akışı durdururdu.

## 4. Ürün, stok ve fiyat kararları

- **SKU ve barkod YOK** (üründe, varyantta, sipariş satırında). Kimlik `{ürün}` ya da
  `{ürün}-{seçim}-{seçim}` (seçimler sıralı); SKU `SHOPIER-{kimlik}`. Seçim kimliği mağaza genelidir,
  bu yüzden kimlik ürünü de taşır.
- Sonuç: içe aktarılan ürün, başka kanaldan gelmiş aynı ürünle **kendiliğinden eşleşmez**; satıcı
  panelden birleştirir ya da eşleştirir.
- Stok ve fiyat mutlaktır. Değer zaten doğruysa yazılmaz. Varyantta bütün `variants` dizisi okunup
  geri yazılır; ürün başına kilit vardır.
- İçe alınan ve gönderilen fiyat `price` (liste). `discount` / `discountedPrice` okunduğu gibi geri
  yazılır. Yeni fiyat kampanyanın altındaysa yazılmaz. 34Pazar'ın üstü çizili fiyatı gönderilmez:
  karşılığı kampanya alanıdır.
- Para birimi (TRY, USD, EUR) üründen okunur; bağlantınınkinden farklıysa fiyat yazılmaz.

## 5. Ürün açma

`POST products` zorunlu alanları: `title`, `type`, `media`, `priceData`, `shippingPayer`.

- Yalnız **tek varyantlı** ürün açılır. Varyant, mağazada önceden var olan seçenek/seçim kimliklerini
  ister; 34Pazar bunları eşleştirmiyor.
- `shippingPayer` tahmin edilmez, bağlantı ayarında satıcı seçer. KDV oranı gönderilmez (isteğe bağlı).
- Görsel en çok 5 ve jpg, jpeg, png, bmp. Başka biçim elenir; hiç kalmazsa ürün açılmaz.
- Cevabı kaybolan açma isteğinde ürün ad ve açılış zamanıyla aranır; tam bir eşleşme yoksa
  üstlenilmez.
- Güncellemede yalnız ad ve açıklama gider; varyantlı ürünün içeriği güncellenmez.
- Kaldırma yazılmadı: API'de gizleme yok, yalnız kalıcı silme var.

## 6. Sipariş, webhook ve iade

**Yoklama seçildi.** Webhook belgelidir: `Shopier-Signature` = HEX `hmac_sha256(ham gövde, token)`.
Ama `token`'ı Shopier üretir ve yalnız abonelik açılırken, her olay için ayrı verir; çekirdeğin webhook
kaydı sırrı kendisi üretir. İmza doğrulaması yazıldı, kayıt akışı yazılmadı.

"Değişen siparişler" süzgeci olmadığı için her tur üç geçiştir: yeni siparişler (bir günlük pay) →
iadeler (bir günlük pay) → bizde kargo bekleyip Shopier'in kargo bekleyenler listesinde olmayanlar
(son 60 gün, tur başına en çok 50 okuma).

- Olay kimlikleri: `{id}:created`, `{id}:updated:fulfilled`, `{id}:fulfilled:{takip}`,
  `{id}:cancelled`, `{id}:refunded:{iade}`.
- Bağlantıdan önceki sipariş ve ödenmemiş sipariş alınmaz.
- **İptal durumu belgede yok.** Kargolanmadan tamamı iade edilen sipariş iptal sayılır, stok geri
  eklenir. Kargolanmış siparişin iadesi ve kısmi iade yalnız para kaydıdır: iadede ürün satırı ve adet
  yok, malın döndüğünü de söylemez. Dönen malı satıcı stoğa kendisi ekler.
- Satır kimliği yok; ürün + seçim + ek seçenekten kurulur, tekrar ederse `#2` eklenir.
- Ad, adres, telefon, e-posta, kimlik numarası ve alıcı notu gelen kutusuna yazılmaz.

## 7. DOĞRULANMADI

| Konu | Koddaki karar |
|---|---|
| `PUT products` kısmi mi | Üst düzeyde yalnız değişen alan, iç içe yapıda tamamı gider. Yanıtta ad, varyant, kampanya ya da fiyat değişmişse gönderim kalıcı hatayla durur |
| Geri yazılan varyant görselini Shopier yeniden indirir mi | Okunan adres aynen gönderilir |
| Varyantlı üründe ürünün kendi stok ve fiyatı nasıl hesaplanır | Yalnız varyant yazılır |
| Siparişteki `selection[].id` = üründeki `selectionId` mi | Öyle sayıldı. Değilse varyantlı satır eşleşmez ve stok düşmez |
| `selectionId` dizi mi metin mi (şema dizi, webhook örneği metin) | İkisi de okunur |
| Kargosuz tam iade gerçekten iptal mi | Öyle sayıldı, stok döner |
| Ödemesi geç onaylanan siparişin `dateCreated` değeri | Bir günlük pay; daha geç onaylanırsa kaçar |
| Takip gönderince alıcıya bildirim gidiyor mu | Kapanmış sipariş ikinci kez yazılmaz |
| WebP görsel | Belgedeki listede yok; gönderilmez |

## 8. Yazılmayanlar

OAuth uygulaması (§2), webhook kaydı (§6), çok varyantlı ürün açma ve ürün kaldırma (§5), iade talebi
onayı, Shopier'in ücretli kargo kodu (`POST shippings`), indirim kodları, bakiye ve hakediş.

## 9. Gerçek hesapta bakılacaklar

1. **İlk iş:** tek varyantsız üründe stok gönder; ad, açıklama, görsel, kategori ve fiyat yerinde mi.
2. Aynısını varyantlı üründe yap; öbür varyantların stoğu, fiyatı ve görseli yerinde mi.
3. Kampanyalı üründe fiyat gönder; indirim duruyor mu.
4. Varyantlı ürün siparişi ver; satır doğru varyantla eşleşip stoğu düşürüyor mu.
5. Kargolanmadan tam iade yap; stok bir kez geri geliyor mu. Sonra kısmi iade; stok değişmemeli.
6. Kargoyu bir kez 34Pazar'dan, bir kez Shopier'den gir; iki yönde de durum ve takip doğru mu.
7. 34Pazar'dan tek varyantlı ürün aç; görsel ve kargo ödeyen seçimi doğru mu.
8. Salt okunur anahtarla dene; hata metni izin eksikliğini söylüyor mu.
