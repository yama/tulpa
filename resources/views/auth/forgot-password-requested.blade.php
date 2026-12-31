{{-- 再設定リンクを頼んだ直後の画面（ExecPlan 026 U3）。登録の有無・間隔と上限・送信の失敗によらず、同じ文を出す --}}
<x-layouts::guest :title="'リンクの送信を受け付けました - '.config('app.name')" heading="リンクの送信を受け付けました">
    <x-notice>そのメールアドレスが登録されていれば、パスワードを決め直すリンクをメールで送りました。</x-notice>
    <p>リンクを使えるのは{{ \App\Actions\PasswordResetRules::validMinutes() }}分間です。</p>
    <x-section heading="届かないとき">
        <x-message-list :items="[
            '数分待ち、迷惑メールに入っていないかも見てください。',
            'メールアドレスが正しいかを確かめて、1分以上たってから、もう一度頼めます。新しいメールが届くと、前のリンクは使えなくなります。',
            '何度も頼むと、しばらく送られません（1時間に'.\App\Actions\PasswordResetRules::MAILS_PER_HOUR.'通まで）。',
            'それでも届かなければ、普段やり取りしている担当者か、会社の管理者へ連絡してください。',
        ]" />
    </x-section>
    <p><x-link :href="route('password.request')">もう一度頼む</x-link></p>
    <p><x-link :href="route('login')">ログイン画面へ戻る</x-link></p>
    <x-sent-form-mark form="forgot-password" />
</x-layouts::guest>
