{{-- ログインと 403 のレイアウト（ほかのエラーの画面は、これを使う error）。見出しと中身を1枚のカードに入れ、画面の中央に置く。入力欄の多い画面は wide で幅を広げる。空白の無い長い語は折り返す --}}
@props(['title', 'heading', 'wide' => false])
<x-layouts::base :title="$title">
    <main class="flex min-h-screen items-center justify-center p-6">
        <div @class(['w-full break-words', $wide ? 'max-w-xl' : 'max-w-sm'])>
            <x-card>
                <x-stack>
                    <h1 class="text-2xl font-semibold">{{ $heading }}</h1>
                    {{ $slot }}
                </x-stack>
            </x-card>
        </div>
    </main>
</x-layouts::base>
