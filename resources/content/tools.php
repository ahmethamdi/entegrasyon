<?php

declare(strict_types=1);

/*
 * Hesaplama araçları (/araclar/{ad}, yalnız Türkçe). Okuyan: Support\Site\Landing.
 * Anahtar adres adıdır ve `resources/views/site/tools/{ad}.blade.php` ile eşleşir.
 *
 * ⚠️ Komisyon oranı YAZILMAZ: pazaryeri, kategori ve kampanyaya göre değişir;
 * satıcı kendi panelindeki oranı girer (LandingPagesTest denetler).
 */
return [
    'kar-hesaplama' => [
        'menu' => 'Kâr hesaplama',
        'hint' => 'Satıştan elinde ne kalıyor?',
        'h1' => 'Bu satıştan elinde ne kalıyor?',
        'lead' => 'Satış fiyatından KDV, komisyon, kargo ve maliyet çıkınca kalan tutarı gör. Oranları kendi satıcı panelinden bakıp girersin.',
        'faqs' => [
            ['q' => 'Komisyon oranımı nereden öğrenirim?', 'a' => 'Pazaryerinin satıcı panelindeki komisyon ya da sözleşme sayfasından. Oran kategoriye, bazen markaya ve kampanyaya göre değişir; bu yüzden araç hazır oran önermez.'],
            ['q' => 'Maliyeti neden KDV hariç giriyorum?', 'a' => 'KDV mükellefiysen alışta ödediğin KDV, satışta tahsil ettiğin KDV\'den düşülür ve kâra karışmaz. İndirim hakkın yoksa maliyeti KDV dahil yazman daha doğru sonuç verir.'],
            ['q' => 'Gelir vergisi bu hesabın içinde mi?', 'a' => 'Hayır. Sonuç vergi öncesi kârdır. Gelir ya da kurumlar vergisi, kira ve personel gibi aylık giderler ürün başına hesaba katılmaz; onları mali müşavirinle değerlendir.'],
            ['q' => 'Girdiğim rakamlar bir yere gönderiliyor mu?', 'a' => 'Hayır. Hesap tarayıcında yapılır. Sayfayı kapatınca rakamlar silinir.'],
        ],
    ],
    'satis-fiyati-hesaplama' => [
        'menu' => 'Satış fiyatı hesaplama',
        'hint' => 'Hedef kârı bırakan fiyat',
        'h1' => 'Hedeflediğin kâr için kaça satmalısın?',
        'lead' => 'Komisyon satış fiyatının yüzdesi olduğu için maliyetin üstüne yüzde eklemek yetmez. Araç hesabı tersten yapar ve hedefini tutturan fiyatı bulur.',
        'faqs' => [
            ['q' => 'Neden maliyetin üstüne yüzde ekleyip bırakamıyorum?', 'a' => 'Fiyatı yükselttikçe komisyon ve KDV de artar. Maliyete göre eklediğin yüzdenin bir kısmı bu kesintilere gider ve hedeflediğin kârın altında kalırsın.'],
            ['q' => 'Başabaş fiyatı ne işe yarar?', 'a' => 'Kârın sıfır olduğu fiyattır. Kampanya yaparken inebileceğin en düşük noktayı gösterir; bunun altındaki her satış zarar yazar.'],
            ['q' => 'Araç "bu hedefe ulaşılamaz" diyor, neden?', 'a' => 'Komisyon ile hedef kâr yüzdesinin toplamı, KDV çıktıktan sonra kalan paydan büyük. Fiyatı ne kadar yükseltirsen yükselt kesintiler de büyür. Hedefi düşür ya da tutar olarak gir.'],
            ['q' => 'Her pazaryeri için ayrı fiyat mı hesaplamalıyım?', 'a' => 'Komisyon ve kargo farklıysa evet. Farkı her üründe elle girmek yerine 34Pazar\'da kanala bir fiyat kuralı yazabilirsin.'],
        ],
    ],
    'barkod-kontrol' => [
        'menu' => 'Barkod kontrol',
        'hint' => 'EAN-13 doğru mu, son rakam kaç?',
        'h1' => 'Barkodun son rakamı tutuyor mu?',
        'lead' => 'Kodlarını alt alta yapıştır. Araç uzunluğu ve kontrol rakamını denetler, 12 haneli kodun 13. rakamını bulur.',
        'faqs' => [
            ['q' => 'Geçerli çıkan barkod kayıtlı demek mi?', 'a' => 'Hayır. Araç yalnız kodun biçimini ve kontrol rakamını denetler. Kodun hangi firmaya ait olduğunu GS1 kayıtları gösterir; rastgele üretilen bir kod da bu hesabı geçebilir.'],
            ['q' => 'Excel barkodumu 8,69E+12 yaptı, ne yapmalıyım?', 'a' => 'Hücre sayı biçiminde kalmış. Hücreyi metin biçimine çevirip barkodu yeniden yapıştır. Sayı biçiminde kalan kodun son rakamları ya da başındaki sıfır kaybolabilir.'],
            ['q' => '12 haneli kodum EAN-13 mü, UPC mi?', 'a' => 'UPC-A kodları 12 hanelidir ve Kuzey Amerika\'da yaygındır. Kontrol rakamı yazılmamış bir EAN-13 de 12 hanedir. Araç iki ihtimali de gösterir; ürünün ambalajındaki koda bakarak karar ver.'],
            ['q' => 'Kendi barkodumu uydurabilir miyim?', 'a' => 'Mağaza içi kullanım için olabilir, pazaryerinde olmaz. Uydurma kod başka bir markanın ürünüyle çakışabilir. Kendi markan için barkodu GS1 Türkiye üyeliğiyle alırsın.'],
        ],
    ],
];
