{{--
    招待の入力の画面の中身。どの種類の招待も使う（ExecPlan 023 U1・U3、024 U1・U2、030 U1）。説明と、欄に結び付かない誤りは slot に入れる。
    リンクを出せない設定では、説明と入力欄の代わりに理由と直し方を出す（App\Services\LinkIssuance）。
    見込みと、既にいる担当者からの招待では、その人（person）の値を最初から入れる
--}}
@props(['action', 'linkRefusal', 'formKey', 'person' => null])
@if ($linkRefusal !== null)
    <x-form-error name="link" :text="$linkRefusal" />
@else
    {{ $slot }}
    <form method="POST" action="{{ $action }}" novalidate>
        @csrf
        <x-stack>
            <input type="hidden" name="{{ \App\View\OneTimeForm::FIELD }}" value="{{ $formKey }}">
            <x-input name="name" label="氏名" type="text" :value="$person?->name" required />
            <x-input name="email" label="メールアドレス（本人がログインに使います）" type="email" :value="$person?->email" required />
            <x-button>登録リンクを作る</x-button>
        </x-stack>
    </form>
@endif
