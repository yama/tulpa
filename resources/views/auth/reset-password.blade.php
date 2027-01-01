{{--
    再設定リンクの画面（ExecPlan 026 U1。access-control-and-roles.md「6.9」）。使えるリンクかによらず同じ画面を出す。
    氏名とメールアドレスは出さず、メールアドレスは本人に入れてもらう。DB を読まないので、デモ中の帯も出さない（ExecPlan 040）
--}}
<x-layouts::guest :title="'パスワードの再設定 - '.config('app.name')" heading="パスワードの再設定" :demo-banner="false">
    <p>ログインに使うメールアドレスと、新しいパスワードを入力してください。決め直すと、ほかの端末のログインはすべて切れます。</p>
    <x-form-error :name="\App\Http\Controllers\Auth\PasswordResetController::LINK_ERROR" />
    <form method="POST" action="{{ route('password.update', $token) }}" novalidate>
        @csrf
        <x-stack>
            <x-input name="email" label="メールアドレス" type="email" required autocomplete="username" />
            <x-input name="password" :label="'新しいパスワード（'.\App\Providers\AppServiceProvider::PASSWORD_MIN_CHARACTERS.'文字以上）'" type="password" required autocomplete="new-password" />
            <x-input name="password_confirmation" label="新しいパスワード（確認のため、もう一度）" type="password" required autocomplete="new-password" />
            <x-button>パスワードを決め直す</x-button>
        </x-stack>
    </form>
</x-layouts::guest>
