{{-- スキルシートの登録（ExecPlan 018 U1。ui-and-screen-design.md「3.1」）。開いた後に別の画面で登録されていたら、編集の画面へ移る。
    自分の登録があれば、フォームで送った内容を閉じた状態で出し（ExecPlan 039 U5）、$initialSkills（送ったスキル。送り直しでは null）を欄に入れておく（ExecPlan 034 U2） --}}
<x-layouts::app title="スキルシートの登録">
    <x-page heading="スキルシートの登録">
        @if ($submitted !== null)
            @if ($initialSkills !== null)
                <p>「スキル」の欄には、登録フォームで送ったスキル（登録時のスキル）が入っています。そのままでも、直してからでも登録できます。</p>
            @endif
            <p>「登録する」を押すまで、スキルシートは登録されません。</p>
            @include('engineer.profile.submitted', ['isCollapsed' => true])
        @endif
        @include('engineer.profile.form', [
            'action' => route('engineer.profile.store'),
            'method' => 'POST',
            'openedKey' => \App\Actions\SaveSkillSheet::openedKey(null),
            'skillSheet' => null,
            'submit' => '登録する',
        ])
        <p><x-link :href="route('engineer.profile.index')">プロフィールへ戻る</x-link></p>
    </x-page>
</x-layouts::app>
