{{-- 今の契約の期間と条件（ExecPlan 011 U5。条件の変更と途中終了の画面で、変える前の値として出す）。$withParties は、案件とエンジニアも変えられる登録内容の修正の画面だけが渡す --}}
<x-card>
    <x-description-list>
        @if ($withParties ?? false)
            <x-description-list.item term="案件">{{ $contract->project->title }}</x-description-list.item>
            <x-description-list.item term="クライアント">{{ $contract->project->client->name }}</x-description-list.item>
            <x-description-list.item term="エンジニア">{{ $contract->engineer->user->name }}</x-description-list.item>
        @endif
        <x-description-list.item term="当事者の組み合わせ">{{ $contract->contract_party_type->label() }}</x-description-list.item>
        <x-description-list.item term="期間">{{ \App\View\ContractDisplay::period($contract) }}</x-description-list.item>
        <x-description-list.item term="単価（月額・税抜）">{{ \App\View\ContractDisplay::rate($contract) }}</x-description-list.item>
        <x-description-list.item term="精算幅">{{ \App\View\ContractDisplay::settlement($contract) }}</x-description-list.item>
        <x-description-list.item term="支払いサイト">{{ \App\View\ContractDisplay::paymentTerms($contract) }}</x-description-list.item>
    </x-description-list>
</x-card>
