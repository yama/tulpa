{{--
    スキルシートの編集（ExecPlan 018 U2。ui-and-screen-design.md「3.1」）。$isStale は、開いた後に別の画面の変更が先に入り、送った内容を
    保存しなかったとき。今の内容と、送った内容の入った入力欄を並べる
--}}
<x-layouts::app title="スキルシートの編集">
    <x-page heading="スキルシートの編集">
        @if ($isStale)
            <x-form-error :name="\App\Http\Controllers\Engineer\ProfileController::STALE_ERROR" :text="\App\Actions\SaveSkillSheet::STALE" />
            <x-section heading="今の内容">
                @include('engineer.profile.content')
            </x-section>
        @endif
        @include('engineer.profile.form', [
            'action' => route('engineer.profile.update'),
            'method' => 'PUT',
            'submit' => '保存する',
        ])
        <p><x-link :href="route('engineer.profile.index')">プロフィールへ戻る</x-link></p>
    </x-page>
</x-layouts::app>
