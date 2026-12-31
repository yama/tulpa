{{-- 面談の補足を送った後の画面（ExecPlan 036 U2。access-control-and-roles.md「6.18」）。書いた文も、送れる残りの通数も出さない --}}
<x-layouts::guest :title="'面談の補足が届きました - '.$settings->companyName()" heading="面談の補足が届きました" wide>
    <p>送った文は、{{ $settings->companyName() }}に届きました。</p>
    <p>直したいとき、消したいときは、リンクを送った担当者か、問い合わせ先（{{ $settings->contact() }}）へ連絡してください。</p>
    <p>正式に登録した後も、送った文は、自分の画面には出ません。</p>
</x-layouts::guest>
