# Geliver API notları (kargo toplayıcısı)

Kaynak: https://docs.geliver.io (2 Ocak 2027'de okundu; OpenAPI şeması yok). Kod: `app/Domain/Shipping/Providers/Geliver/`.

**Durum: gerçek hesapla ve test gönderisiyle HİÇ denenmedi.** Testler belgedeki örnek yanıtlarla sahte HTTP. Yeni bağlantıya kapalı; pilot: `CARRIERS_UNVERIFIED_ENABLED=geliver`.

| İş | İstek |
|---|---|
| Anahtar doğrulama | `GET /organizations/me` → `organizationID`, `defaultSenderAddressID` |
| Etiket satın alma | `POST /transactions` (`providerServiceCode` + `shipment`) → `data.shipment.{id,labelURL,statusCode}` |
| Arama | `GET /shipments?orderNumber=` |
| Durum | `GET /shipments/{id}` → `trackingNumber`, `trackingUrl`, `trackingStatus` |
| İptal | `DELETE /shipments/{id}` |

Taban adres `https://api.geliver.io/api/v1`, başlık `Authorization: Bearer <anahtar>`. Zarf: `result: true|false`; hata kodu `code` ya da `errorCode` (sayfalar tutarsız, ikisi de okunur).

## Kararlar

- **Çift etiket koruması.** Belgede idempotency anahtarı yok ve `POST /transactions` bakiyeden para düşer. `order.orderNumber` alanına bizim `cargo_key` yazılır, satın almadan önce onunla aranır. Arama bizim olmayan satır döndürürse süzgeç çalışmıyor sayılır ve etiket ALINMAZ. Satıcının sipariş numarası ürün satırında (`Sipariş 1047`) durur.
- **Yarım taslak** (`CREATED`, `GOT_OFFERS`; ör. bakiye yetmedi) yeniden denemede önce iptal edilir, sonra yenisi açılır.
- **Test gönderisi kargoda ilerletilmez.** Geliver test gönderisini her sorguda "teslim edildi"ye taşır; takip numarası da sahtedir. İkisi de kanala gitmez.
- **Kanala taşıyan firma bildirilir** (`carrier_shipments.carrier_name`), "Geliver" değil.
- **Kapıda ödeme yok.** İstek tahsilat tutarı taşımıyor; `PTT_KAPIDA_ODEME` seçilemez.
- **Webhook yok.** Durum mevcut `shipping:track` yoklamasıyla gelir (25 dk).
- API anahtarı etiket indirirken yalnız `geliver.io` alan adına gönderilir.

## Doğrulanacaklar (gerçek hesapla)

1. `orderNumber` süzgeci tam eşleşiyor mu, yeni gönderi listede ne kadar sonra görünüyor?
2. `GET /shipments/{id}` yanıtında `labelURL` var mı? Yoksa `https://api.geliver.io/labels/{id}.pdf` biçimi kullanılıyor.
3. İptal koşulları ve zaten iptal edilmiş gönderinin yanıtı (belgede yok).
4. İş hatalarının HTTP kodu (belgede yok). Geçersiz anahtar gerçek sunucuda ölçüldü (2 Ocak 2027): HTTP 401, `code: E1055`, `message` Türkçe, `additionalMessage` İngilizce.
5. `recipientAddress.email` tabloda zorunlu, örnekte yok; kanal e-posta vermezse gönderilmiyor.
6. Hız sınırı (belgede yok).
