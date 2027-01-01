---
title: "Hepsiburada entegrasyonu nasıl yapılır? API bilgileriyle adım adım kurulum"
seo_title: "Hepsiburada entegrasyonu nasıl yapılır? Adım adım"
description: "Hepsiburada entegratör yetkisini al, Servis Anahtarı ve Merchant ID ile mağazanı 34Pazar'a bağla. KDV ayarı, ürün gönderme, sipariş ve sık takılınan yerler."
published_at: 2026-12-16
tags: [hepsiburada, hepsiburada api, entegrasyon, pazaryeri]
---

Hepsiburada API entegrasyonu üç bilgiyle kurulur: Servis Anahtarı, Merchant ID ve entegratör kullanıcı adı. Üçünü de Hepsiburada satıcı panelinden alırsın, 34Pazar'da Kanallar ekranına girersin. Bağlantı kaydedilirken Hepsiburada'da denenir.

Alanların tek tek açıklaması [Hepsiburada bağlama rehberinde](/yardim/hepsiburada). Bu yazı kurulumu baştan sona sırayla anlatır ve en çok nerede takıldığını söyler.

## Başlamadan önce gerekenler

- Bir 34Pazar hesabı. Yoksa [kayıt ol](/register).
- Hepsiburada satıcı paneline erişim.
- Ürünlerinde düzenli bir stok kodu. 34Pazar ile Hepsiburada arasındaki eşleşme SKU ile yapılır. Kod düzeni için [SKU rehberine](/blog/stok-kodu-sku-duzeni-cok-kanalli-satis) bak.

## Adım 1: Entegratör yetkilendirme talebi aç

Hepsiburada, API erişimini entegratör yetkilendirmesiyle verir. Satıcı panelinde Yardım Merkezi → Talepler bölümünden API ENTEGRASYON başlığı altındaki "API Entegratör Yetkilendirme İşlemleri" talebini aç.

Hepsiburada yetkiyi önce test ortamında verir. Test bilgileri geldiyse 34Pazar'da Ortam alanına "test" yazarsın. Canlı bilgilerle bağlanırken alanı boş bırak.

## Adım 2: Üç bilgiyi topla

- **Servis Anahtarı:** Satıcı paneli → Bilgilerim → Entegrasyon → Entegratör Bilgileri → Entegratörlerim. Şifreli saklanır ve panelde bir daha gösterilmez.
- **Merchant ID:** Satıcı panelindeki mağaza kimliğin. GUID biçimindedir, yani 8, 4, 4, 4 ve 12 karakterlik beş parça: `00000000-0000-0000-0000-000000000000`. Bu biçimde değilse form kabul etmez.
- **Entegratör kullanıcı adı:** Hepsiburada'nın yetkilendirmede verdiği kullanıcı adı. Her istekte gönderilir. Yalnız harf, rakam, nokta, alt çizgi ve tire içerebilir.

Eski kullanıcı adı ve şifre ile bağlanılmaz. Hepsiburada o çifti kapattı; bağlantı Merchant ID ve Servis Anahtarı ile kurulur.

## Adım 3: 34Pazar'da bağla

1. Panelde Kanallar → Mağaza bağla → Hepsiburada.
2. Servis Anahtarı, Merchant ID ve entegratör kullanıcı adını gir. Test bilgileriyle bağlanıyorsan Ortam alanına "test" yaz.
3. Kaydet. 34Pazar Hepsiburada'dan bir ilan okumayı dener. Deneme geçmezse bağlantı etkin olmaz ve sebebi Kanallar ekranında yazar.

## Adım 4: KDV oranını seç

Kanallar ekranında Hepsiburada kartındaki Ayarlar düğmesine bas ve KDV oranını seç. Seçenekler %0, %1, %10 ve %20. Varsayılan bir değer yok, çünkü KDV senin ürününün vergisidir.

Bu ayar yalnız Hepsiburada'ya yeni ürün açarken gerekir. Seçmezsen stok ve sipariş çalışır, ama yeni ürün gönderimi durur.

## Adım 5: Hepsiburada'daki ürünleri çek

Ürünler → Toplu içe aktarma → Kanaldan çek bölümünde Hepsiburada bağlantını seç ve Ürünleri çek'e bas.

- Hepsiburada'daki satıcı stok kodun (merchantSku) katalogdaki bir SKU ile aynıysa yeni ürün açılmaz, ilan o ürüne bağlanır. Var olan SKU'da stoğa dokunulmaz.
- Katalogda olmayan SKU yeni ürün olarak açılır, açılış stoğu Hepsiburada'daki sayıdır.
- Hepsiburada'nın ilan listesi ürün adı ve görsel taşımaz. 34Pazar bunları katalogdan ayrıca okur. Okuyamazsa ilanı yine alır ve ad yerine SKU yazar.

## Adım 6: Hepsiburada'ya yeni ürün gönder

Hepsiburada'da henüz olmayan ürün için şunlar tamam olmalı:

- **Kategori eşleştirme:** Ürünün iç kategorisi bir Hepsiburada kategorisine eşlenmiş ve kategorinin zorunlu özellikleri doldurulmuş olmalı. Eksikse Kategori eşleştirme ekranından tamamla.
- **Marka, başlık, açıklama:** Üçü de boş olamaz. Hepsiburada her üründe açıklama ister.
- **Barkod:** Her varyantta geçerli bir 13 haneli EAN-13 barkod. SKU barkod yerine kullanılmaz.
- **SKU:** Boşluk ve Türkçe karakter içeremez. Harf, rakam, nokta, alt çizgi, tire ve eğik çizgi kullanabilirsin.
- **Görsel:** En az bir HTTPS görsel.
- **Fiyat:** Sıfırdan büyük olmalı.
- **KDV oranı:** Adım 4'teki ayar.

Sonra Hepsiburada kartındaki "Kanala yazma izinleri" bölümünden Ürün yayını iznini aç ve Ürünler ekranında Kanala gönder'e bas. Göndermeden önce aynı stok kodu Hepsiburada'da aranır. Varsa yeni ürün açılmaz.

## Adım 7: Stok ve fiyat gönderimini aç

Yeni Hepsiburada bağlantısında ürün yayını, fiyat ve stok gönderimi kapalı başlar. Bağlantıyı kurmak Hepsiburada'ya tek bir şey yazmaz. Ürünler eşleştikten sonra aynı bölümden Stok gönderimi ve Fiyat gönderimi'ni aç. Hepsiburada'ya farklı fiyat göndermek istiyorsan kartın Fiyat kuralı ekranını kullan.

## Bağlandıktan sonra ne olur?

- Hepsiburada siparişleri beş dakikada bir yoklanır. Bu bağlantıda Hepsiburada'nın bildirim (webhook) servisi kullanılmaz.
- Paketlediğin siparişler de okunur. İki yoklama arasında paketlenen sipariş kaçmaz, stoğu yine düşer.
- İptal edilen siparişler ve onaylanan iadeler stoğu geri ekler.
- Kargo takip numarasını Hepsiburada'nın kendi panelinde girersin.
- Gönderdiğin ürün önce Hepsiburada onayından geçer. Onay durumu saatte bir kontrol edilir; red sebebi Kanal onayları ekranında yazar.
- Hepsiburada'da onaylanmış ürünün içeriğini (başlık, açıklama gibi) bu sürümde 34Pazar'dan değiştiremezsin. Ürünü satıştan kaldırmak da 34Pazar'dan yapılmaz; ikisini Hepsiburada panelinden yaparsın.
- Nilvera hesabını bağladıysan kestiğin faturanın kalıcı bağlantısı Hepsiburada'ya gider. Ayrıntı [e-fatura sayfasında](/cozumler/e-fatura).

Her işin gerçek bir satıcı hesabında mı yoksa yalnız testte mi doğrulandığı [Hepsiburada entegrasyonu sayfasında](/entegrasyonlar/hepsiburada) satır satır yazar.

## Sık takılınan yerler

- **Bilgiler doğru ama bağlantı kurulmuyor.** En sık sebep entegratör kullanıcı adıdır. Hepsiburada her istekte bu adı bekler; eksik ya da yanlışsa anahtar doğru olsa bile isteği reddeder.
- **Test bilgisiyle canlıya bağlanmaya çalışmak.** Hepsiburada'nın verdiği bilgiler test ortamı içinse Ortam alanına "test" yaz. Boş alan canlı ortam demektir.
- **"Varyantın barkodu geçerli bir EAN-13 değil."** Barkod 13 haneli olmalı ve son hanesi kontrol hanesine uymalı. Rastgele yazılmış 13 rakam reddedilir.
- **"Varyantın SKU'su kanal kurallarına uymuyor."** SKU'da boşluk ya da ç, ğ, ı, ö, ş, ü gibi bir harf vardır. Kodu değiştirirken diğer kanallardaki eşleşmeyi de düşün.
- **"KDV oranı kanalın kabul ettiği değerlerden değil."** Kartın Ayarlar ekranında KDV oranını seçmedin.
- **Fatura Hepsiburada'ya gitmedi: "Sipariş Hepsiburada'da henüz paketlenmedi."** Fatura bağlantısı pakete eklenir. Siparişi Hepsiburada'da paketle, sonra sipariş ekranında tekrar yükle'ye bas.

## Sık sorulanlar

### Hepsiburada API entegrasyonu için yazılımcı gerekir mi?

Hayır. Hepsiburada'dan aldığın üç bilgiyi 34Pazar'ın Kanallar ekranına girersin. API çağrılarını 34Pazar yapar.

### Hepsiburada'daki ürünlerim kopya açılır mı?

Gönderimden önce aynı stok kodu Hepsiburada'da aranır. Hangi durumda olursa olsun kayıt varsa yeni ürün açılmaz.

### Stok hangi kanaldaki sayıya göre tutulur?

34Pazar'daki defterdeki sayıya göre. Hepsiburada'daki stok yalnız katalogda hiç olmayan yeni bir ürün içe aktarılırken açılış stoğu olarak yazılır. Eksiye düşen stok için [fazla satış yazısına](/blog/fazla-satis-overselling-nedir-nasil-onlenir) bak.

### Shopify mağazamı da bağlayabilir miyim?

Evet. Shopify'ı ayrıca bağlarsın, ürünler aynı SKU ile tek katalogda buluşur. Shopify tarafı [Shopify bağlama rehberinde](/yardim/shopify).
