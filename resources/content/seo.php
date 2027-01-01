<?php

declare(strict_types=1);

/*
 * Arama sonucunda görünen başlık ve açıklamalar (1 Oca 2027 · SEO turu).
 * Okuyan: App\Support\Site\Seo. Sayfadaki H1 ve sloganlar burada DEĞİL;
 * onlar bilerek geneldir, arama sorgusunu bu metinler ve gövde karşılar.
 *
 * Anahtar: SiteUrl sayfa anahtarı, `solution:{türkçe ad}`, `service:{türkçe ad}`,
 * `legal:{ad}`, `blog`, `help`. Değer: dil => [başlık, açıklama].
 *
 * Kurallar (SeoTest denetler):
 *   - Her sayfanın tek ana sorgusu var, iki sayfa aynı başlığı taşımaz.
 *   - Başlık 34Pazar adını içermiyorsa şablon " · 34Pazar" ekler; ekli hâli
 *     62 karakteri geçmez. Açıklama 110–160 karakter, cümle yarım kalmaz.
 *   - Yalnız ürünün yaptığı iş yazılır. Trendyol ve Hepsiburada dışında
 *     kanal adı yazılmaz (kanal kapanabilir); kanal sayfalarının metni yetenek listesinden kurulur (Seo).
 */
return [
    'home' => [
        'tr' => ['Pazaryeri entegrasyonu ve çok kanallı satış paneli', 'Pazaryeri mağazalarını ve kendi siteni tek panele bağla. Bir kanalda satılan ürünün stoğu diğerlerinde de düşer, siparişlerin tek listede toplanır.'],
        'en' => ['Turkish marketplace integration in one panel', 'Connect your Turkish marketplace stores and your own online shop to one panel. A sale on one channel lowers stock on the others and orders share one list.'],
        'de' => ['Türkische Marktplätze und Shops zentral anbinden', 'Verbinden Sie türkische Marktplätze und Ihren Onlineshop mit einem Panel. Ein Verkauf senkt den Bestand auf allen Kanälen, Bestellungen stehen in einer Liste.'],
    ],
    'features' => [
        'tr' => ['Pazaryeri entegrasyon programı özellikleri', 'Merkezi stok, tek sipariş listesi, kanal başına fiyat kuralı, kampanya, kargo numarası ve toplu ürün aktarımı. Panelin gerçek ekranlarıyla tek tek gör.'],
        'en' => ['Multichannel selling software: features', 'Central stock, one order list, price rules per channel, campaigns, tracking numbers and bulk product import. See each feature on real 34Pazar screens.'],
        'de' => ['Multichannel-Software: Funktionen im Überblick', 'Zentraler Bestand, eine Bestellliste, Preisregeln je Kanal, Aktionen, Sendungsnummern und Produktimport. Jede Funktion mit echten Ansichten aus dem Panel.'],
    ],
    'pricing' => [
        'tr' => ['Pazaryeri entegrasyonu fiyatları: aylık paketler', 'Pazaryeri entegrasyonu paketleri aylık ödenir, yıllık taahhüt yok. Bütün kanallar her pakette açık. Ücretsiz pakete kart bilgisi girmeden başlarsın.'],
        'en' => ['Marketplace integration pricing: monthly plans', 'Marketplace integration plans billed monthly in Turkish lira, with no yearly contract. Every channel is included on every plan. Start free without a card.'],
        'de' => ['Preise für die Marktplatz-Anbindung: Monatstarife', 'Monatstarife für die Marktplatz-Anbindung, abgerechnet in türkischer Lira und ohne Jahresvertrag. Alle Kanäle in jedem Tarif, kostenloser Start ohne Karte.'],
    ],
    'channels' => [
        'tr' => ['Pazaryeri ve e-ticaret sitesi entegrasyonları', 'Hangi pazaryeri ve e-ticaret altyapıları 34Pazar\'a bağlanır? Stok, sipariş, fiyat ve kargoda neler yapılabildiği her kanalın kendi sayfasında yazar.'],
        'en' => ['Integrations for marketplaces and online stores', 'See which marketplaces and online store platforms connect to 34Pazar. Each channel page lists what works there for stock, orders, prices and shipping.'],
        'de' => ['Integrationen für Marktplätze und Onlineshops', 'Diese Marktplätze und Shopsysteme lassen sich mit 34Pazar verbinden. Jede Kanalseite zeigt, was bei Bestand, Bestellungen, Preisen und Versand möglich ist.'],
    ],

    // ─────────────────────────────── özellik sayfaları (solutions.php)
    'solution:stok-senkronu' => [
        'tr' => ['Stok senkronizasyonu ve fazla satış koruması', 'Pazaryeri ve site stoklarını tek sayıdan yönet. Bir kanaldaki satış diğerlerinden de düşer; düzenli kontrol farkları bulur, fazla satış panelde işaretlenir.'],
        'en' => ['Marketplace inventory sync and oversell protection', 'Inventory sync across marketplaces and your store from a single count. A sale lowers stock everywhere, regular checks find drift and oversold items are flagged.'],
        'de' => ['Bestandssynchronisation gegen Überverkäufe', 'Bestandssynchronisation für Marktplätze und Shop aus einer einzigen Zahl. Regelmäßige Prüfungen finden Abweichungen, Überverkäufe werden im Panel markiert.'],
    ],
    'solution:siparis-yonetimi' => [
        'tr' => ['Pazaryeri sipariş yönetimi: tek sipariş listesi', 'Pazaryeri ve site siparişlerini tek listeden yönet. İptal edilen siparişin stoğu geri eklenir, tanınmayan ürün içeren sipariş işaretlenir ve kaybolmaz.'],
        'en' => ['Marketplace order management in one list', 'Manage marketplace and online store orders in one list. Stock from cancelled orders is added back, and orders with unknown products are flagged, never lost.'],
        'de' => ['Auftragsverwaltung für Marktplatz-Bestellungen', 'Verwalten Sie Bestellungen von Marktplätzen und Shops in einer Liste. Stornos werden zurückgebucht, Bestellungen mit unbekannten Produkten bleiben sichtbar.'],
    ],
    'solution:e-fatura' => [
        'tr' => ['Nilvera e-fatura entegrasyonu ve e-arşiv', 'E-ticaret siparişinin faturasını kendi Nilvera hesabından kes. Alıcı mükellefse e-fatura, değilse e-arşiv düzenlenir; fatura sipariş ekranında durur.'],
        'en' => ['e-Fatura and e-Arşiv invoicing with Nilvera', 'Issue Turkish e-invoices for your online orders from your own Nilvera account: e-Fatura for registered buyers and e-Arşiv for everyone else.'],
        'de' => ['Türkische E-Rechnung: e-Fatura mit Nilvera', 'Türkische E-Rechnungen zu Ihren Bestellungen aus dem eigenen Nilvera-Konto: e-Fatura für registrierte Käufer, e-Arşiv für alle anderen, direkt im Panel.'],
    ],
    'solution:fiyat-kurallari' => [
        'tr' => ['Pazaryeri fiyat yönetimi ve zarar koruması', 'Her pazaryeri için yüzde ya da tutar farkı ve yuvarlama tanımla, kampanyayı tarihle başlat. Maliyetin altına düşen fiyat kanala gönderilmez.'],
        'en' => ['Marketplace pricing rules and loss protection', 'Set a percentage or fixed markup and rounding for each marketplace, and schedule campaigns by date. Prices below cost plus your margin are not sent.'],
        'de' => ['Preisregeln für Marktplätze mit Verlustschutz', 'Aufschlag in Prozent oder als Betrag, Rundung und befristete Aktionen je Marktplatz. Preise unter Einkaufspreis plus Mindestmarge werden nicht gesendet.'],
    ],
    'solution:tedarikci-xml' => [
        'tr' => ['Tedarikçi XML entegrasyonu ile stok güncelleme', 'Toptancının XML ürün listesini bağla, yeni ürünleri aç, stok ve fiyatı düzenli güncelle. Her değişikliği önce önizlemede görür, onaylayınca uygularsın.'],
        'en' => ['Supplier XML feed integration for your store', 'Connect your wholesaler\'s XML product feed to create new products and update stock and prices regularly. You preview every change before it is applied.'],
        'de' => ['Lieferanten-XML einbinden: Bestand und Preise', 'Binden Sie die XML-Produktliste Ihres Großhändlers ein. Neue Produkte, Bestände und Preise sehen Sie zuerst in der Vorschau und übernehmen sie dann.'],
    ],
    'solution:excel-toplu-duzenleme' => [
        'tr' => ['Excel ile toplu stok ve fiyat güncelleme', 'Ürün listeni Excel\'e indir, stok ve fiyatları tabloda toplu güncelle, geri yükle. Neyin değişeceğini önce görürsün; arada satılan ürün ezilmez.'],
        'en' => ['Bulk edit stock and prices with Excel', 'Download your product list as an Excel file, edit stock and prices in bulk and upload it back. Review the changes first; rows that sold meanwhile are kept.'],
        'de' => ['Bestand und Preise per Excel gesammelt ändern', 'Produktliste als Excel-Datei herunterladen, Bestand und Preise gesammelt ändern und wieder hochladen. Vor dem Übernehmen sehen Sie jede Änderung.'],
    ],
    'solution:kargo-bildirimi' => [
        'tr' => ['Kargo takip numarasını pazaryerine gönderme', 'Kargo takip numarasını siparişte bir kez gir. Destekleyen kanala numara iletilir ve sipariş kargolandı olur; gönderilemezse nedeni siparişte yazar.'],
        'en' => ['Send tracking numbers to marketplaces', 'Enter the tracking number once on the order. Channels that support it receive the number and mark the order as shipped; if it fails, you see the reason.'],
        'de' => ['Sendungsnummern an Marktplätze übermitteln', 'Tragen Sie die Sendungsnummer einmal in der Bestellung ein. Kanäle mit Unterstützung erhalten sie automatisch, bei Fehlern steht der Grund in der Bestellung.'],
    ],
    'solution:yurtdisi-pazaryerleri' => [
        'tr' => ['Yurtdışı pazaryerlerinde satış ve stok yönetimi', 'Yurtdışı pazaryerlerini Türkiye\'deki kanallarınla aynı stoğa bağla. Siparişler aynı listeye düşer, fiyat kanalın para birimine çevrilerek gönderilir.'],
        'en' => ['Sell on international marketplaces from Turkey', 'Connect international marketplaces to the same stock as your Turkish channels. Orders land in one list and prices are converted to the channel\'s currency.'],
        'de' => ['Internationale Marktplätze anbinden und verkaufen', 'Internationale Marktplätze mit demselben Bestand wie Ihre türkischen Kanäle verbinden. Preise werden in die Währung des Marktplatzes umgerechnet.'],
    ],

    // ─────────────────────────────── iş sorunu sayfaları (problems.php)
    'solution:cok-kanalli-stok-yonetimi' => [
        'tr' => ['Çok kanallı stok yönetimi: tek stok, tüm kanallar', 'Çok kanallı stok yönetimi için her ürüne tek sayı: pazaryerleri ve siten aynı stoğu kullanır. Fazla satılan ürün panelde listenin en üstünde görünür.'],
        'en' => ['Multichannel inventory management: one stock count', 'Multichannel inventory management with a single count per product. Marketplaces and your store share the same stock, and oversold items show first in the panel.'],
        'de' => ['Multichannel-Bestandsverwaltung mit einem Bestand', 'Multichannel-Bestandsverwaltung mit einer Zahl pro Produkt: Marktplätze und Shop nutzen denselben Bestand, überverkaufte Artikel stehen im Panel ganz oben.'],
    ],
    'solution:siparis-ve-kargo-operasyonu' => [
        'tr' => ['Çok kanallı sipariş ve kargo takibi tek ekranda', 'Kargo bekleyen siparişleri bütün kanallar için tek ekranda süz. Takip numarasını bir kez gir, destekleyen kanala kendiliğinden iletilsin.'],
        'en' => ['Multichannel orders and shipping on one screen', 'Filter what is waiting to ship across all your channels on one screen. Enter the tracking number once and it goes to the channels that accept it.'],
        'de' => ['Bestellungen und Versand für alle Marktplätze', 'Offene Sendungen aller Kanäle in einer Ansicht filtern. Die Sendungsnummer tragen Sie einmal ein, sie geht an die Kanäle, die das unterstützen.'],
    ],
    'solution:pazaryerine-acilma' => [
        'tr' => ['E-ticaret sitesinden pazaryerine ürün aktarma', 'Sitendeki ürünleri 34Pazar\'a al, Trendyol ve Hepsiburada\'ya panelden gönder. Ürünü yeniden girmezsin; site ile pazaryeri aynı stoğu kullanır.'],
        'en' => ['Sell on Trendyol and Hepsiburada from your store', 'Import the products of your online store into 34Pazar and send them to Trendyol and Hepsiburada. Your store and the marketplaces share the same stock.'],
        'de' => ['Auf Trendyol und Hepsiburada verkaufen', 'Übernehmen Sie die Produkte Ihres Onlineshops in 34Pazar und senden Sie sie an Trendyol und Hepsiburada. Shop und Marktplätze nutzen denselben Bestand.'],
    ],

    // ─────────────────────────────── hizmetler
    'tools' => [
        'tr' => ['Pazaryeri hesaplama araçları: kâr, fiyat, barkod', 'Pazaryerinde satış yapanlar için ücretsiz araçlar: ürün başına kâr, hedef kâra göre satış fiyatı ve EAN-13 barkod kontrolü. Üyelik gerekmez.'],
    ],
    'tool:kar-hesaplama' => [
        'tr' => ['Pazaryeri kâr hesaplama: komisyon, kargo, KDV', 'Satış fiyatını, komisyon oranını, kargoyu, KDV oranını ve alış maliyetini gir; bir satıştan elinde ne kaldığını ve kâr yüzdeni kalem kalem gör.'],
    ],
    'tool:satis-fiyati-hesaplama' => [
        'tr' => ['Satış fiyatı hesaplama: hedef kâra göre fiyat', 'Ürünün maliyetini ve hedeflediğin kârı gir; komisyon, kargo ve KDV düşüldükten sonra o kârı bırakan satış fiyatını ve başabaş fiyatını öğren.'],
    ],
    'tool:barkod-kontrol' => [
        'tr' => ['Barkod kontrol aracı: EAN-13 doğrulama', 'EAN-13, EAN-8 ve UPC barkodlarını tek tek ya da liste hâlinde doğrula. 12 haneli kodun kontrol rakamını bul, hatalı satırları sebebiyle gör.'],
    ],
    'glossary' => [
        'tr' => ['E-ticaret terimleri sözlüğü: SKU, barkod, buybox', 'SKU nedir, buybox ne demek, mutabakat ne işe yarar? Pazaryerinde satış yaparken karşına çıkan terimlerin kısa ve anlaşılır açıklamaları tek sayfada.'],
    ],
    'services' => [
        'tr' => ['E-ticaret entegrasyon ve Shopify kurulum hizmeti', 'Shopify Partner ajansı 34Devs\'ten 34Pazar kurulumu, Shopify ve WooCommerce mağaza kurulumu, ERP, depo ve tedarikçi entegrasyonu. Fiyat yazılı teklifle.'],
        'en' => ['Marketplace integration and Shopify setup services', 'From Shopify Partner agency 34Devs: 34Pazar setup, Shopify and WooCommerce stores, and ERP, warehouse and supplier integrations. Priced by written quote.'],
        'de' => ['Leistungen: Marktplatz-Anbindung und Shopify-Shops', 'Von der Shopify-Partner-Agentur 34Devs: Einrichtung von 34Pazar, Shops mit Shopify und WooCommerce, Anbindung von ERP, Lager und Lieferanten. Mit Angebot.'],
    ],
    'service:kurulum-ve-veri-tasima' => [
        'tr' => ['Pazaryeri entegratörü değiştirme ve veri taşıma', 'Excel\'den ya da başka bir entegratörden 34Pazar\'a birlikte geçelim. Ürünler, stok kodları ve kanal bağlantıları taşınır, ilk siparişe kadar yanındayız.'],
        'en' => ['Marketplace integration setup and data migration', 'Moving from Excel or another integration tool? We transfer products, SKUs and channel connections to 34Pazar with you and stay until the first order.'],
        'de' => ['Einrichtung und Datenübernahme vom alten System', 'Umstieg von Excel oder einem anderen System: Wir übernehmen Produkte, Artikelnummern und Kanäle mit Ihnen und begleiten Sie bis zur ersten Bestellung.'],
    ],

    // ─────────────────────────────── kurumsal
    'about' => [
        'tr' => ['Hakkımızda: 34Pazar\'ı geliştiren ekip 34Devs', '34Pazar, pazaryerlerinde ve kendi sitesinde satan işletmeler için stok, sipariş ve fiyat panelidir. Shopify Partner ajansı 34Devs geliştirir.'],
        'en' => ['About 34Pazar and the 34Devs team', '34Pazar is the stock, order and pricing panel for businesses selling on marketplaces and in their own store. It is built by Shopify Partner agency 34Devs.'],
        'de' => ['Über uns: Das Team 34Devs hinter 34Pazar', '34Pazar ist das Panel für Bestand, Bestellungen und Preise für Händler mit Marktplätzen und eigenem Shop. Entwickelt von der Shopify-Partner-Agentur 34Devs.'],
    ],
    'contact' => [
        'tr' => ['34Pazar iletişim: görüşme, teklif ve destek', '34Pazar için görüşme planla, hizmet teklifi iste ya da destek al. Formu doldur ya da e-posta at; mesajın doğrudan 34Devs ekibine gelir.'],
        'en' => ['Contact 34Pazar: calls, quotes and support', 'Book a call, ask for a service quote or get support for 34Pazar. Use the form or send an email; your message goes straight to the 34Devs team.'],
        'de' => ['Kontakt zu 34Pazar: Gespräch, Angebot, Support', 'Gespräch vereinbaren, Angebot anfragen oder Support zu 34Pazar erhalten: per Formular oder E-Mail. Ihre Nachricht geht direkt an das Team 34Devs.'],
    ],
    'faq' => [
        'tr' => ['34Pazar hakkında sık sorulan sorular', 'Hangi kanallar bağlanıyor, fazla satış olur mu, her kanala ayrı fiyat verilir mi, abonelik nasıl iptal edilir? 34Pazar hakkında soruların cevapları.'],
        'en' => ['34Pazar FAQ: channels, stock, prices and billing', 'Which channels connect, can overselling still happen, can prices differ per channel and how do you cancel? Answers to common questions about 34Pazar.'],
        'de' => ['Häufige Fragen zu 34Pazar: Kanäle, Bestand, Preise', 'Welche Kanäle lassen sich verbinden, kann es Überverkäufe geben, sind Preise je Kanal möglich und wie kündigen Sie? Antworten auf häufige Fragen.'],
    ],
    'security' => [
        'tr' => ['Güvenlik ve KVKK: satıcı verisi nasıl korunur', 'Sunucu Almanya\'da, yedekler her gece şifreli alınır, kanal anahtarları şifreli saklanır. Firmaların verisi ayrıdır, alıcının kişisel bilgisi tutulmaz.'],
        'en' => ['Security and privacy: how seller data is protected', 'Servers in Germany, encrypted nightly backups and encrypted channel keys. Company data is kept apart and buyers\' personal details are not stored.'],
        'de' => ['Sicherheit und Datenschutz bei 34Pazar', 'Server in Deutschland, jede Nacht ein verschlüsseltes Backup, verschlüsselte Kanalschlüssel. Firmendaten sind getrennt, Käuferdaten speichern wir nicht.'],
    ],

    // ─────────────────────────────── kullanım sayfaları (EN · DE)
    'getting-started' => [
        'en' => ['Getting started: connect your store to 34Pazar', 'Set up 34Pazar step by step: create an account, connect your first store, import your products and turn on stock sync for your channels when you are ready.'],
        'de' => ['Erste Schritte mit 34Pazar: Shop verbinden', '34Pazar Schritt für Schritt einrichten: Konto erstellen, ersten Shop verbinden, Produkte importieren und den Bestandsabgleich für Ihre Kanäle einschalten.'],
    ],
    'docs' => [
        'en' => ['34Pazar documentation: panel, stock sync, channels', 'How 34Pazar works: the screens of the panel, how stock sync treats sales and cancellations, connecting channels, plans, billing and data handling.'],
        'de' => ['34Pazar-Dokumentation: Panel, Bestand, Kanäle', 'So arbeitet 34Pazar: die Bereiche des Panels, der Bestandsabgleich bei Verkauf und Storno, das Verbinden von Kanälen, Tarife, Zahlung und Datenschutz.'],
    ],
    'changelog' => [
        'en' => ['34Pazar changelog: new features and improvements', 'What changed in 34Pazar and when: new channels, panel features and improvements for sellers, listed by date with a short description of each update.'],
        'de' => ['Neuerungen in 34Pazar: Funktionen und Updates', 'Was sich in 34Pazar geändert hat und wann: neue Kanäle, Funktionen im Panel und Verbesserungen für Händler, nach Datum sortiert und kurz beschrieben.'],
    ],

    // ─────────────────────────────── yalnız Türkçe
    'blog' => [
        'tr' => ['Çok kanallı satış blogu: stok, pazaryeri, SKU', 'Birden çok kanalda satanlar için yazılar: fazla satış nasıl önlenir, stok kodu nasıl kurulur, pazaryeri entegrasyonu seçerken nelere bakılır.'],
    ],
    'help' => [
        'tr' => ['Yardım: pazaryeri bağlama rehberleri', 'Mağazanı 34Pazar\'a bağlamak için hangi API bilgileri gerekir ve nereden alınır? Kanal kanal bağlama rehberleri ve adım adım yardım yazıları.'],
    ],

    // ─────────────────────────────── yasal (yalnız arama sonucu metni; hüküm değil)
    'legal:kunye' => [
        'tr' => ['Künye: işletmeci ve iletişim bilgileri', '34Pazar künyesi: sitenin işletmecisi, iletişim bilgileri ve içerikten sorumlu kişi. 34Pazar, Shopify Partner ajansı 34Devs\'in bir ürünüdür.'],
    ],
    'legal:impressum' => [
        'de' => ['Impressum: Anbieter und Kontakt', 'Impressum von 34Pazar: Angaben zum Anbieter nach § 5 DDG, Kontakt und die für den Inhalt verantwortliche Person. 34Pazar ist ein Produkt von 34Devs.'],
    ],
    'legal:gizlilik' => [
        'tr' => ['Gizlilik politikası ve KVKK aydınlatma metni', '34Pazar gizlilik politikası ve KVKK aydınlatma metni: hangi kişisel verileri, hangi amaçla ve hukuki sebeple işliyoruz, kimlere aktarıyoruz ve haklarınız.'],
    ],
    'legal:cerez' => [
        'tr' => ['Çerez politikası: hangi çerezler kullanılıyor', '34Pazar yalnızca oturum ve güvenlik için zorunlu çerezler kullanır; analitik veya reklam çerezi yoktur. Kullanılan çerezler, amaçları ve süreleri.'],
    ],
    'legal:kullanim-kosullari' => [
        'tr' => ['Kullanım koşulları: hesap, planlar ve iptal', '34Pazar kullanım koşulları: hizmetin kapsamı, hesap, satıcının sorumlulukları, planlar ve ücretler, iptal, sorumluluğun sınırları ve uygulanacak hukuk.'],
    ],
    'legal:mesafeli-satis' => [
        'tr' => ['Mesafeli hizmet sözleşmesi ve cayma hakkı', '34Pazar ücretli abonelikleri için mesafeli hizmet sözleşmesi: taraflar, hizmetin konusu, ücret ve ödeme, ifa, cayma hakkı ve uyuşmazlık çözümü.'],
    ],
    'legal:privacy' => [
        'en' => ['Privacy Policy: how we process personal data', '34Pazar privacy policy in English: which personal data we process, why, on what legal basis, who we share it with and which rights you have.'],
    ],
];
