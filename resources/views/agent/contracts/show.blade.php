{{--
    契約の詳細（ExecPlan 011 U4。project-contract-lifecycle.md「4.3」「4.4」）。次回更新日と続きを始められる日を常に出し、
    同じ組み合わせの続きの契約があれば、その開始日とリンクも出す（ExecPlan 011 の Decision Log）。
    条件の変更と途中終了の画面へのリンクは ExecPlan 011 U5 で、常に出す。2つの操作は今日との前後を見ないので、期間の終わった契約も
    規則に合えば変えられる（確認済みの月に掛かる変更は拒否する。ExecPlan 017 U4）。受け付けるかは操作が決め、反すると理由の文を出す。
    開始前の修正（登録内容の修正。ExecPlan 011 U6）へのリンクは、今日（日本時間の日付）が開始日より前のときだけ出す。
    エンジニアが当事者の契約には、稼働記録か稼働報告のある月を新しい順に並べ、月の画面へ進める（ExecPlan 017 U3）
--}}
@php($heading = \App\View\ContractDisplay::heading($contract))
<x-layouts::app :title="$heading">
    <x-page :heading="$heading">
        <x-card>
            <x-description-list>
                <x-description-list.item term="案件">
                    <x-link :href="route('agent.clients.projects.show', $contract->project)">{{ $contract->project->title }}</x-link>
                </x-description-list.item>
                <x-description-list.item term="クライアント">
                    <x-link :href="route('agent.clients.show', $contract->project->client)">{{ $contract->project->client->name }}</x-link>
                </x-description-list.item>
                <x-description-list.item term="エンジニア">{{ $contract->engineer->user->name }}</x-description-list.item>
                <x-description-list.item term="当事者の組み合わせ">{{ $contract->contract_party_type->label() }}</x-description-list.item>
                <x-description-list.item term="期間">{{ \App\View\ContractDisplay::period($contract) }}</x-description-list.item>
                <x-description-list.item term="単価（月額・税抜）">{{ \App\View\ContractDisplay::rate($contract) }}</x-description-list.item>
                <x-description-list.item term="精算幅">{{ \App\View\ContractDisplay::settlement($contract) }}</x-description-list.item>
                <x-description-list.item term="支払いサイト">{{ \App\View\ContractDisplay::paymentTerms($contract) }}</x-description-list.item>
                <x-description-list.item term="次回更新日">{{ \App\View\ContractDisplay::date($contract->nextRenewalDate()) }}</x-description-list.item>
                <x-description-list.item term="続きを始められる日">{{ \App\View\ContractDisplay::date($contract->earliestFollowingStartDate()) }}</x-description-list.item>
                @if ($following !== null)
                    <x-description-list.item term="続きの契約">
                        <x-link :href="route('agent.clients.contracts.show', $following)">{{ \App\View\ContractDisplay::date($following->start_date) }}開始の契約</x-link>
                    </x-description-list.item>
                @endif
            </x-description-list>
        </x-card>
        @if ($reportMonths !== null)
            <x-work-report-months :contract="$contract" :months="$reportMonths" route="agent.clients.contracts.work-reports.show" />
        @endif
        @if ($correctable)
            <p><x-link :href="route('agent.clients.contracts.edit', $contract)">登録内容を修正する</x-link></p>
        @endif
        <p><x-link :href="route('agent.clients.contracts.terms.edit', $contract)">条件を変更する</x-link></p>
        <p><x-link :href="route('agent.clients.contracts.early-end.edit', $contract)">途中終了する</x-link></p>
        <p><x-link :href="route('agent.clients.projects.show', $contract->project)">案件の詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
