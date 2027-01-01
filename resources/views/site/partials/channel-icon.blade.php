{{--
    Kanalın KARE ikonu, sabit boyutlu kutuda: bütün kartlarda aynı boyut.

    Resmî ikon dosyası yoksa harf ya da çizim YOK: boş, kesik çizgili kutu
    kalır ve kanalın adı yanında düz metin olarak yazar. Kaynaklar
    `public/images/channels/KAYNAKLAR.md`.

    md ve üstü boyutta `icon/buyuk/{kod}.png` varsa o kullanılır: markanın
    küçük ikonu (ör. "hb" 48×48) büyütülünce bulanıklaşıyordu. Zemini dolu
    ikonlar ($full) kutuyu kenarına kadar doldurur, simge olanlar boşluk alır.
    Değişkenler: $ch (code, name, icon), $size ('sm' 28 | 'md' 40 | 'lg' 56 | 'xl' 88)
--}}
@php
    $iconSize = $size ?? 'md';
    $iconSrc = $ch['icon'] ?? null;
    if ($iconSrc && $iconSize !== 'sm' && is_file(public_path("images/channels/icon/buyuk/{$ch['code']}.png"))) {
        $iconSrc = asset("images/channels/icon/buyuk/{$ch['code']}.png");
    }
    $iconFull = in_array($ch['code'] ?? '', ['hepsiburada', 'trendyol', 'n11', 'woocommerce', 'peaksite', 'jtl', 'kaufland'], true);
@endphp
<span class="channel-icon {{ $iconSize === 'md' ? 'size-10' : '' }} fk-ico fk-ico--{{ $iconSize }} {{ $iconFull ? 'fk-ico--full' : '' }} {{ $iconSrc ? '' : 'channel-icon--none' }}" aria-hidden="true">@if ($iconSrc)<img src="{{ $iconSrc }}" alt="" width="128" height="128" class="size-full object-contain" loading="lazy" decoding="async">@endif</span>
