# IdeaSoft — API notları (2 Ocak 2027)

Kod: `app/Domain/Channels/Adapters/Ideasoft/`, `app/Http/Controllers/IdeasoftOAuthController.php`.
Kanal **kapalı** tohumlanır (`is_active = false`): yalnız belgedeki biçimlerle sahte HTTP üzerinde
denendi, gerçek mağazada denenmedi. Açma kararı kullanıcınındır.

## 1. Kaynaklar

`apidoc.ideasoft.dev` artık `ideasoft.dev`'e yönleniyor. Hepsi 2 Ocak 2027'de okundu.

| Konu | Adres |
|---|---|
| Kimlik doğrulama (OAuth 2) | https://ideasoft.dev/tr/getting-started/authentication |
| İstek biçimi, sayfalama | https://ideasoft.dev/tr/getting-started/making-requests |
| Hatalar, yeniden deneme | https://ideasoft.dev/tr/getting-started/errors |
| SSS | https://ideasoft.dev/tr/getting-started/faq |
| Webhook | https://ideasoft.dev/tr/webhooks/overview · /security · /managing · /delivery |
| App Store başvurusu | https://ideasoft.dev/tr/app-store/getting-started · /installation · /publishing |
| Uç noktalar | https://ideasoft.dev/tr/admin-api |
| OpenAPI şeması (v3.2.0) | https://ideasoft.dev/tr/admin.openapi.json |

## 2. Bağlantı

Satıcı kendi mağazasında API kaydı açar; 34Pazar'ın IdeaSoft'a başvurması gerekmez.

1. IdeaSoft paneli → **Entegrasyonlar → API → Ekle**.
2. Redirect URL: `https://<34pazar>/channels/ideasoft/callback` (bağlantı ekranı tam adresi gösterir).
3. İzinler: ürün okuma + güncelleme, sipariş okuma + güncelleme, kargo firması okuma.
4. Çıkan Client ID ve Client Secret 34Pazar'a girilir, IdeaSoft onay ekranında izin verilir.

| Adım | İstek |
|---|---|
| Onay | `GET https://{magaza}/panel/auth?client_id&response_type=code&state&redirect_uri` |
| Dönüş | `?code&state` ya da `?error&error_description`; kod **30 saniye** geçerli |
| Anahtar | `POST https://{magaza}/oauth/v2/token`, form gövdesi, istemci çifti gövdede |
| Yenileme | aynı uç, `grant_type=refresh_token`. Erişim 24 saat; yenileme anahtarı **tek kullanımlık**, 2 ay |

Çok mağazalı, tek tıkla kurulan uygulama için App Store ortaklığı gerekir (appstore@ideasoft.com.tr).
Bu sürüm onu kullanmaz.

## 3. Uç noktalar

Kök: `https://{magaza}/admin-api`, `Authorization: Bearer`.

| İş | Uç | Not |
|---|---|---|
| Sağlık | `GET products?limit=1`, `GET orders?limit=1` | Ürün ve sipariş izni birlikte denenir |
| İçe aktarma | `GET products?sort=id&sinceId&limit=100` | Varyant ayrı üründür (`parent`); `hasOption=1` ana ürün atlanır |
| Stok | `PUT products/{id}` `{id, stockAmount}` | Toplu uç yok |
| Fiyat | `GET products/{id}` → `PUT products/{id}` `{id, price1, discount: 0}` | KDV üründen okunur (`tax`, `taxIncluded`) |
| Mutabakat | `GET products?ids=1,2` | |
| Sipariş | `GET orders?startUpdatedAt=YYYY-MM-DD&sort=id&page&limit=100` | Süzgeç **yalnız gün** alır |
| Kargo | `GET orders/{id}` → `PUT orders/{id}` `{id, shippingTrackingCode, status: fulfilled}` | Firma alanları salt okunur |
| Kargo firmaları | `GET shipping_companies?status=active` | |

Hatalar: 400 doğrulama (`errorMessage`), 401, 403, 404, 429 (sayı belgede **yok**), 5xx.
401 iki anlama gelir: `error` taşıyan gövde geçersiz anahtar, `errorMessage` taşıyan gövde eksik izin.
İkincisi `VALIDATION` sayılır; kimlik hatası sayılsaydı devre kesici bütün akışı durdururdu.

## 4. Sipariş kararları

- Yoklama seçildi. Webhook (`X-Ideashop-Hmac-Sha256`) yalnız değişen alanları taşır, olay kimliği
  yoktur ve yalnız 5xx'te üç kez denenir. İmza doğrulaması yine de yazıldı.
- Bağlantıdan önce verilmiş sipariş alınmaz: satışı açılış stoğuna zaten yansımıştır.
- `paymentStatus=in_transaction` ve onay bekleyen sipariş, ödemesi başarısız sipariş alınmaz.
- İptal yalnız daha önce alınmış siparişte stoğu geri ekler.
- `refunded` stok eklemez: para iadesi malın döndüğünü söylemez.
- Ad, adres, telefon, IP gelen kutusuna yazılmaz.

## 5. DOĞRULANMADI

| Konu | Koddaki karar |
|---|---|
| `PUT` kısmi mi (gönderilmeyen alan korunur mu) | Yalnız değişen alanlar gider. Yanıtta stok kodu boşalmışsa gönderim hatayla durur |
| `status: fulfilled` "kargoya verildi" mi | Öyle sayıldı (`being_prepared` ve `delivered` ayrı) |
| `orderItems[].productPrice` KDV dahil mi | Olduğu gibi alınır; yalnız satır tutarını etkiler, stoğu etkilemez |
| `discountType` 0/1 anlamı (yüzde mi tutar mı) | İndirim gönderilmez, fiyat yazarken 0'lanır; üstü çizili fiyat desteklenmez |
| İstek sınırı | Belgede sayı yok; 2 istek/sn ile başlanır |
| Siparişin `source` alanının pazaryeri değerleri | Süzülmez. Mağazasına pazaryeri siparişi aktaran satıcıda **aynı satış iki kanaldan** gelebilir; gerçek mağazada bakılmalı |
| Tarihlerin saat dilimi | Ofset yoksa Türkiye saati sayılır |
| `waiting_for_payment` (havale) stok düşürmeli mi | Düşürür; ödeme gelmezse satıcının iptali geri ekler |

## 6. İade

`GET order_refund_requests` vardır ama onay, malın depoya döndüğünü söylemez. Otomatik stok eklemek
olmayan malı satışa açardı; `SupportsReturns` uygulanmadı.

## 7. Yazılmayanlar

- **Ürün açma (`SupportsCatalog`)**: `POST products` var, zorunlu alan listesi belgede yok (şema yalnız
  `id` der). Ürün KDV oranı ister, 34Pazar'da KDV oranı yoktur; tahmini oran yanlış fatura üretir.
- **İade** (§6), **fatura**, **müşteri mesajları**.

## 8. Gerçek mağazada bakılacaklar

1. Bağlan; yenileme anahtarı 24 saat sonra çalışıyor mu.
2. Tek üründe stok gönder; ad, fiyat, SEO ve görseller yerinde mi (§5, ilk satır). **İlk iş budur.**
3. KDV hariç fiyatlı üründe fiyat gönder; vitrindeki tutar doğru mu.
4. Sipariş ver, öde, iptal et; stok düşüp geri geliyor mu.
5. Takip numarası gönder; durum ve müşteriye giden e-posta doğru mu.
