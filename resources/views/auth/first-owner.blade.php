{{--
    最初のオーナーを作る画面（ExecPlan 043。access-control-and-roles.md「6.24」）。オーナーがいない間だけ開ける。
    合言葉の値とサーバーの絶対パスは出さない。合言葉は、入力の誤りで戻っても欄に戻らない（bootstrap/app.php）
--}}
<x-layouts::guest :title="'最初のオーナーを作る - '.config('app.name')" heading="最初のオーナーを作る">
    <p>サーバーに、合言葉のファイルがあります。ファイルを開き、書いてある合言葉を写してください。</p>
    <p>ファイルの場所（Tulpa を置いたフォルダから）: {{ \App\Services\FirstOwnerPassphrase::PATH }}</p>
    <p>ファイルは、暗号化された通信（SFTP・FTPS か、https:// で始まる管理画面）で開いてください。</p>
    <x-form-error name="owner" />
    <form method="POST" action="{{ route('first-owner.store') }}" autocomplete="off" novalidate>
        @csrf
        <x-stack>
            <x-input name="passphrase" label="合言葉" type="text" required autocomplete="off" autocapitalize="none" spellcheck="false" />
            <x-input name="name" label="名前" type="text" required autocomplete="name" />
            <x-input name="email" label="メールアドレス（ログインに使います）" type="email" required autocomplete="username" />
            <x-input name="password" :label="'パスワード（'.\App\Providers\AppServiceProvider::PASSWORD_MIN_CHARACTERS.'文字以上）'" type="password" required autocomplete="new-password" />
            <x-input name="password_confirmation" label="パスワード（確認のため、もう一度）" type="password" required autocomplete="new-password" />
            <x-button>オーナーを作る</x-button>
        </x-stack>
    </form>
</x-layouts::guest>
