{{-- 画面の本文。見出しと、本文の幅と余白を持つ --}}
@props(['heading'])
<main class="mx-auto flex w-full max-w-5xl flex-col gap-6 p-6">
    <h1 class="text-2xl font-semibold">{{ $heading }}</h1>
    {{ $slot }}
</main>
