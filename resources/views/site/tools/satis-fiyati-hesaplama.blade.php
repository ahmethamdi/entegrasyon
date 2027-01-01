@extends('site.tools.kabuk')

@section('arac')
    <div class="arac__ic" data-arac="fiyat">
        <div class="arac__alanlar">
            @include('site.tools.gider-alanlari')
            <div class="field"><label for="hedefTur">Kâr hedefin</label><select id="hedefTur" name="hedefTur"><option value="maliyet">Maliyetin yüzdesi</option><option value="satis">KDV hariç satışın yüzdesi</option><option value="tutar">TL olarak tutar</option></select></div>
            <div class="field"><label for="hedef">Hedef (% ya da TL)</label><input id="hedef" name="hedef" inputmode="decimal" autocomplete="off" placeholder="30"></div>
        </div>
        <div class="arac__sonuc" aria-live="polite">
            <p class="arac__etiket">Satış fiyatın (KDV dahil)</p>
            <p class="arac__buyuk" data-sonuc="fiyat">–</p>
            <p class="arac__not" data-sonuc="not">Maliyet, komisyon oranı ve kâr hedefini gir.</p>
            <dl class="arac__dokum">
                <div><dt>,90 ile biten fiyat</dt><dd data-sonuc="yuvarlak">–</dd></div>
                <div><dt>Bu fiyattan kâr</dt><dd data-sonuc="kar">–</dd></div>
                <div><dt>Başabaş fiyatı</dt><dd data-sonuc="basabas">–</dd></div>
            </dl>
        </div>
    </div>
@endsection

@section('aciklama')
    <h2>Fiyat neden tersten hesaplanır?</h2>
    <p>Komisyon ve KDV, henüz bilmediğin satış fiyatının bir yüzdesidir. Bu yüzden önce fiyatın ne kadarının sana kaldığı bulunur, sonra giderler bu orana bölünür.</p>
    <ol>
        <li><strong>Sana kalan pay</strong> = 1 ÷ (1 + KDV oranı) − komisyon oranı (KDV hariç)</li>
        <li><strong>Başabaş fiyatı</strong> = (maliyet + kargo + diğer giderler) ÷ sana kalan pay</li>
        <li><strong>Hedef fiyat</strong> = (maliyet + kargo + diğer giderler + hedef kâr) ÷ sana kalan pay</li>
    </ol>
    <p>Hedefini satışın yüzdesi olarak verdiysen o yüzde, payın içinden düşülür. Sonuç kuruşa yukarı yuvarlanır; aşağı yuvarlansaydı hedefin birkaç kuruş altında kalırdın.</p>
    <h3>Temsilî bir örnek</h3>
    <p>Maliyeti 250 TL, kargosu 50 TL olan bir üründe KDV yüzde 20 olsun ve kesintilerden sonra fiyatın dörtte üçü sana kalsın. Başabaş fiyatı 300 ÷ 0,75 = 400 TL'dir. Satış başına 75 TL kazanmak istiyorsan fiyat 375 ÷ 0,75 = 500 TL olur. Yani 75 TL kâr için fiyat 100 TL artar.</p>
    <h2>Fiyatı koymadan önce</h2>
    <ul>
        <li>Aynı ürünü kendi sitende daha ucuza satıyorsan pazaryerinin fiyat kurallarını sözleşmenden kontrol et.</li>
        <li>Kampanya yapacağın ürünün fiyatını başabaşa değil, kampanya sonrası hedefine göre belirle.</li>
        <li>Kargo bedeli desiye göre değişir. Ürünü kutusuyla ölçmeden ortalama kargo yazma.</li>
    </ul>
    <p>Çıkan farkı bir kez kural olarak yazabilirsin: örneğin bir pazaryerine yüzde 10 ekle ve ,90'a yuvarla. Kural o kanaldaki bütün ürünlere uygulanır. Bkz. <a href="{{ $u('solution', 'fiyat-kurallari') }}">kanal başına fiyat kuralı</a>. Bir fiyatın sana ne bıraktığını görmek için <a href="{{ $u('tool', 'kar-hesaplama') }}">kâr hesaplama aracını</a> kullan.</p>
@endsection
