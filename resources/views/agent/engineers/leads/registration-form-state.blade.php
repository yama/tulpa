{{--
    登録フォームの設定の状態（ExecPlan 028）。閉じている・設定の値が違う・どれが足りないかと、公開中ならその URL を出す
--}}
@if ($registrationSettings->isSwitchedOff())
    <p>登録フォームは閉じています。</p>
@elseif (($problems = $registrationSettings->problems()) !== [])
    <p>登録フォームは閉じています。設定（.env）に、次の足りない所か違う所があります。</p>
    <x-message-list :items="$problems" />
@else
    <p>登録フォームを公開しています: <x-link :href="$registrationSettings->url('engineer-registration.create')">{{ $registrationSettings->url('engineer-registration.create') }}</x-link></p>
@endif
