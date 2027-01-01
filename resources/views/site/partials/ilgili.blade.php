{{--
    İlgili sayfalar: düz bağlantı listesi (`App\Support\Site\Related`).
    $links = [['label' => …, 'url' => …], …]; boşsa hiçbir şey basılmaz.
--}}
@if (($links ?? []) !== [])
    <ul class="{{ $class ?? 'mt-6 flex flex-wrap gap-x-8 gap-y-3' }}">
        @foreach ($links as $link)
            <li><a href="{{ $link['url'] }}" class="{{ $bag ?? 'mavi-bag' }}">{{ $link['label'] }}</a></li>
        @endforeach
    </ul>
@endif
