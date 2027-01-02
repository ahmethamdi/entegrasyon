# PrestaShop Webservice notları

2 Ocak 2027. Kanal kodu `prestashop`, `is_active = false`.
**Gerçek mağazada hiçbir şey denenmedi.** Aşağıdakiler resmî belgeden ve
yayınlanmış kaynak koddan okundu; testler sahte mağazayla koşar.

## Kaynaklar

- Belge: https://devdocs.prestashop-project.org/9/webservice/ (ayrıca `/8/webservice/`, `/1.7/webservice/`);
  metin deposu: https://github.com/PrestaShop/docs
- Kaynak kod: https://github.com/PrestaShop/PrestaShop, etiketler `1.7.8.9`, `8.2.9`, `9.2.2`
  (`classes/webservice/*`, `classes/Product.php`, `classes/Combination.php`, `classes/stock/StockAvailable.php`,
  `classes/order/*`, `install-dev/data/xml/configuration.xml`)

"Belge" ile "kaynak" ayrımı önemli: kaynaktan okunan davranış belgede
taahhüt edilmez, sürümle değişebilir.

## Bağlantı

| Konu | Bulgu | Dayanak |
|---|---|---|
| Kök | `{mağaza}/api/`; kök isteği anahtarın izin listesini XML döner | belge |
| Kimlik | Basic auth: kullanıcı adı = anahtar, parola boş | belge |
| Okuma | `output_format=JSON`; boş liste `[]` döner (kaynak adı yok) | belge + kaynak |
| Yazma | XML gövde | belge |
| Hata | `{"errors":[{"code","message"}]}`; 401 anahtar, 405/25 yöntem izni yok, 503/22 webservice kapalı | kaynak |
| Sürüm | `PSWS-Version` yanıt başlığı | kaynak |
| Hız sınırı | Belgede yok. Servis satıcının sunucusunda koştuğu için 2 istek/sn | bizim seçimimiz |

PrestaShop 9'un yeni Admin API'si OAuth + CQRS'tir ve yalnız 9'da vardır.
Webservice 1.7, 8 ve 9'da ortak olduğu için o kullanıldı.

## PUT, PATCH

- PUT **tam değiştirmedir**: gönderilmeyen alan boşalır, eksik zorunlu alan
  400 (kod 41), yazılamayan alan 400 (kod 93). `associations` hiç
  gönderilmezse ilişkilere dokunulmaz.
- PATCH 8'den itibaren var, 1.7.8.9'da yok; yalnız verilen alanı yazar.
- Uygulama: 8+ → PATCH. Anahtarda PATCH izni yoksa (405) ya da 1.7 ise
  kayıt okunur, tek alan değişir, tamamı geri yazılır. Okuma başarısızsa
  yazma yok.

## Stok

- `stock_availables` satırı (`id_product`, `id_product_attribute`) çiftiyle
  bulunur; satırın kendi kimliği ürün kimliği değildir.
- Kombinasyonlu üründe `id_product_attribute = 0` satırı **toplamdır**; ona
  yazılmaz.
- 1.7'de `depends_on_stock = 1` ise yazma HTTP 500 + kod 133 ile reddedilir.
  Bu kalem hatası sayılır ve satıcıya sebebi söylenir.
- Kimliğimiz: basit ürün `12`, kombinasyon `12-34` (iki sayaç ayrıdır).

## Fiyat ve KDV

- `products.price` KDV hariçtir; `combinations.price` ürün fiyatına eklenen
  **farktır**.
- KDV oranı ülke, vergi kuralı ve gruba bağlıdır; tek alanda durmaz. Bu
  yüzden mağazaya hesaplatılır: `price[ad][use_tax]`, `use_reduction`,
  `use_ecotax`, `decimals` parametreleriyle sanal alanlar. Oran brüt/net'ten
  çıkarılır, kampanya hariç tutulur, ekotaks ayrılır.
- Oran çıkmazsa (net < 0,20, oran eksi ya da > 100, alan gelmedi) **fiyat
  yazılmaz**, kalem açık hatayla düşer.
- Oran 0 geçerlidir: mağaza vergiyi kapatmışsa ya da ürüne vergi kuralı
  bağlanmamışsa PrestaShop'un gösterdiği fiyat da KDV'sizdir.
- `specific_prices` ne okunur ne yazılır. Üstü çizili fiyat gönderilmez.
- Fiyat yalnız mağazanın varsayılan para birimiyle yazılır.

## Sipariş

- Webhook yok; `date=1&filter[date_upd]=[…]` ile yoklama. Olay kimliği
  `{id}:{current_state}`.
- Tarihler mağazanın saatindedir ve dilim taşımaz. Dilim `PS_TIMEZONE`
  ayarından okunur; okunamazsa tur hata verir. Saat geri alındığında pencere
  bir saat genişler.
- Durum kimlikleri sabit kabul edilmez. `PS_OS_CANCELED`, `PS_OS_ERROR`,
  `PS_OS_REFUND`, `PS_OS_SHIPPING`, `PS_OS_DELIVERED` … ayarlarından çözülür.
  Durum kaydında "iptal" ya da "iade" bayrağı **yoktur**.
- İptal **ve ödeme hatası** stoğu geri ekler (PrestaShop'un kendisi de bu iki
  durumda ekler; kaynak). İade durumu bütün kalemleri geri ekler.
- Satıcının kendi eklediği iptal/iade durumu adından tahmin edilmez; kimliği
  bağlanma formuna yazılmadıysa `updated` sayılır ve stok oynamaz.
- İlk kez iptal/iade hâlinde görülen sipariş alınmaz: stoğu hiç düşülmedi.
- Müşteri, adres ve sipariş notu inbox'a yazılmaz.

## Kargo

Takip numarası `order_carriers.tracking_number`, durum `order_histories`
kaydıyla. `sendemail=1` verilmezse müşteriye e-posta gitmez; **vermiyoruz**.

## Yazılmayanlar

| Yetenek | Neden |
|---|---|
| Ürün açma (`catalog`) | Kategori, vergi kuralı grubu, çok dilli zorunlu alan ve kombinasyon kurulumu satıcı kararı ister; görsel ayrı multipart uçtur. Yanlış vergi grubu yanlış fiyat demektir |
| Kategori eşleştirme, onay | Mağazada zorunlu öznitelik ve onay süreci yok |
| Webhook | Çekirdek webservice olay göndermez |
| Kargo alıcısı okuma | Adres kaydı ayrı izin ve kişisel veri ister; yazılmadı |

## Bilinen sınırlar

- Kısmi iade (`order_slip`) siparişin durumunu değiştirmez, stoğa dönmez.
- İptalden geri alınan siparişin stoğu yeniden düşülmez; aynı duruma ikinci
  dönüş olay kimliği aynı olduğu için elenir.
- Panelde sonradan değiştirilen sipariş kalemleri yansımaz.
- Referansı boş ya da tekrar eden ürün `PRE-U{id}` / `PRE-V{id}` SKU'su alır.
  Süzgeç söz dizimini bozan karakter taşıyan referansın tekrarı yalnız aynı
  sayfa içinde görülür.
- Sepet indirimi olan siparişte satırın neti ve KDV'si yazılmaz (dağılım
  bilinmez).
- Hesap kimliği alan adıdır: aynı alan adının iki alt klasöründeki iki ayrı
  PrestaShop tek hesap sayılır.
- Görsel adresi `img/p/1/2/12.jpg` biçiminde kurulur; 1.7'de
  `PS_LEGACY_IMAGES` açıksa farklıdır.

## Gerçek mağazada denenecekler (açmadan önce)

1. 1.7, 8 ve 9'da sanal fiyat alanları: KDV'li basit ürün, kombinasyon,
   kampanyalı ürün, ekotakslı ürün. Panelde görünen fiyatla karşılaştır.
2. 1.7'de ürün PUT'u: öncesi ve sonrası bütün alanlar aynı mı (çok dilli
   metinler, kategoriler, görseller, SEO alanları).
3. 8+'da PATCH izni açık ve kapalıyken fiyat yazma.
4. Stok: basit ürün ve kombinasyon; toplam satırın kendini güncellediği.
5. Sipariş: yeni → ödendi → kargoda → iptal; ayrıca ödeme hatası, iade ve
   mağazanın özel durumu. Her adımda stok.
6. Yaz/kış saati ve Türkiye dışı saat dilimi olan mağaza.
7. Çok mağazalı kurulum: `id_shop` ile stok, fiyat ve sipariş ayrımı.
8. Kargo: takip numarası, durum kaydı, müşteriye e-posta **gitmediği**.
9. Bazı Apache/CGI kurulumlarında `Authorization` başlığı PHP'ye ulaşmaz;
   sağlık kontrolü 401 verirse ilk bakılacak yer.
10. Anahtar izinleri eksikken bağlanma ekranının eksik izni adıyla söylediği.
