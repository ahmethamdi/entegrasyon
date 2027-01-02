# T-Soft — API notları (2 Ocak 2027)

Kod: `app/Domain/Channels/Adapters/Tsoft/TsoftAdapter.php`.
Kanal **kapalı** tohumlanır (`is_active = false`): yalnız belgedeki biçimlerle sahte HTTP üzerinde
denendi, gerçek mağazada denenmedi. Açma kararı kullanıcınındır.

## 1. Kaynaklar

Hepsi https://developer.tsoft.com.tr altında, 2 Ocak 2027'de okundu. API sürümü `2026-01`.

| Konu | Adres |
|---|---|
| Genel bakış, sürümler | /api/genel-bakis · /api/surumler |
| Kimlik doğrulama | /api/kimlik-dogrulama · /api/magazaya-ozel-entegrasyon |
| Kapsamlar, ağ kısıtı | /uygulama-gelistirme/kapsamlar · /uygulama-gelistirme/ag-izin-listesi |
| Hatalar, istek sınırı | /api/hatalar · /api/hiz-sinirlari |
| Süzgeç, sıralama, sayfalama | /api/sorgu-parametreleri |
| Ürün, kategori, stok | /api/urunler · /api/katalog · /api/katalog-yapisi · /api/stok |
| Sipariş, gönderi, iade | /api/siparisler · /api/gonderiler · /api/iadeler |
| Mağaza | /api/magaza |
| Uygulama (OAuth), eski kurulumdan geçiş | /uygulama-gelistirme/oauth-akisi · /uygulama-gelistirme/eski-kurulumdan-gecis |

## 2. Bağlantı

Mağazaya özel anahtar. 34Pazar'ın T-Soft'a başvurması gerekmez.

1. T-Soft paneli → **Ayarlar → Kullanıcılar ve İzinler → API Erişimi** → yeni anahtar.
2. **"Ağ kısıtı"** kartına 34Pazar sunucusunun **çıkış IP adresi** eklenir. Eklenmezse her istek 403
   alır; kısıt yokken kapsam vermek 422 döner.
3. Kapsamlar: `read_products`, `write_products`, `write_product_prices`, `read_inventory`,
   `write_inventory`, `read_orders`, `write_order_status`, `read_shipping`.
   Müşteri kişisel verisi kapsamı **istenmez**.
4. Client ID, Client Secret ve alan adı 34Pazar'a girilir.
5. Bağlantı ayarlarında iptal ve "kargoya verildi" durumu seçilir (zorunlu).

`POST /auth/client-tokens` 24 saatlik anahtar verir (dakikada 10 istek). Yenileme anahtarı yoktur;
aynı çiftle yeniden alınır. Tarama anahtarı bitmeden üç saat önce tazeler.

Tek tıkla kurulan çok mağazalı uygulama T-Soft 360 ortaklığı ister (partners.tsoft360.com). Webhook
da yalnız o uygulamalara açıktır. Bu sürüm onu kullanmaz.

## 3. Uç noktalar

Kök: `https://{magaza}/api/v3/admin/2026-01`. Biçim JSON:API: `Accept: application/vnd.api+json`
yoksa 406, kaynak yazımında `Content-Type` yoksa 415. `-actions` uçları düz JSON alır.
Sınır: mağaza başına dakikada 120 istek, toplu uçlar dakikada 20.

| İş | Uç | Not |
|---|---|---|
| Sağlık | `GET config/shop`, `catalog/products`, `order/orders`, `catalog/warehouses` | Eksik kapsam adıyla söylenir |
| İçe aktarma | `GET catalog/products?filter[idGreaterThan]&sort=id&include=variants,images,currency` | `include=variants` ile sayfa en çok 25 |
| Stok | `POST catalog/warehouse-stocks/-actions/batch-set` | Mutlak değer, 100 satır, ana depo (`stockField=1`) |
| Fiyat | `POST catalog/products/-actions/batch-prices`, `catalog/variants/-actions/batch-prices` | KDV **hariç** |
| Mutabakat | `GET catalog/products?filter[id]=1,2`, `catalog/variants?filter[id]` | |
| Ürün açma | `POST catalog/products` + `X-Idempotency-Key` | Yalnız tek varyantlı ürün |
| Görsel | `POST catalog/product-images/-actions/batch-from-url` | Arka planda işlenir |
| İçerik, vitrinden kaldırma | `PATCH catalog/products/{id}` | Gönderilmeyen alan değişmez; `visibility: 0` |
| Var olan ürün | `filter[exact.sku]`, `filter[exact.productCode]` | |
| Sipariş | `GET order/orders?include=items`, `GET order/orders/{id}/items` | İki geçiş, §4 |
| Kargo | `POST order/orders/{id}/-actions/status` | `currentStatusId` uyuşmazsa 409 |
| Kargo firmaları | `GET order/cargo-companies` | |
| Ayar seçenekleri | `GET order/order-statuses`, `GET catalog/category-trees` | |

Toplu uç 200 döner ama satır başına sonuç taşır (`meta.results[].index/status/errors`). Geçmeyen ya
da bildirilmeyen satır senkron sayılmaz; satır hatası 5xx ise bütün parti yeniden denenir.

403 kimlik hatası **sayılmaz** (eksik kapsam ya da ağ kısıtı): sayılsaydı devre kesici süresiz açılır
ve fiyat kapsamı eksik diye stok da dururdu.

## 4. Sipariş kararları

- İki geçiş: `filter[placedBetween]` (yeni) ve `filter[rangeBetween.updatedAt]` (değişen). Hiç
  değişmemiş siparişin `updatedAt`'i boştur; tek geçiş ya yeniyi ya iptali kaçırırdı.
- Süzgeçler Türkiye saatiyle, yanıtlar UTC.
- Durum numaraları mağazaya özeldir, sabit yazılmaz. Yalnız `1` (tamamlanmamış) sabittir, alınmaz.
- `isMarketplace` sipariş alınmaz: aynı satış pazaryeri bağlantısından gelir ve stok iki kez düşerdi.
  **Bedeli:** pazaryerini yalnız T-Soft'a bağlayıp 34Pazar'a bağlamayan satıcıda o satış stok düşürmez.
- Bağlantıdan önce verilmiş sipariş alınmaz. İptal yalnız daha önce alınmış siparişte stok ekler.
- Ad, e-posta, telefon, adres gelen kutusuna yazılmaz.
- `order/shipments` kullanılmaz: kargo entegrasyonu açık mağazada gönderi firmaya yeniden iletilebilir.

## 5. DOĞRULANMADI

| Konu | Koddaki karar |
|---|---|
| `discountPrice: 0` "indirim yok" mu | Öyle sayıldı; üstü çizili fiyat kalkınca 0 gönderilir |
| `currencyId` gönderilmezse hangi para birimi | Mağaza varsayılanı sayıldı; varsayılan farklıysa ürün açılmaz |
| `included` içinde para birimi tipi (`currencies`, `code`) | Çözülemezse fiyat okunmaz ve yazılmaz |
| `included` içinde görsel tipi | `images` ve `product-images` ikisi de kabul edilir |
| Sipariş yanıtında `relationships.items.data` | Yoksa kalemler ayrı uçtan okunur |
| `fields[products]` ile ilişki adları birlikte istenebiliyor mu | Belgedeki adlarla istenir |
| Varyantın `salePrice: 0` değeri "ürün fiyatı geçerli" mi | Fiyat yok sayılır, 0 TL yazılmaz |
| Mağazada birden çok iptal durumu olabilir mi | Tek durum seçilir |

## 6. Yazılmayanlar

- **Varyantlı ürün açma**: mağazanın seçenek değeri kimliklerini ister, 34Pazar bunları eşleştirmiyor.
- **Varyantta ad/açıklama güncelleme**: ad ana ürünündür, bütün varyantları değiştirirdi.
- **İade (`SupportsReturns`)**: kalem iadesi (`quantityRefund`) malın depoya döndüğünü söylemez.
- **Webhook**: mağazaya özel anahtarda yok.
- Yeni ürünlerin tümü ayarda seçilen tek kategoriye girer.

## 7. Gerçek mağazada bakılacaklar

1. Anahtar + IP kısıtı; sağlık kontrolü dört okumayı da geçiyor mu.
2. Tek üründe ve tek varyantta stok gönder; ana depoda doğru mu.
3. Fiyat gönder (indirimli, sonra indirimsiz); vitrinde KDV dahil tutar ve §5 ilk satır.
4. Sipariş ver, durumunu değiştir, iptal et; stok düşüp geri geliyor mu.
5. Takip numarası gönder; müşteriye giden bildirim tek mi.
6. Ürün aç; kategori, KDV, para birimi ve görseller doğru mu.
