<?php

declare(strict_types=1);

/*
| Çözüm sayfalarının GÖRÜNÜMÜ: zemin rengi, giriş düzeni ve panel kadrajları.
| Metin burada DURMAZ (solutions.php / problems.php). Kadraj adları
| panel-shots.php'den; sayfa düzeni solution.blade.php ve problem.blade.php.
|
| zemin    girişin rengi: mavi · yesil · kirmizi
| duzen    yan = metin solda, ekran sağda taşar · genis = metin üstte, ekran altta
| giris    [masaüstü kadrajı, telefon kadrajı]
| ek       girişte ekranın üstüne binen ikinci kadraj (isteğe bağlı)
| adimlar  "Nasıl çalışır" adımlarının kadrajları, sırayla
*/

return [
    'stok-senkronu' => ['zemin' => 'mavi', 'duzen' => 'genis', 'giris' => ['urunler', 'urunler-tablo'], 'adimlar' => ['ice-aktar', 'siparis', 'kontrol']],
    'siparis-yonetimi' => ['zemin' => 'yesil', 'duzen' => 'yan', 'giris' => ['siparisler', 'siparisler-tablo'], 'adimlar' => ['kanal', 'siparisler-tablo', 'iade']],
    'e-fatura' => ['zemin' => 'mavi', 'duzen' => 'yan', 'giris' => ['siparis-gonderildi', 'fatura-kesildi'], 'ek' => 'fatura-kesildi', 'adimlar' => ['fatura', 'fatura-kes', 'fatura-kesildi']],
    'fiyat-kurallari' => ['zemin' => 'kirmizi', 'duzen' => 'yan', 'giris' => ['zarar', 'zarar'], 'adimlar' => ['fiyat-kurali', 'kampanya', 'ornek-hesap']],
    'tedarikci-xml' => ['zemin' => 'yesil', 'duzen' => 'genis', 'giris' => ['tedarikci-esle', 'tedarikci-esle'], 'adimlar' => ['tedarikci-onizle', 'tedarikci-stok', 'tedarikciler']],
    'excel-toplu-duzenleme' => ['zemin' => 'mavi', 'duzen' => 'genis', 'giris' => ['urunler-tablo', 'urunler-tablo'], 'adimlar' => ['excel', 'excel-duzenle', 'maliyet']],
    'kargo-bildirimi' => ['zemin' => 'kirmizi', 'duzen' => 'yan', 'giris' => ['siparis', 'siparis'], 'adimlar' => ['kargo-formu', 'siparis-gonderildi', 'kargo-gonderi']],
    'yurtdisi-pazaryerleri' => ['zemin' => 'yesil', 'duzen' => 'yan', 'giris' => ['kanal', 'kanal'], 'adimlar' => ['kaufland', 'fiyat-kurali', 'siparisler-tablo']],

    // İş sorununa göre sayfalar (problems.php)
    'cok-kanalli-stok-yonetimi' => ['zemin' => 'yesil', 'giris' => ['urunler', 'urunler-tablo'], 'adimlar' => ['ice-aktar', 'siparis', 'urunler-tablo']],
    'siparis-ve-kargo-operasyonu' => ['zemin' => 'mavi', 'giris' => ['siparisler', 'siparisler-tablo'], 'adimlar' => ['yapman', 'siparis', 'kargo-formu']],
    'pazaryerine-acilma' => ['zemin' => 'kirmizi', 'giris' => ['kanal', 'kanal'], 'adimlar' => ['trendyol-bagla', 'ice-aktar', 'onaylar']],
];
