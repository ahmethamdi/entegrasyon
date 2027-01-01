@extends('site.tools.kabuk')

@section('arac')
    <div class="arac__ic" data-arac="kar">
        <div class="arac__alanlar">
            <div class="field"><label for="satis">Satış fiyatı (KDV dahil, TL)</label><input id="satis" name="satis" inputmode="decimal" autocomplete="off" placeholder="600"></div>
            @include('site.tools.gider-alanlari')
        </div>
        <div class="arac__sonuc" aria-live="polite">
            <p class="arac__etiket">Satış başına kâr</p>
            <p class="arac__buyuk" data-sonuc="kar">–</p>
            <p class="arac__not" data-sonuc="not">Satış fiyatı, maliyet ve komisyon oranını gir.</p>
            <dl class="arac__dokum">
                <div><dt>KDV hariç satış</dt><dd data-sonuc="net">–</dd></div>
                <div><dt>Komisyon</dt><dd data-sonuc="komisyon">–</dd></div>
                <div><dt>Maliyet, kargo ve diğer</dt><dd data-sonuc="gider">–</dd></div>
                <div><dt>KDV hariç satışa göre kâr</dt><dd data-sonuc="marj">–</dd></div>
                <div><dt>Maliyete göre kâr</dt><dd data-sonuc="getiri">–</dd></div>
            </dl>
        </div>
    </div>
@endsection

@section('aciklama')
    <h2>Kâr nasıl hesaplanır?</h2>
    <p>Bütün kalemler aynı zeminde toplanmalı. Satış fiyatı KDV dahil, maliyet KDV hariçse aradaki fark kâr gibi görünür ve seni yanıltır. Araç önce her şeyi KDV hariç hâle getirir.</p>
    <ol>
        <li><strong>KDV hariç satış</strong> = satış fiyatı ÷ (1 + KDV oranı)</li>
        <li><strong>Komisyon</strong> = satış fiyatı × komisyon oranı. Oranın içinde KDV varsa sonuç, komisyon faturasının KDV oranına göre KDV hariç tutara çevrilir.</li>
        <li><strong>Kâr</strong> = KDV hariç satış − komisyon − maliyet − kargo − diğer giderler</li>
    </ol>
    <h3>Temsilî bir örnek</h3>
    <p>600 TL'ye sattığın ürünün KDV oranı yüzde 20 olsun. KDV hariç satış 500 TL eder. Alış maliyeti 250 TL, KDV hariç komisyon kesintisi 90 TL, kargo 60 TL ise geriye 100 TL kalır. KDV hariç satışa göre kâr yüzde 20, maliyete göre yüzde 40'tır. İki yüzde aynı satışı anlatır, bu yüzden konuşurken hangisini kastettiğini söyle.</p>
    <h2>Hesabı bozan kalemler</h2>
    <ul>
        <li><strong>İade edilen sipariş.</strong> Gidiş ve dönüş kargosu sana yazılıyorsa iade oranını kargo giderine pay olarak ekle. On siparişten biri dönüyorsa bir dönüş kargosunun onda birini her satışa yüklersin.</li>
        <li><strong>Sabit hizmet bedelleri.</strong> Pazaryerinin sipariş başına aldığı tutarlar varsa "diğer" alanına yaz. Hangilerinin sana uygulandığı satıcı sözleşmende yazar.</li>
        <li><strong>Kampanya katılımı.</strong> İndirimin senin karşıladığın kısmını satış fiyatından düşüp hesabı yeniden yap.</li>
    </ul>
    <p>Zararına satışı her üründe elle kontrol etmek istemiyorsan 34Pazar'a alış maliyetini girip en düşük kâr yüzdesi belirleyebilirsin. Tabanın altındaki fiyat kanala gönderilmez. Ayrıntısı <a href="{{ $u('solution', 'fiyat-kurallari') }}">fiyat kuralları ve zarar koruması</a> sayfasında.</p>
@endsection
