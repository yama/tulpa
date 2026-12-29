{{-- ログインと 403 のレイアウト（ほかのエラーの画面は、これを使う error）。見出しと中身を1枚のカードに入れ、画面の中央に置く --}}
@props(['title', 'heading'])
<x-layouts::base :title="$title">
    <main class="flex min-h-screen items-center justify-center p-6">
        <div class="w-full max-w-sm">
            <x-card>
                <x-stack>
                    <h1 class="text-2xl font-semibold">{{ $heading }}</h1>
                    {{ $slot }}
                </x-stack>
            </x-card>
        </div>
    </main>
</x-layouts::base>
