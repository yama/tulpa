{{-- 招待の入力欄とボタン。見込みを選ばない招待と、見込みからの招待（lead の値を最初から入れる）と、クライアント担当者の招待で使う（ExecPlan 023 U1・U3、024 U1） --}}
<input type="hidden" name="{{ \App\View\OneTimeForm::FIELD }}" value="{{ $formKey }}">
<x-input name="name" label="氏名" type="text" :value="$lead?->name" required />
<x-input name="email" label="メールアドレス（本人がログインに使います）" type="email" :value="$lead?->email" required />
<x-button>登録リンクを作る</x-button>
