# Temu API notları

Okuma tarihi: 2 Ocak 2027. Adaptör: `app/Domain/Channels/Adapters/Temu/`.
Gerçek hesapla denenmedi. Kanal seeder'da `is_active = false` doğar.

Kaynak: Temu Partner Platform belgesi, AB sürümü
(`https://partner-eu.temu.com/documentation?menu_code=…`). Aşağıdaki sayfalar
girişsiz okunuyor; tabloda her işlemin `menu_code`'u var. Ziyaretçiye kapalı
olanlar: "Model Site and Region", "Guide of price", "Sandbox Test Shops".

## Kapsam

| Yetenek | Durum |
|---|---|
| Sağlık kontrolü | Var |
| Ürün içe aktarma | Var |
| Stok | Var (mutlak hedef) |
| Fiyat | Var (taban fiyat; API izni beyaz listeye bağlı) |
| Sipariş, iptal, iade | Var (yoklama) |
| Kargo bildirimi | Var (tek paket) |
| Ürün açma, güncelleme, satıştan kaldırma | Var |
| Onay takibi | Var |
| Taksonomi | Yazılmadı: V3 ürün açma kategori adını alıp kendisi eşler, belge ağacın çekilmesine gerek olmadığını söyler |
| Toplu iş sonucu | Yazılmadı: yazma uçları sonucu aynı yanıtta verir, sorgulanacak iş numarası yok |
| Webhook | Yazılmadı: HMAC imzalı ve şifreli; uygulama ve satıcı aboneliği ayrıca onay ister |

Yalnız **yerel satıcı (Local, `mallType` 100)** mağazaları. Yarı yönetilen
(Semi) mağazaların uçları farklıdır.

## Uç nokta ve bölgeler

`POST https://openapi-b-eu.temu.com/openapi/router` (JSON). İşlem `type`
alanındadır. ABD `openapi-b-us`, diğer bölgeler `openapi-b-global` kullanır ve
her bölge ayrı uygulama (app_key) ister (`35deeadad62342cab02d94555ac3c1ea`).

Türkiye mağazası AB uç noktasındadır; farkı para birimi (TRY), site (174) ve
`regionId` (203). Para birimleri: TR TRY, GB GBP, PL PLN, SE SEK, DK DKK,
RO RON, diğer AB ülkeleri EUR
(`85762c6ccc5a4dbc8c023ea5e10c6dc0`, `sub_menu_code=17b01376cfff4877a144df2c09ce3ace`).

Desteklenmeyenler:

- **Çekya, Macaristan:** fiyat tam sayı girilir. Sipariş tutarı "en küçük para
  birimi" cinsindendir ve bu ülkelerde ölçeğin 1 mi 100 mü olduğu belgede yok.
  Tahmin 100 kat hatalı tutar üretebilirdi.
- **ABD, Kanada, Avustralya, Meksika, Japonya, Kore:** ayrı uç nokta ve uygulama;
  ABD'de ölçüler pound ve inç.

## İmza ve ortak alanlar

`6186d465fdc741d3823fddf04abba8f5`, `01ce2b3813e14219b9f9f55aa92ea571`

`type`, `app_key`, `access_token`, `timestamp` (saniye, ±300), `data_type`
(`JSON`), `sign`. İmza: `sign` dışındaki üst düzey alanlar ada göre ASCII artan;
`anahtar + değer` ayraçsız; başa ve sona app_secret; MD5, büyük harf. Dizi ve
nesneler JSON metnidir. Belgenin örnek vektörü testte doğrulanıyor.

İç içe nesneyi sunucunun hangi biçimde yeniden yazdığı DOĞRULANMADI. Gövde bu
yüzden imzadaki metinle bayt bayt aynı gönderilir.

Yanıt: `{success, errorCode, errorMsg, result}`. Hata da HTTP 200 ile gelir.

Hata kodları (`a3d787f166a549f6900053c572365f90`):

| Sınıf | Kodlar |
|---|---|
| Kimlik | 3000001, 3000020, 3000022, 3000026, 3000028, 3000030–3000034, 5000003 (IP izni yok) |
| Hız | 4000004, 150011131 |
| Geçici | 2000000, 3000011/12 (saat farkı), 4000000, 7000000, 130010000, 150010002, 150010005, 140020008 |
| Kalıcı | diğerleri; "bu API'ye yetkin yok" (3000021, 3000027, 5000000) dahil |

Yetki hatası kimlik sayılmaz: fiyat API'si izinsizken stok da dururdu.

Hız: uygulama başına 20 istek/sn (`17dc3fac0b684986ba5b131a70a05f58`).

## Yetkilendirme

`7289390cfd724be4a196f11ebe45a896`

Satıcı `https://seller-eu.temu.com/open-platform/client-manage` sayfasında
uygulamayı yetkilendirir ve token'ı kopyalar. Yenileme ucu bulunamadı; süresi
dolan token elle yenilenir. Sunucu IP'si uygulamaya tanımlanır.

`bg.open.accesstoken.info.get` (`86aa980f05264a53a8f5634386399469`): `mallId`,
`mallType`, `regionId`, `expiredTime` (saniye), `apiScopeList`. Sağlık kontrolü
beşini de denetler.

## Ürün, stok, fiyat

| İşlem | menu_code | Not |
|---|---|---|
| `bg.local.goods.sku.list.query` | `9844039f01204efea2c7355dfdc1eace` | içe aktarma ve mutabakat; sayfa 100; `skuSearchType` 1 = aktif + pasif |
| `temu.local.sku.list.retrieve` | `4b8fcc68f0f4463ab59225d677301413` | onay durumu ve "SKU Temu'da var mı"; `pageToken` ile sayfalanır |
| `bg.local.goods.stock.edit` | `8b7845c1b6e54c5c81c1eebe4ee829d6` | yalnız `skuStockTargetList` (mutlak); ürün başına bir istek; 0–1.000.000 |
| `bg.local.goods.priceorder.change.sku.price` | `8616b0a1a8114c66919739862bf46f79` | taban fiyat; beyaz liste izni; bekleyen fiyat görevi varken reddedilir |
| `temu.local.goods.v3.add` | "Product Publishing API V3 Integration Guide" | bütün varyantlar tek istekte |
| `bg.local.goods.partial.update` | `bg.local.goods.partial.update` sayfası | gönderilmeyen alan korunur |
| `bg.local.goods.sale.status.set` | `40fd5e090dbb4a3790d1c2b88223ec5e` | `operationType` 2 = varyant |

- Kimlik: `external_id` = `skuId`, `external_parent_id` = `goodsId`.
- `requestUniqueKey` gönderilmez: zaman aşımından sonraki yeniden deneme aynı
  anahtarla reddedilirdi. Hedef mutlak olduğu için tekrar zararsızdır.
- Fiyat değişikliği Temu'nun onayına takılabilir; kabul edilen istek hemen
  geçerli sayılmaz, farkı fiyat mutabakatı gösterir. DOĞRULANMADI.

### Ürün açma

- `externalGoodsId` = ürün SKU'su, `externalSkuId` = varyant SKU'su; ikisi de
  mağazada tekil.
- Yanıt yalnız `goodsId` taşır. `external_id` geçici olarak SKU'dur; gerçek
  `skuId`'yi onay taraması yazar.
- İlk varyantın işi bütün varyantları gönderir, kardeşler sonucu paylaşır.
- Ağırlık varyanttan gelir. Ölçüler katalogda yok; `0` gönderilir ve Temu
  varsayılanı (10 × 20 × 30 cm, ağırlık yoksa 100 g) kullanır.
- Marka adı Seller Center'daki tescilli adla aynı olmalı. Uymazsa ne olduğu
  DOĞRULANMADI.
- Seçeneksiz ürün zorunlu `variations` alanında "Model = SKU" taşır.
  Mağazada nasıl göründüğü DOĞRULANMADI.
- AB'nin istediği üretici ve uygunluk bilgileri gönderilmez. Temu isterse ürün
  "eksik bilgi" durumuna düşer; panel bunu sebebiyle gösterir.

Durum eşlemesi (`skuSubStatus`): `ACTIVE*` ve `OUT_OF_STOCK` onaylı; `CLOSE`
pasif; `BLOCK`, `PRICING_FAILURE`, `PRICING_REQUIRED`, `PRODUCT_TO_BE_COMPLETE`,
`DELETED_*` reddedilmiş; süren incelemeler ve tanınmayan değerler bekler.

## Siparişler

| İşlem | menu_code |
|---|---|
| `bg.order.list.v2.get` | `fedc6e0e3eed44c9b479842507bcd938` |
| `bg.order.detail.v2.get` | `664513366d1e4801898885a8d729bddb` |
| `bg.order.amount.query` | `4592ac61eebf48019b4f552ba8bd2aed` |
| `bg.aftersales.parentaftersales.list.get` | işlem adıyla aynı sayfa |
| `temu.aftersales.parentaftersales.detail.get` | işlem adıyla aynı sayfa |
| `bg.logistics.shipment.v2.confirm` | `1e446d01a800438aadade85ffe179c71` |
| `bg.logistics.companies.get` | `9b931b5ca8e44aad9a0b93cf37288d81` |
| `bg.logistics.warehouse.list.get` | `954425969eaf45d4baabb2076a158a4d` |

- Güncellenme zamanına göre yoklanır. Her tur en az iki saat geriye bakar.
- `1 PENDING` alınmaz: adet ve iptal değişebilir. Kesinleşince yeniden görülür.
- `fulfillByCooperativeWarehouse` satırları alınmaz: mal Temu'nun anlaşmalı
  deposundan çıkar, satıcının stoğundan düşmez.
- Kalem `orderSn`. İptal adedi `canceledQuantityBeforeShipment`; sipariş ya da
  satır iptalse tamamı. Kimlik kümülatif adedi taşır
  (`{PO}:cancel:{orderSn}:{adet}`), stoğa yalnız artış eklenir.
- Kısmi iptalin siparişin güncellenme zamanını değiştirdiği DOĞRULANMADI.
- Tutar en küçük para birimindedir. Hazır değilse (140020008) sipariş 30 dakika
  ertelenir, sonra tutarsız alınır ve günlüğe yazılır.
- Romanya'da tutar mutabakat para biriminde döner; siparişe yanıttaki para
  birimi yazılır.
- İade: yalnız `afterSalesType` 2 ve durum 3 (paket satıcıya ulaştı). Para
  iadesi stok hareketi üretmez. Durum 3 iki yoklama arasında geçilirse iade
  stoğa EKLENMEZ; satıcı elle düzeltir.
- Alıcı ve adres ayrı uçtadır, çağrılmaz.

### Kargo

Siparişin bütün açık kalemleri tek pakettir (`sendType` 0). Firma adı ya da
numarası Temu listesiyle birebir eşleşmeli. Çıkış deposu varsayılan depodur; tek
depo varsa o. Kısmen kargolanmış sipariş bu uçtan tamamlanmaz.

## Gerçek hesapla doğrulanacaklar

1. İmza (iç içe nesneli istek: stok).
2. Sağlık: `apiScopeList` içindeki adların biçimi.
3. `price` alanının taban fiyat olduğu; fiyat isteğinin ne zaman geçerli olduğu.
4. Kısmi iptalin `updateTime`'ı değiştirdiği.
5. V3 ile açılan ürünün durum geçişleri ve `externalSkuId`'nin `outSkuSn`
   olarak döndüğü.
6. Kargo bildirimi ve firma adları.
