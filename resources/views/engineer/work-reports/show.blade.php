{{--
    契約の1か月分の稼働報告の画面（ExecPlan 016 U1。work-record-and-report-design.md「3.5」「5.4」）。状態・合計と、日ごと・週ごとの記録を出し、
    提出できる月には提出のボタンを、できない月には理由を出す。契約の条件（単価など）は出さず、催促もしない。
    差し戻された月には、最新の差戻しの日時とコメント（書いた人の氏名は出さない）と、契約の期間外の記録も出す（ExecPlan 017 U2。同「5.5」）。
    同じ日に時間の重なる記録が残る月には、どの記録かを、直す画面へのリンクと一緒に出す（ExecPlan 021 U2。同「3.7」）。
    現場指定のファイルで出した月には、手で入れた報告の合計・ファイルの名前・稼働記録の合計（記録があれば）を並べる。出せる月には、その入口を置く
    （ExecPlan 022 U1。同「7」）。2つの合計の違いには触れない（様式ごとに数え方が違うのが普通なので）。
    提出のボタンは、記録が増えても狭い画面で送らずに押せるよう、記録の上に置く
--}}
@use('App\View\ContractDisplay')
@use('App\View\WorkRecordDisplay')
@use('App\View\WorkReportDisplay')
@php($heading = WorkRecordDisplay::month($month).'の稼働報告')
@php($fixedReason = WorkReportDisplay::fixedReason($report))
<x-layouts::app :title="$heading">
    <x-page :heading="$heading">
        <x-form-error :name="WorkRecordDisplay::RULE_ERROR" />
        <x-card>
            <x-description-list>
                <x-description-list.item term="案件">{{ $contract->project->title }}</x-description-list.item>
                <x-description-list.item term="クライアント">{{ $contract->project->client->name }}</x-description-list.item>
                <x-description-list.item term="状態">{{ WorkReportDisplay::statusLabel($report) }}</x-description-list.item>
                @if ($report?->file === null)
                    <x-description-list.item term="月の合計">{{ WorkReportDisplay::total($report, $records) }}</x-description-list.item>
                @else
                    <x-description-list.item term="報告の合計">{{ WorkRecordDisplay::duration($report->total_minutes) }}</x-description-list.item>
                    <x-description-list.item term="現場指定のファイル">{{ $report->file->name }}</x-description-list.item>
                    @if ($records->isNotEmpty())
                        <x-description-list.item term="稼働記録の合計">{{ WorkRecordDisplay::total($records, WorkRecordDisplay::NOT_ENDED) }}</x-description-list.item>
                    @endif
                @endif
                @if ($report !== null)
                    <x-description-list.item term="提出日時">{{ WorkRecordDisplay::dateTime($report->submitted_at) }}</x-description-list.item>
                @endif
                @if ($returnComment !== null)
                    <x-description-list.item term="差戻し日時">{{ WorkRecordDisplay::dateTime($returnComment->occurred_at) }}</x-description-list.item>
                    <x-description-list.item term="差戻しのコメント" multiline>{{ $returnComment->comment }}</x-description-list.item>
                @endif
            </x-description-list>
        </x-card>
        @if ($rejection === null)
            <form method="POST" action="{{ route('engineer.contracts.work-reports.store', [$contract, WorkRecordDisplay::monthValue($month)]) }}">
                @csrf
                <input type="hidden" name="{{ \App\Http\Controllers\Engineer\WorkReportController::OPENED_KEY }}" value="{{ $openedKey }}">
                <x-stack>
                    <p>提出すると、差し戻されるまで、この契約の{{ WorkRecordDisplay::month($month) }}の記録を足すことも変えることもできません。</p>
                    <x-button>提出する</x-button>
                </x-stack>
            </form>
        @elseif ($fixedReason === null)
            <x-stack>
                <p>{{ $rejection }}</p>
                @foreach ($records->filter->isInProgress() as $record)
                    <p>
                        {{ WorkRecordDisplay::day($record->work_date) }} {{ WorkRecordDisplay::segmentInMonth($record, $today) }}
                        <x-link :href="route('engineer.work-records.close.edit', $record)">作業終了を入れる</x-link>
                    </p>
                @endforeach
                @foreach ($overlapping as $record)
                    <p>
                        {{ WorkRecordDisplay::day($record->work_date) }} {{ WorkRecordDisplay::segment($record) }}
                        <x-link :href="route('engineer.work-records.edit', $record)">記録を直す</x-link>
                    </p>
                @endforeach
            </x-stack>
        @else
            <p>{{ $fixedReason }}</p>
        @endif
        @if ($canSubmitWithFile)
            <p><x-link :href="route('engineer.contracts.work-report-files.create', [$contract, WorkRecordDisplay::monthValue($month)])">現場指定のファイルで提出する</x-link></p>
        @endif
        @if ($outOfPeriod->isNotEmpty())
            <x-section heading="契約の期間外の稼働記録">
                <p>この契約の期間は {{ ContractDisplay::period($contract) }} です。次の記録は期間外です。期間外の記録が含まれている稼働報告は、確認を終えられません。</p>
                @foreach ($outOfPeriod as $record)
                    <p>
                        {{ WorkRecordDisplay::day($record->work_date) }} {{ WorkRecordDisplay::segmentInMonth($record, $today) }}
                        @if ($record->isInProgress())
                            <x-link :href="route('engineer.work-records.close.edit', $record)">作業終了を入れる</x-link>
                        @else
                            <x-link :href="route('engineer.work-records.edit', $record)">記録を直す</x-link>
                        @endif
                    </p>
                @endforeach
            </x-section>
        @endif
        <x-section heading="稼働記録">
            @if ($records->isEmpty())
                <x-empty-state>この月の稼働記録はありません。</x-empty-state>
            @else
                <x-card>
                    <x-stack>
                        <x-work-record-days :records="$records" :today="$today" :editable="$fixedReason === null" />
                    </x-stack>
                </x-card>
            @endif
        </x-section>
        <p><x-link :href="route('engineer.work-records.index', ['month' => WorkRecordDisplay::monthValue($month)])">「稼働」でこの月の記録を見る</x-link></p>
        <p><x-link :href="route('engineer.contracts.show', $contract)">契約へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
