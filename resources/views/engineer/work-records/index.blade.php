{{--
    「稼働」の画面（ExecPlan 015 U1〜U3。work-record-and-report-design.md「3.5」「3.6」）。選んだ月の記録を、契約ごと・日ごとに、
    区間・日の合計・月の合計で出す。作業終了の無い区間はそのまま示して、作業終了を入れる画面へのリンクを添え、催促しない。
    終わった区間の時刻は、その記録の画面（修正履歴と、直す画面への入口）へのリンクにする。
    手動入力へのリンクは、記録が増えても狭い画面で送らずに押せるよう、記録の上に置く
--}}
@use('App\View\WorkRecordDisplay')
<x-layouts::app title="稼働">
    <x-page heading="稼働">
        <x-form-error :name="WorkRecordDisplay::RULE_ERROR" />
        <p><x-button-link :href="route('engineer.work-records.create')">手動入力</x-button-link></p>
        <x-section :heading="WorkRecordDisplay::month($month).'の稼働記録'">
            <p><x-link :href="route('engineer.work-records.index', ['month' => WorkRecordDisplay::monthValue($month->subMonth())])">前の月（{{ WorkRecordDisplay::month($month->subMonth()) }}）</x-link></p>
            <p><x-link :href="route('engineer.work-records.index', ['month' => WorkRecordDisplay::monthValue($month->addMonth())])">次の月（{{ WorkRecordDisplay::month($month->addMonth()) }}）</x-link></p>
            @if ($contracts->isNotEmpty())
                <p>終わった区間の時刻を押すと、記録を直す画面と修正履歴へ進めます。</p>
            @endif
            @forelse ($contracts as $contract)
                <x-card>
                    <x-stack>
                        <x-description-list>
                            <x-description-list.item term="案件">{{ $contract->project->title }}</x-description-list.item>
                            <x-description-list.item term="クライアント">{{ $contract->project->client->name }}</x-description-list.item>
                            <x-description-list.item term="契約の期間">{{ \App\View\ContractDisplay::period($contract) }}</x-description-list.item>
                            <x-description-list.item term="月の合計">{{ WorkRecordDisplay::total($contract->workRecords, '作業終了の無い') }}</x-description-list.item>
                        </x-description-list>
                        <hr>
                        <x-description-list>
                            @foreach (WorkRecordDisplay::byDay($contract) as $records)
                                <x-description-list.item :term="WorkRecordDisplay::day($records->first()->work_date)">
                                    @foreach ($records as $record)
                                        <p>
                                            @if ($record->isInProgress())
                                                {{ WorkRecordDisplay::segmentInMonth($record, $today) }}
                                                <x-link :href="route('engineer.work-records.close.edit', $record)">作業終了を入れる</x-link>
                                            @else
                                                <x-link :href="route('engineer.work-records.show', $record)">{{ WorkRecordDisplay::segment($record) }}</x-link>
                                            @endif
                                        </p>
                                    @endforeach
                                    <p>合計 {{ WorkRecordDisplay::total($records, '作業終了の無い') }}</p>
                                </x-description-list.item>
                            @endforeach
                        </x-description-list>
                    </x-stack>
                </x-card>
            @empty
                <x-empty-state>この月の稼働記録はありません。</x-empty-state>
            @endforelse
        </x-section>
        <x-work-record-notes />
    </x-page>
</x-layouts::app>
