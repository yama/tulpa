{{--
    エンジニア本人の契約の詳細（ExecPlan 011 U8。requirements.md「5.2.3」、project-contract-lifecycle.md「4.3」「4.4」）。
    契約の条件・次回更新日・続きを始められる日と、案件の項目のうちエンジニアに見せるもの（案件名・クライアント名・概要・必要スキル・勤務地・
    稼働率。access-control-and-roles.md「4」の補足）だけを出す。単価レンジ・案件の状態・クライアントの住所と社内用メモは出さない。
    稼働記録か稼働報告のある月を新しい順に並べ、月の稼働報告の画面へ進める（ExecPlan 016 U1）。
    エージェント向けの詳細（agent.contracts.show）とは別のビューにし、条件の変更・途中終了・修正と、エージェント向けの画面へのリンクを置かない
--}}
@php($heading = \App\View\ContractDisplay::projectHeading($contract))
<x-layouts::app :title="$heading">
    <x-page :heading="$heading">
        <x-card>
            <x-description-list>
                <x-description-list.item term="当事者の組み合わせ">{{ $contract->contract_party_type->label() }}</x-description-list.item>
                <x-description-list.item term="期間">{{ \App\View\ContractDisplay::period($contract) }}</x-description-list.item>
                <x-description-list.item term="単価（月額・税抜）">{{ \App\View\ContractDisplay::rate($contract) }}</x-description-list.item>
                <x-description-list.item term="精算幅">{{ \App\View\ContractDisplay::settlement($contract) }}</x-description-list.item>
                <x-description-list.item term="支払いサイト">{{ \App\View\ContractDisplay::paymentTerms($contract) }}</x-description-list.item>
                <x-description-list.item term="次回更新日">{{ \App\View\ContractDisplay::date($contract->nextRenewalDate()) }}</x-description-list.item>
                <x-description-list.item term="続きを始められる日">{{ \App\View\ContractDisplay::date($contract->earliestFollowingStartDate()) }}</x-description-list.item>
                @if ($following !== null)
                    <x-description-list.item term="続きの契約">
                        <x-link :href="route('engineer.contracts.show', $following)">{{ \App\View\ContractDisplay::date($following->start_date) }}開始の契約</x-link>
                    </x-description-list.item>
                @endif
            </x-description-list>
        </x-card>

        <x-section heading="稼働報告">
            <x-table :headings="['対象月', '状態', '合計']" empty="稼働記録のある月はまだありません。">
                @foreach ($reportMonths as $row)
                    <tr>
                        <td><x-link :href="route('engineer.contracts.work-reports.show', [$contract, \App\View\WorkRecordDisplay::monthValue($row['month'])])">{{ \App\View\WorkRecordDisplay::month($row['month']) }}</x-link></td>
                        <td>{{ $row['statusLabel'] }}</td>
                        <td>{{ $row['total'] }}</td>
                    </tr>
                @endforeach
            </x-table>
        </x-section>

        <x-section heading="案件">
            <x-card>
                <x-description-list>
                    <x-description-list.item term="案件名">{{ $contract->project->title }}</x-description-list.item>
                    <x-description-list.item term="クライアント">{{ $contract->project->client->name }}</x-description-list.item>
                    <x-description-list.item term="概要" multiline>{{ $contract->project->description ?? '未登録' }}</x-description-list.item>
                    <x-description-list.item term="必要スキル" multiline>{{ $contract->project->skills ?? '未登録' }}</x-description-list.item>
                    <x-description-list.item term="勤務地">{{ $contract->project->location ?? '未登録' }}</x-description-list.item>
                    <x-description-list.item term="稼働率">{{ \App\View\ProjectDisplay::utilizationRate($contract->project) }}</x-description-list.item>
                </x-description-list>
            </x-card>
        </x-section>

        <p><x-link :href="route('engineer.contracts.index')">契約の一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
