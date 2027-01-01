{{--
    同じ画面の中のまとまり（<x-section> の id）へ移るリンクの並び。links は、行き先（#id）と文。label は、並びの名前（読み上げに伝わる）。
    見出しにはしない（見出しは、移る先が持つ）
--}}
@props(['label', 'links'])
<nav aria-label="{{ $label }}" class="rounded-box bg-base-200 px-6 py-4">
    <x-link-list :links="$links" />
</nav>
