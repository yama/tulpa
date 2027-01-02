{{--
    ログイン画面。通信の少ない Blade のフォームで送る（hosting-and-operations-constraints.md「2.2.1」）。
    「ログインしたままにする」は持たない（ExecPlan 007 の Decision Log）
--}}
<x-layouts::guest :title="'ログイン - '.config('app.name')" :heading="config('app.name')">
    @if (($notice = \App\View\Notice::message()) !== null)
        <x-notice>{{ $notice }}</x-notice>
    @endif
    @if ($needsFirstOwner)
        <p>オーナーがまだいません。<x-link :href="route('first-owner.create')">最初のオーナーを作る</x-link></p>
    @endif
    <form method="POST" action="{{ route('login.store') }}" novalidate>
        @csrf
        <x-stack>
            <x-input name="email" label="メールアドレス" type="email" required autofocus autocomplete="username" />
            <x-input name="password" label="パスワード" type="password" required autocomplete="current-password" />
            <x-button>ログイン</x-button>
        </x-stack>
    </form>
    @includeWhen(session()->has(\App\Http\Controllers\Auth\LoginController::LOGGED_OUT), 'auth.push-unsubscribe')
    <p><x-link :href="route('password.request')">パスワードを忘れた</x-link></p>
</x-layouts::guest>
