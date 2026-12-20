{{-- クライアント担当者用ダッシュボードの入口（ExecPlan 007 U2 の仮のもの。見出しとログアウトのボタンだけ。本番の画面は ExecPlan 008 以降） --}}
<x-layouts::app title="クライアント担当者用ダッシュボード">
    <main class="flex min-h-screen flex-col items-center justify-center gap-4 p-6">
        <h1 class="text-2xl font-semibold">クライアント担当者用ダッシュボード</h1>
        <x-logout-button />
    </main>
</x-layouts::app>
