{{--
    ロールの範囲外の画面を開いたときの画面（ExecPlan 007 U2。access-control-and-roles.md「6.4」）。
    例外の文言は出さない。/ は自分のロールの入口へ送る。別のロールでログインし直せるよう、ログアウトのボタンを置く（U3）
--}}
<x-layouts::app title="このページは開けません">
    <main class="flex min-h-screen flex-col items-center justify-center gap-4 p-6">
        <h1 class="text-2xl font-semibold">このページは開けません</h1>
        <p>このページを開く権限がありません。</p>
        <a href="{{ url('/') }}" class="link link-primary">自分のダッシュボードへ戻る</a>
        <x-logout-button />
    </main>
</x-layouts::app>
