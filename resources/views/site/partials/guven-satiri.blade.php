{{--
    Güven satırı — girişin hemen altında dört DOĞRU olgu. Kaynaklar:
      ücretsiz paket   $plans (fiyatı 0 olan paket yoksa satır değişir)
      aylık ödeme      kullanım koşulları + fiyat sayfası (taahhüt yok)
      resmî API        kanal adaptörleri kanalın kendi API'sini kullanır
      şifreli anahtar  CredentialVault (bkz. security.blade.php kaynakları)
    Adres, saat, telefon burada YAZILMAZ.
--}}
@php
    $t = \App\Support\Site\SiteText::picker($lang ?? 'tr');
    $ucretsizVar = collect($plans ?? [])->contains(fn ($p) => (float) $p['priceMonthly'] === 0.0);
@endphp
<div class="border-b border-line bg-white">
    <ul class="wrap guven-satiri">
        <li>{{ $ucretsizVar ? $t('Ücretsiz paketle başla, kart bilgisi gerekmez', 'Start on the free plan, no card needed') : $t('Ürünlerin ve kanalların senin hesabında kalır', 'Your products and channels stay in your own accounts') }}</li>
        <li>{{ $t('Aylık ödeme, taahhüt yok', 'Monthly billing, no contract') }}</li>
        <li>{{ $t('Kanallara resmî API\'leriyle bağlanır', 'Connects through each channel\'s official API') }}</li>
        <li>{{ $t('Kanal anahtarların şifreli saklanır', 'Your channel keys are stored encrypted') }}</li>
    </ul>
</div>
