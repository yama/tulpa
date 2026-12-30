{{--
    招待の入力の画面の中身。どの種類の招待も使う（ExecPlan 023 U1・U3、024 U1・U2、030 U1）。説明と、欄に結び付かない誤りは slot に入れる。
    リンクを出せない設定では、説明と入力欄の代わりに理由と直し方を出す（App\Services\LinkIssuance）。
    送ると本人へメールが送られることか、送られない理由を、押す前に出す（App\Services\MailSettings。ExecPlan 035 U1）。
    送信サーバーを待つ間に2回押されないよう、送信が始まってからボタンを押せなくする。戻るボタンで画面が復元されたら（pageshow）、押せるように戻す。
    見込みと、既にいる担当者からの招待では、その人（person）の値を最初から入れる
--}}
@props(['action', 'linkRefusal', 'mailRefusals', 'formKey', 'person' => null])
@if ($linkRefusal !== null)
    <x-form-error name="link" :text="$linkRefusal" />
@else
    {{ $slot }}
    @if ($mailRefusals === [])
        <p>作ると、下のメールアドレスへ、登録リンクのメールが送られます。送ったメールは取り消せないので、メールアドレスを確かめてから作ってください。リンクは次の画面にも出ます。</p>
    @else
        <p>今の設定では、本人へのメールは送られません。リンクは次の画面に出るので、普段の連絡手段で本人に送ってください。</p>
        <p>メールが送られない理由:</p>
        <x-message-list :items="$mailRefusals" />
    @endif
    <form
        method="POST"
        action="{{ $action }}"
        novalidate
        x-data="{ sending: false }"
        x-on:submit="sending ? $event.preventDefault() : sending = true"
        x-on:pageshow.window="sending = false"
    >
        @csrf
        <x-stack>
            <input type="hidden" name="{{ \App\View\OneTimeForm::FIELD }}" value="{{ $formKey }}">
            <x-input name="name" label="氏名" type="text" :value="$person?->name" required />
            <x-input name="email" label="メールアドレス（本人がログインに使います）" type="email" :value="$person?->email" required />
            <x-button x-bind:disabled="sending">登録リンクを作る</x-button>
            <p role="{{ \App\View\Notice::ROLE }}" x-text="sending ? '送信しています。登録リンクの画面が出るまで、このままお待ちください。' : ''"></p>
        </x-stack>
    </form>
@endif
