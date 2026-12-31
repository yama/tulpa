{{-- 登録を受け付けた画面（ExecPlan 028 U2）。送った内容・受付番号・前の登録の有無は出さない（access-control-and-roles.md「6.10」）。
    ファイルは、受け取ったかだけを出し、名前は出さない（ExecPlan 031 U3。同「6.13」）。
    受付のメールは、送れる設定なら誰にでも同じ文を出す。上限や失敗で届かない人にもうそにならないよう、「送りました」とは書かない（ExecPlan 033 U2。同「6.15」） --}}
<x-layouts::guest :title="'登録を受け付けました - '.$settings->companyName()" heading="登録を受け付けました" wide>
    <p>{{ $hasFile ? '登録の内容と、スキルシートか職務経歴書のファイルを受け取りました。' : '登録の内容を受け取りました。ファイルは添えられていません。' }}</p>
    <p>内容を確かめて、担当者から連絡します。</p>
    <p>{{ $isMailSendable ? '入力されたメールアドレスへ、受付のメールを送ります。届かないことがありますが、登録は済んでいます。' : '受付のメールは届きません。' }}</p>
    <x-boxed-text>問い合わせ先: {{ $settings->contact() }}</x-boxed-text>
    <p><x-link :href="$settings->url('engineer-registration.create')">登録フォームへ戻る</x-link></p>
    <x-sent-form-mark form="engineer-registration" />
</x-layouts::guest>
