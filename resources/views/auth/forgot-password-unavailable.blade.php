{{-- メールを送れない設定のときの案内（ExecPlan 026 U3）。未ログインの人が見るので、設定の話も、個人の連絡先も出さない（open-questions.md「2.12」） --}}
<x-layouts::guest :title="'パスワードを忘れたとき - '.config('app.name')" heading="パスワードを忘れたとき">
    <p>普段やり取りしている担当者か、会社の管理者へ連絡してください。パスワードを決め直すリンクを受け取れます。</p>
    <p><x-link :href="route('login')">ログイン画面へ戻る</x-link></p>
</x-layouts::guest>
