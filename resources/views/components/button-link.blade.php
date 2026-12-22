{{-- 画面の主な操作へ進むリンク。見た目は主なボタン（<x-button>）と同じ --}}
@props(['href'])
<a href="{{ $href }}" class="btn btn-primary">{{ $slot }}</a>
