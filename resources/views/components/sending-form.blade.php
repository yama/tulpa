{{--
    送信サーバーを待つことがあるフォーム（登録リンクを作る・再発行する。ExecPlan 035）。中のボタンには x-bind:disabled="sending" を付ける。
    - 待つ間に2回押すと、2回目の応答（断る文）だけが画面に出て、1回目の登録リンクを見失う。送信が始まってからボタンを押せなくし、送信中と伝える
      （押した時にすぐ押せなくすると、送信そのものが止まる）
    - 戻るボタンで画面が復元されたら（pageshow）、押せるように戻す
--}}
@props(['action'])
<form
    method="POST"
    {{ $attributes }}
    x-data="{ sending: false }"
    x-on:submit="sending ? $event.preventDefault() : sending = true"
    x-on:pageshow.window="sending = false"
    action="{{ $action }}">
    @csrf
    {{ $slot }}
    <p role="{{ \App\View\Notice::ROLE }}" class="mt-2 empty:mt-0" x-text="sending ? '送信しています。登録リンクの画面が出るまで、このままお待ちください。' : ''"></p>
</form>
