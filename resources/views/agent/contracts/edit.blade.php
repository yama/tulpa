{{--
    契約の開始前の修正（登録内容の修正。ExecPlan 011 U6。project-contract-lifecycle.md「4.3」）。今日（日本時間の日付）が
    開始日より前のときだけ、全項目（案件・エンジニア・当事者の組み合わせ・期間・条件）を今の値から直すフォームを出す。
    開始日からは直せないので、理由と、条件の変更・途中終了の画面へのリンクだけを出す。規則は操作が確かめる
    （受け付けるかは、操作が受け付けた時点の今日で決める。そのときの拒否の文は、どちらの形でも出す。直せない形では、理由の文を1回だけ出す）
--}}
@php($heading = \App\View\ContractDisplay::heading($contract).'の登録内容の修正')
<x-layouts::app :title="$heading">
    <x-page :heading="$heading">
        <x-form-error :name="\App\Http\Requests\ContractRequest::RULE_ERROR" />
        @if ($errors->has(\App\View\OpenedRowField::CHANGED))
            <x-form-error :name="\App\View\OpenedRowField::CHANGED" />
            <x-section heading="今の内容">
                @include('agent.contracts.summary', ['contract' => $contract, 'withParties' => true])
            </x-section>
        @endif
        @if ($correctable)
            <p>開始日より前の契約は、登録した内容をすべて直せます。直した値は、登録と同じ規則で確かめます。</p>
            <form method="POST" action="{{ route('agent.clients.contracts.update', $contract) }}" autocomplete="off" novalidate>
                @csrf
                @method('PUT')
                <input type="hidden" name="{{ \App\View\OpenedRowField::NAME }}" value="{{ $openedKey }}">
                <x-stack>
                    <x-select
                        name="project_id"
                        label="案件"
                        :options="\App\View\ContractDisplay::projectOptions($projects)"
                        :value="$contract->project_id"
                        placeholder="選んでください"
                        required
                    />
                    @include('agent.contracts.fields', ['contract' => $contract, 'engineers' => $engineers])
                    <x-button>登録内容を修正する</x-button>
                </x-stack>
            </form>
            <p><x-link :href="route('agent.clients.contracts.show', $contract)">契約の詳細へ戻る</x-link></p>
        @else
            {{-- 送って開始日以後と拒否されたときは、誤りの表示に同じ文が出るので、2回出さない（ほかの誤りの文のときは理由も出す） --}}
            @if ($errors->first(\App\Http\Requests\ContractRequest::RULE_ERROR) !== \App\Actions\CorrectContract::STARTED)
                <p>{{ \App\Actions\CorrectContract::STARTED }}</p>
            @endif
            <p><x-link :href="route('agent.clients.contracts.terms.edit', $contract)">条件を変更する</x-link></p>
            <p><x-link :href="route('agent.clients.contracts.early-end.edit', $contract)">途中終了する</x-link></p>
        @endif
    </x-page>
</x-layouts::app>
