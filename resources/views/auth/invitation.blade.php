{{--
    登録リンクの画面（ExecPlan 023 U1。access-control-and-roles.md「6.7」）。招待された本人が、氏名を確かめ、パスワードを決めて登録する。
    メールアドレスは直せず、送りもしない。title に氏名とメールアドレスを入れない（ブラウザの履歴に残るため）
--}}
<x-layouts::guest :title="'登録 - '.config('app.name')" :heading="config('app.name').'への登録'">
    <p>氏名を確かめて、ログインに使うパスワードを決めてください。</p>
    <form method="POST" action="{{ route('invitations.store', $token) }}" novalidate>
        @csrf
        <x-stack>
            <x-input name="name" label="氏名" type="text" :value="$invitation->name" required autocomplete="name" />
            <x-readonly-input label="メールアドレス（ログインに使います。直せません）" type="email" :value="$invitation->email" autocomplete="username" />
            <x-input name="password" :label="'パスワード（'.\App\Providers\AppServiceProvider::PASSWORD_MIN_CHARACTERS.'文字以上）'" type="password" required autocomplete="new-password" />
            <x-input name="password_confirmation" label="パスワード（確認のため、もう一度）" type="password" required autocomplete="new-password" />
            <x-button>登録する</x-button>
        </x-stack>
    </form>
    <p>メールアドレスが違うときは、登録せずに、このリンクを送った、エージェント側の人に連絡してください。</p>
</x-layouts::guest>
