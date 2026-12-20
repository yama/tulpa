{{--
    ログイン画面（ExecPlan 007 U3。仮のもの。本番品質のレイアウトと UI 部品は ExecPlan 008）。
    通信の少ない Blade のフォームで送る（hosting-and-operations-constraints.md「2.2.1」）。
    「ログインしたままにする」は持たない（ExecPlan 007 の Decision Log）。パスワードは入力し直させる（value に戻さない）
--}}
<x-layouts::app :title="'ログイン - '.config('app.name')">
    <main class="flex min-h-screen items-center justify-center p-6">
        <div class="flex w-full max-w-sm flex-col gap-6">
            <h1 class="text-center text-2xl font-semibold">{{ config('app.name') }}</h1>

            <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-4" novalidate>
                @csrf

                @error('email')
                    <div role="alert" class="alert alert-error">{{ $message }}</div>
                @enderror
                @error('password')
                    <div role="alert" class="alert alert-error">{{ $message }}</div>
                @enderror

                <label class="flex flex-col gap-1">
                    <span>メールアドレス</span>
                    <input type="email" name="email" value="{{ is_string(old('email')) ? old('email') : '' }}" required autofocus autocomplete="username" class="input w-full">
                </label>

                <label class="flex flex-col gap-1">
                    <span>パスワード</span>
                    <input type="password" name="password" required autocomplete="current-password" class="input w-full">
                </label>

                <button type="submit" class="btn btn-primary">ログイン</button>
            </form>
        </div>
    </main>
</x-layouts::app>
