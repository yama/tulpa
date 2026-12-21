{{-- 画面の中の1つのまとまり。見出し（h2）と中身を持つ --}}
@props(['heading'])
<section class="flex flex-col gap-4">
    <h2 class="text-xl font-semibold">{{ $heading }}</h2>
    {{ $slot }}
</section>
