{{--
    スキルシートの登録（ExecPlan 018 U1。ui-and-screen-design.md「3.1」）。$skillSheet があるのは、開いた後に別の画面で登録されて
    送った内容が拒否されたときだけ。登録済みの内容と、送った内容の入った入力欄を並べる
--}}
@use('App\Http\Requests\ClientRequest')
<x-layouts::app title="スキルシートの登録">
    <x-page heading="スキルシートの登録">
        <x-form-error :name="\App\Http\Controllers\Engineer\ProfileController::STALE_ERROR" />
        @if ($skillSheet !== null)
            <x-section heading="登録済みの内容">
                @include('engineer.profile.content')
            </x-section>
        @endif
        <form method="POST" action="{{ route('engineer.profile.store') }}" novalidate>
            @csrf
            <x-stack>
                <x-textarea name="skills" label="スキル" hint="経験年数と得意領域も書いてください。" :maxlength="ClientRequest::TEXT_MAX" required />
                <x-textarea name="ai_skills" label="AIスキル（任意）" hint="使用ツール・活用レベル・具体的な活用事例を書いてください。" :maxlength="ClientRequest::TEXT_MAX" />
                <x-textarea name="experience" label="経験（任意）" :maxlength="ClientRequest::TEXT_MAX" />
                <x-button>登録する</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('engineer.profile.index')">プロフィールへ戻る</x-link></p>
    </x-page>
</x-layouts::app>
