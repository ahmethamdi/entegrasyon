{{--
    Kanal kartları. Son satır genişliği doldurur: kanal sayısı kaç olursa
    olsun (açık kanallar veritabanından gelir) ızgarada boş delik kalmaz.
    Değişkenler:
      $channels
      $mini  true → yalnız ikon + ad; yoksa neyin yönetildiği de yazar.
             Yazı `works` alanından (sertifikasyon matrisi), elle değil.
      $min   kartın en küçük genişliği (CSS uzunluğu)
      $endLink  [adres, yazı] → sona bağlantı kartı ekler (isteğe bağlı)
      $lang
--}}
@php
    $t = \App\Support\Site\SiteText::picker($lang);
    $mini = $mini ?? false;
    $does = function (array $ch) use ($t): string {
        if ($ch['does'] ?? null) {
            return $ch['does'];
        }
        $w = $ch['works'] ?? [];
        $parts = array_keys(array_filter([
            $t('stok', 'stock', 'Bestand') => $w['inventory'] ?? false,
            $t('fiyat', 'prices', 'Preise') => $w['price'] ?? false,
            $t('sipariş', 'orders', 'Bestellungen') => $w['order_import'] ?? false,
            $t('ürün yayınlama', 'listings', 'Veröffentlichen') => $w['publishing'] ?? false,
            $t('kargo takip', 'tracking', 'Sendungsnummern') => $w['shipment'] ?? false,
        ]));

        return \Illuminate\Support\Str::ucfirst(implode(', ', $parts));
    };
@endphp
<ul class="fk-cards {{ $mini ? 'fk-cards--mini' : '' }}" @if ($min ?? null) style="--fk-min: {{ $min }}" @endif>
    @foreach ($channels as $ch)
        <li>
            <a href="{{ $ch['url'] ?? $u('channel', $ch['code']) }}" class="fk-card">
                @include('site.partials.channel-icon', ['ch' => $ch, 'size' => $mini ? 'md' : 'lg'])
                <span class="min-w-0">
                    <span class="fk-card__name">{{ $ch['name'] }}</span>
                    @if (! $mini && $does($ch) !== '')
                        <span class="fk-card__does">{{ $does($ch) }}</span>
                    @endif
                </span>
            </a>
        </li>
    @endforeach
    @if ($endLink ?? null)
        <li><a href="{{ $endLink[0] }}" class="fk-card fk-text-trust justify-center font-semibold">{{ $endLink[1] }}</a></li>
    @endif
</ul>
