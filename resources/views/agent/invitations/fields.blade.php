{{-- 招待の入力欄とボタン。エンジニアとクライアント担当者のどの招待でも使う。見込みと、既にいる担当者からの招待では、その人（person）の値を最初から入れる（ExecPlan 023 U1・U3、024 U1・U2） --}}
<input type="hidden" name="{{ \App\View\OneTimeForm::FIELD }}" value="{{ $formKey }}">
<x-input name="name" label="氏名" type="text" :value="$person?->name" required />
<x-input name="email" label="メールアドレス（本人がログインに使います）" type="email" :value="$person?->email" required />
<x-button>登録リンクを作る</x-button>
