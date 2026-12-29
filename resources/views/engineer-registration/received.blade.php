{{-- 登録を受け付けた画面（ExecPlan 028 U2）。送った内容・受付番号・前の登録の有無は出さない（access-control-and-roles.md「6.10」） --}}
<x-layouts::guest :title="'登録を受け付けました - '.$settings->companyName()" heading="登録を受け付けました" wide>
    <p>内容を確かめて、担当者から連絡します。</p>
    <p>受付のメールは届きません。</p>
    <x-boxed-text>問い合わせ先: {{ $settings->contact() }}</x-boxed-text>
    <p><x-link :href="$settings->url('engineer-registration.create')">登録フォームへ戻る</x-link></p>
</x-layouts::guest>
