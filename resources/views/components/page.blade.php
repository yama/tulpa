{{--
    画面の本文。見出しと、本文の幅と余白を持つ。
    直前の操作の結果の通知（App\View\Notice。保存の後の移り先など）があれば、見出しの下に通知表示で出す
--}}
@props(['heading'])
<main class="mx-auto flex w-full max-w-5xl flex-col gap-6 p-6 break-words">
    <h1 class="text-2xl font-semibold">{{ $heading }}</h1>
    @if (($notice = \App\View\Notice::message()) !== null)
        <x-notice>{{ $notice }}</x-notice>
    @endif
    {{ $slot }}
</main>
