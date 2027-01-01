{{--
    契約の条件の変更（ExecPlan 011 U5。project-contract-lifecycle.md「4.3」）。条件の値の欄は今の条件を、新しい終了日は今の終了日を
    初めの値にする。案件・エンジニア・当事者の組み合わせは変えない（新しい条件の契約は同じ組み合わせ）。規則は操作が確かめる
--}}
@php($heading = \App\View\ContractDisplay::heading($contract).'の条件の変更')
<x-layouts::app :title="$heading">
    <x-page :heading="$heading">
        @include('agent.contracts.summary', ['contract' => $contract])
        <p>新しい条件は毎月1日から始まります。今の契約は、新しい条件の開始日の前日で終わり、条件はそのまま残ります。新しい終了日は、今の終了日より後にも前にもできます。</p>
        <form method="POST" action="{{ route('agent.clients.contracts.terms.update', $contract) }}" autocomplete="off" novalidate>
            @csrf
            @method('PUT')
            <input type="hidden" name="{{ \App\View\OpenedRowField::NAME }}" value="{{ $openedKey }}">
            <x-stack>
                <x-form-error :name="\App\Http\Requests\ContractRequest::RULE_ERROR" />
                <x-form-error :name="\App\View\OpenedRowField::CHANGED" />
                <x-input name="start_date" label="新しい条件の開始日（毎月1日）" type="date" required />
                <x-input name="end_date" label="新しい終了日" type="date" :value="$contract->end_date->toDateString()" required />
                @include('agent.contracts.term-fields', ['contract' => $contract])
                <x-button>条件を変更する</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('agent.clients.contracts.show', $contract)">契約の詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
