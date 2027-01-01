{{-- Kâr ve fiyat araçlarının ortak alanları. Komisyon oranı BOŞ gelir: satıcı kendi oranını yazar. --}}
<div class="field"><label for="maliyet">Alış maliyeti (KDV hariç, TL)</label><input id="maliyet" name="maliyet" inputmode="decimal" autocomplete="off" placeholder="250"></div>
<div class="field"><label for="kdv">Ürünün KDV oranı</label><select id="kdv" name="kdv"><option value="20">%20</option><option value="10">%10</option><option value="1">%1</option><option value="0">%0</option></select></div>
<div class="field"><label for="komisyon">Komisyon oranı (%)</label><input id="komisyon" name="komisyon" inputmode="decimal" autocomplete="off" aria-describedby="komisyon-not"><p id="komisyon-not" class="text-sm muted">Satıcı panelindeki oranını yaz.</p></div>
<div class="field"><label for="komisyonKdv">Bu oranın KDV'si</label><select id="komisyonKdv" name="komisyonKdv"><option value="dahil">Oranın içinde</option><option value="haric">Orana ayrıca eklenir</option></select></div>
<div class="field"><label for="kargo">Kargo gideri (KDV hariç, TL)</label><input id="kargo" name="kargo" inputmode="decimal" autocomplete="off" placeholder="60"></div>
<div class="field"><label for="diger">Paketleme ve diğer (KDV hariç, TL)</label><input id="diger" name="diger" inputmode="decimal" autocomplete="off" placeholder="0"></div>
<div class="field"><label for="hizmetKdv">Komisyon faturasının KDV oranı (%)</label><input id="hizmetKdv" name="hizmetKdv" inputmode="decimal" autocomplete="off" value="20"></div>
