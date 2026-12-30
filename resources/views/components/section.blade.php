{{-- 画面の中の1つのまとまり。見出し（h2）と中身を持つ。同じ画面のリンクから移る先にするときは id を渡す --}}
@props(['heading'])
<section {{ $attributes->class('flex flex-col gap-4') }}>
    <h2 class="text-xl font-semibold">{{ $heading }}</h2>
    {{ $slot }}
</section>
