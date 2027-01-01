{{--
    契約の途中終了（ExecPlan 011 U5。project-contract-lifecycle.md「4.3」）。終了日だけを前倒しする。規則は操作が確かめる
--}}
@php($heading = \App\View\ContractDisplay::heading($contract).'の途中終了')
<x-layouts::app :title="$heading">
    <x-page :heading="$heading">
        @include('agent.contracts.summary', ['contract' => $contract])
        <p>終了日を前倒しします。開始日以降で、今の終了日より前の日にします。月の途中で終えると、同じ組み合わせの続きの契約は翌月1日から登録できます。</p>
        <form method="POST" action="{{ route('agent.clients.contracts.early-end.update', $contract) }}" autocomplete="off" novalidate>
            @csrf
            @method('PUT')
            <input type="hidden" name="{{ \App\View\OpenedRowField::NAME }}" value="{{ $openedKey }}">
            <x-stack>
                <x-form-error :name="\App\Http\Requests\ContractRequest::RULE_ERROR" />
                <x-form-error :name="\App\View\OpenedRowField::CHANGED" />
                <x-input name="end_date" label="途中終了の日（新しい終了日）" type="date" required />
                <x-button>途中終了する</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('agent.clients.contracts.show', $contract)">契約の詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
