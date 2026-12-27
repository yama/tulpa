{{-- スキルシートの登録（ExecPlan 018 U1。ui-and-screen-design.md「3.1」）。開いた後に別の画面で登録されていたら、編集の画面へ移る --}}
<x-layouts::app title="スキルシートの登録">
    <x-page heading="スキルシートの登録">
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
