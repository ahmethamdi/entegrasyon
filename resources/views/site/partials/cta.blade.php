{{--
    Sayfa sonu çağrısı: kapanış cümlesi ve ana düğme.

    1 Oca 2027: ayrı bir bant ÇİZMEZ. Cümleyi alt bilgiye bırakır; alt bilgi
    onu kendi kompozisyonunun başında büyük basar. Böylece çağrı sayfanın
    sonunda iki kez söylenmez. Bu partial'ı içermeyen sayfada (yasal, blog
    listesi) alt bilgi genel cümleyi yazar.

    Değişkenler (isteğe bağlı, sözleşme aynı):
      $ctaTitle  başlık; yoksa genel başlık
      $ctaText   alt cümle
--}}
@if ($ctaTitle ?? null)
    @section('kapanis_baslik', $ctaTitle)
@endif
@if ($ctaText ?? null)
    @section('kapanis_metin', $ctaText)
@endif
