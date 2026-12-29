{{-- 並べて出す文（設定の足りない所など）。items は文の並び。空白の無い長い語（設定のキーなど）は折り返す（狭い画面を横に広げない） --}}
@props(['items'])
<ul class="flex flex-col gap-2 break-words">
    @foreach ($items as $item)
        <li>{{ $item }}</li>
    @endforeach
</ul>
