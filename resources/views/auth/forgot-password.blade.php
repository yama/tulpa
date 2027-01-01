{{-- 再設定リンクをメールで頼む画面（ExecPlan 026 U3。access-control-and-roles.md「6.9」）。フォームの autocomplete="off" は、送った後に「戻る」で開いたときに、メールアドレスを欄に戻さないため --}}
<x-layouts::guest :title="'パスワードを忘れたとき - '.config('app.name')" heading="パスワードを忘れたとき">
    <p>ログインに使うメールアドレスを送ってください。パスワードを決め直すリンクを、メールで送ります。</p>
    <form method="POST" action="{{ route('password.email') }}" autocomplete="off" novalidate>
        @csrf
        <x-stack>
            <x-input name="email" label="メールアドレス" type="email" required autocomplete="username" />
            <x-button>リンクを送る</x-button>
        </x-stack>
    </form>
    <p><x-link :href="route('login')">ログイン画面へ戻る</x-link></p>
</x-layouts::guest>
