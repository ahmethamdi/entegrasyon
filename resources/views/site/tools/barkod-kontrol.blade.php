@extends('site.tools.kabuk')

@section('arac')
    <div class="arac__ic" data-arac="barkod">
        <div>
            <div class="field"><label for="kodlar">Barkodlar (her satıra bir tane)</label><textarea id="kodlar" name="kodlar" rows="7" spellcheck="false" autocomplete="off" inputmode="numeric" placeholder="5901234123457"></textarea></div>
            <p class="mt-3 text-sm muted">Boşluk ve tire yok sayılır. Bir seferde en çok 1.000 satır denetlenir.</p>
        </div>
        <div class="arac__sonuc" aria-live="polite">
            <p class="arac__etiket">Sonuç</p>
            <p class="arac__buyuk" data-sonuc="ozet">–</p>
            <p class="arac__not" data-sonuc="not">Kodları yapıştırınca sonuç burada görünür.</p>
        </div>
        <div class="arac__liste" hidden>
            <table>
                <thead><tr><th scope="col">Kod</th><th scope="col">Durum</th><th scope="col">Açıklama</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
@endsection

@section('aciklama')
    <h2>EAN-13 kontrol rakamı nasıl bulunur?</h2>
    <p>EAN-13 barkodun son rakamı, önceki 12 rakamdan hesaplanır. Okuyucu ya da pazaryeri kodu aldığında aynı hesabı yapar; son rakam tutmuyorsa kodu hatalı sayar. Örnek kod: <strong>5901234123457</strong>.</p>
    <ol>
        <li>Soldan başlayarak rakamları sırayla 1 ve 3 ile çarp: 5×1, 9×3, 0×1, 1×3, 2×1, 3×3, 4×1, 1×3, 2×1, 3×3, 4×1, 5×3.</li>
        <li>Sonuçları topla: 5 + 27 + 0 + 3 + 2 + 9 + 4 + 3 + 2 + 9 + 4 + 15 = 83.</li>
        <li>Toplamı bir üst onluğa tamamlayan sayıyı bul: 90 − 83 = 7. Kodun son rakamı da 7, yani kod geçerli.</li>
    </ol>
    <h2>Hangi uzunluk ne demek?</h2>
    <ul>
        <li><strong>13 hane:</strong> EAN-13 (GTIN-13). Türkiye'de ve Avrupa'da perakende ürünlerde kullanılan biçim.</li>
        <li><strong>12 hane:</strong> UPC-A ya da kontrol rakamı eksik bir EAN-13. Başına 0 eklenen UPC-A, EAN-13 olarak okunur.</li>
        <li><strong>8 hane:</strong> EAN-8. Küçük ambalajlar için.</li>
        <li><strong>14 hane:</strong> GTIN-14. Koli gibi ticari birimleri tanımlar, tek ürünün barkodu yerine yazılmaz.</li>
    </ul>
    <h2>Pazaryerinde barkod hatası neden çıkar?</h2>
    <p>En sık üç sebep var: Excel'in uzun sayıyı kısaltması, başa ya da sona boşluk kopyalanması ve 12 haneli kodun 13 hane bekleyen alana yazılması. Hepsiburada her varyant için geçerli EAN-13 ister. Trendyol barkod alanında harf de kabul eder; yine de ürünün gerçek barkodu varsa onu yazmak ileride başka kanala açılmanı kolaylaştırır.</p>
    <p>Kendi markan için nasıl barkod alacağını <a href="{{ route('site.blog.show', 'barkod-nasil-alinir-gs1-ean-13') }}">GS1 barkod yazımızda</a> anlattık.</p>
@endsection
