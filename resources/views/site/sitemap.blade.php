{!! '<'.'?xml version="1.0" encoding="UTF-8"?'.'>' !!}
{{--
    Site haritası — SiteController::sitemap `$urls` verir:
    [['loc' => …, 'lastmod' => Carbon|null, 'alternates' => ['tr' => …]]].
    XML bildirimi parçalanarak basılır ('<'.'?xml'): Blade, içinde PHP
    açılış etiketi geçen satırı derlemeden olduğu gibi bırakıyor ve PHP
    onu kısa etiket sanıp sözdizimi hatası veriyor (ölçüldü: 500). Bildirim DOSYANIN İLK SATIRINDA:
    önünde tek bir boş satır bile olsa XML geçersiz olur (bu yorum
    bloğu bile bildirimin önüne konamaz).
--}}
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">
@foreach ($urls as $url)
    <url>
        <loc>{{ $url['loc'] }}</loc>
@if (count($url['alternates'] ?? []) > 1)
@foreach ($url['alternates'] as $code => $href)
        <xhtml:link rel="alternate" hreflang="{{ $code }}" href="{{ $href }}"/>
@endforeach
        <xhtml:link rel="alternate" hreflang="x-default" href="{{ $url['alternates']['tr'] ?? $url['alternates']['en'] }}"/>
@endif
@if (! empty($url['lastmod']))
        <lastmod>{{ $url['lastmod'] instanceof \DateTimeInterface ? $url['lastmod']->format('Y-m-d') : \Illuminate\Support\Carbon::parse($url['lastmod'])->format('Y-m-d') }}</lastmod>
@endif
    </url>
@endforeach
</urlset>
