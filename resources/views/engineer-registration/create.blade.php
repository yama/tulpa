{{--
    エンジニアの登録フォーム（ExecPlan 028 U2。access-control-and-roles.md「6.10」）。ログイン中の人が開いても、その人の情報を出さない。
    - $refused は、件数の上限か混雑で受け付けなかったとき。どの上限かは出さない
    - 経験年数を type="number" にしない。数でない入力をブラウザが空にして送り、誤りに気づけなくなる
    - 文字数の上限を欄に付けない（maxlength）。長い文を貼ると、切り捨てに気づけない
    - 同意の印と隠し欄の autocomplete="off" は、読み込み直したときに、変わった後の文へ前の同意が付いて見えないようにする
    - 送信中はボタンを押せなくし、「戻る」で前の画面が復元されたら戻す
--}}
@use('App\Http\Requests\EngineerRegistrationRequest')
@use('App\View\FieldValue')
@php
    $purposeKey = $settings->purposeKey();
    // 前の入力の同意は、示した文が同じときだけ引き継ぐ
    $consented = FieldValue::for('consent', null) === '1' && FieldValue::for(EngineerRegistrationRequest::PURPOSE_KEY, null) === $purposeKey;
@endphp
<x-layouts::guest :title="'エンジニアの登録 - '.$settings->companyName()" heading="エンジニアの登録" wide>
    <p>{{ $settings->companyName() }}の登録フォームです。</p>
    @if ($refused)
        <x-form-error name="refused" :text="'いまは登録を受け付けられません。入力した内容は登録していません。時間をおいてからもう一度送るか、問い合わせ先（'.$settings->contact().'）へ連絡してください。'" />
    @elseif ($errors->hasAny([EngineerRegistrationRequest::ERROR, EngineerRegistrationRequest::PURPOSE_KEY]))
        <x-form-error :name="EngineerRegistrationRequest::ERROR" />
        <x-form-error :name="EngineerRegistrationRequest::PURPOSE_KEY" />
    @elseif ($errors->any())
        <x-form-error name="summary" text="まだ登録していません。入力の誤りを直して、もう一度送ってください。" />
    @endif
    <form method="POST" action="{{ $settings->url('engineer-registration.store') }}" novalidate x-data="{ sending: false }" x-on:submit="sending = true" x-on:pageshow.window="sending = false">
        @csrf
        <input type="hidden" name="{{ EngineerRegistrationRequest::PURPOSE_KEY }}" value="{{ $purposeKey }}" autocomplete="off">
        <x-hidden-field :name="EngineerRegistrationRequest::HIDDEN_FIELD" />
        <x-stack>
            <x-input name="name" label="氏名" type="text" required autocomplete="name" />
            <x-input name="email" label="メールアドレス" type="email" required autocomplete="email" />
            <x-input name="residence" label="居住地（任意。都道府県まで）" type="text" />
            <x-input name="years_of_experience" label="経験年数（任意）" type="text" inputmode="numeric" />
            <x-textarea name="skills" label="スキル" hint="主に使う言語や技術を書いてください。" required />
            <x-textarea name="desired_work_style" label="希望する働き方（任意）" hint="稼働の日数や、リモートの希望など。" />
            <x-textarea name="profile_text" label="自由記述メモ（任意）" hint="健康状態、信条、マイナンバーなどは書かないでください。" />
            <x-boxed-text>{{ $settings->purposeText() }}</x-boxed-text>
            <p><x-link :href="$settings->privacyPolicyUrl()" target="_blank" rel="noopener">プライバシーポリシーを開く（新しいタブ）</x-link></p>
            <x-checkbox name="consent" label="上の利用目的に同意します" :checked="$consented" required autocomplete="off" />
            <x-button x-bind:disabled="sending">登録する</x-button>
        </x-stack>
    </form>
</x-layouts::guest>
