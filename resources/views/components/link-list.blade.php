{{-- リンクを縦に並べる。links は、行き先と文 --}}
@props(['links'])
<ul class="flex flex-col gap-3">
    @foreach ($links as $href => $text)
        <li><x-link :href="$href">{{ $text }}</x-link></li>
    @endforeach
</ul>
