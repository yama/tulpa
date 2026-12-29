{{--
    「稼働」の画面（ExecPlan 015 U1〜U3、016 U1、019 U3。work-record-and-report-design.md「3.5」「3.6」「6.1」「6.3」）。選んだ月の記録を、契約ごとに、
    月の合計・稼働報告へのリンクと、日ごと・週ごと（<x-work-record-days>）で出す。
    提出済み・確認済みの月の契約には、閉じる・直す入口の代わりに理由を出す（ExecPlan 016 U2）。
    手動入力へのリンクは、記録が増えても狭い画面で送らずに押せるよう、記録の上に置く
--}}
@use('App\View\WorkRecordDisplay')
@use('App\View\WorkReportDisplay')
<x-layouts::app title="稼働">
    <x-page heading="稼働">
        <x-form-error :name="WorkRecordDisplay::RULE_ERROR" />
        <p><x-button-link :href="route('engineer.work-records.create')">手動入力</x-button-link></p>
        <p><x-link :href="route('engineer.work-records.calendar')">年間カレンダー</x-link></p>
        <x-section :heading="WorkRecordDisplay::month($month).'の稼働記録'">
            <p><x-link :href="route('engineer.work-records.index', ['month' => WorkRecordDisplay::monthValue($month->subMonth())])">前の月（{{ WorkRecordDisplay::month($month->subMonth()) }}）</x-link></p>
            <p><x-link :href="route('engineer.work-records.index', ['month' => WorkRecordDisplay::monthValue($month->addMonth())])">次の月（{{ WorkRecordDisplay::month($month->addMonth()) }}）</x-link></p>
            @unless ($holidays->coversYear($month->year))
                <p>{{ $month->year }}年の祝日は未反映です。日ごとの記録に、祝日の名前は出ません。</p>
            @endunless
            @if ($contracts->isNotEmpty())
                <p>終わった区間の時刻を押すと、{{ $contracts->every(fn ($contract) => WorkReportDisplay::contractFixedReason($contract) !== null) ? '修正履歴' : '記録を直す画面と修正履歴' }}へ進めます。</p>
            @endif
            @forelse ($contracts as $contract)
                @php($fixedReason = WorkReportDisplay::contractFixedReason($contract))
                <x-card>
                    <x-stack>
                        <x-description-list>
                            <x-description-list.item term="案件">{{ $contract->project->title }}</x-description-list.item>
                            <x-description-list.item term="クライアント">{{ $contract->project->client->name }}</x-description-list.item>
                            <x-description-list.item term="契約の期間">{{ \App\View\ContractDisplay::period($contract) }}</x-description-list.item>
                            <x-description-list.item term="月の合計">{{ WorkRecordDisplay::total($contract->workRecords, WorkRecordDisplay::NOT_ENDED) }}</x-description-list.item>
                        </x-description-list>
                        <p><x-link :href="route('engineer.contracts.work-reports.show', [$contract, WorkRecordDisplay::monthValue($month)])">{{ WorkRecordDisplay::month($month) }}の稼働報告</x-link></p>
                        @if ($fixedReason !== null)
                            <p>{{ $fixedReason }}</p>
                        @endif
                        <hr>
                        <x-work-record-days :records="$contract->workRecords" :today="$today" :editable="$fixedReason === null" :holidays="$holidays" />
                    </x-stack>
                </x-card>
            @empty
                <x-empty-state>この月の稼働記録はありません。</x-empty-state>
            @endforelse
        </x-section>
        <x-work-record-notes />
    </x-page>
</x-layouts::app>
