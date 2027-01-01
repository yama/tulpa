{{-- ログインと 403 のレイアウト（ほかのエラーの画面は、これを使う error）。見出しと中身を1枚のカードに入れ、画面の中央に置く。入力欄の多い画面は wide で幅を広げる。空白の無い長い語は折り返す。
    いちばん上に、デモ中の帯を出す。DB を読まない画面（403・error・再設定リンク）は、demo-banner を false にする（ExecPlan 040） --}}
@props(['title', 'heading', 'wide' => false, 'demoBanner' => true])
<x-layouts::base :title="$title">
    <div class="flex min-h-screen flex-col">
        @if ($demoBanner)
            <x-demo-banner />
        @endif
        <main class="flex flex-1 items-center justify-center p-6">
            <div @class(['w-full break-words', $wide ? 'max-w-xl' : 'max-w-sm'])>
                <x-card>
                    <x-stack>
                        <h1 class="text-2xl font-semibold">{{ $heading }}</h1>
                        {{ $slot }}
                    </x-stack>
                </x-card>
            </div>
        </main>
    </div>
</x-layouts::base>
