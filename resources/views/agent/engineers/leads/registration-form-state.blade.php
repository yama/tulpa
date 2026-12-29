{{--
    登録フォームの設定の状態（ExecPlan 028 U1）。閉じている・設定の値が違う・どれが足りないかを出す。
    設定がそろっていても、フォームを開くのは U2 なので、公開中とは出さない
--}}
@if ($registrationSettings->isSwitchedOff())
    <p>登録フォームは閉じています。</p>
@elseif (($problems = $registrationSettings->problems()) !== [])
    <p>登録フォームは閉じています。設定（.env）に、次の足りない所か違う所があります。</p>
    <x-message-list :items="$problems" />
@else
    <p>登録フォームは閉じています。設定はそろっていますが、フォームの画面はまだありません。</p>
@endif
