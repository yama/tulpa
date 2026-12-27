{{--
    エンジニアのホーム（ExecPlan 013 U3・U4。requirements.md「5.2.1」、work-record-and-report-design.md「3.1」「3.2」「3.5」）。
    契約ごとに今日の区間と合計を出す。契約が1件なら状態に合うボタンを、2件以上ならボタンの代わりに契約を選ぶ画面へのリンクを出す
    （どれかが作業中なら作業終了、ほかは作業開始）。
    今月の稼働報告が提出済み・確認済みの契約は、ボタンにもリンクにも数えない（ExecPlan 016 U2）。
    今月の累計と月末見込みは、契約ごとの今日の記録とボタンの下に出す（ExecPlan 016 U3）。
    差し戻された稼働報告は、契約が稼働中でなくても、いちばん上に1件1行で出す。無ければ、差戻しに触れない（ExecPlan 017 U2）。
    リンクは、契約が増えても狭い画面で送らずに押せるよう、記録の上に置く
--}}
<x-layouts::app title="ホーム">
    <x-page heading="ホーム">
        <x-form-error :name="\App\View\WorkRecordDisplay::RULE_ERROR" />
        @if ($returnedReports->isNotEmpty())
            <x-section heading="差し戻された稼働報告">
                @foreach ($returnedReports as $report)
                    <p>
                        <x-link :href="route('engineer.contracts.work-reports.show', [$report->contract_id, \App\View\WorkRecordDisplay::monthValue($report->target_month)])">{{ \App\View\WorkRecordDisplay::month($report->target_month) }}の稼働報告</x-link>
                        {{ \App\View\WorkRecordDisplay::contractName($report->contract) }}
                    </p>
                @endforeach
            </x-section>
        @endif
        @if ($contracts->isEmpty())
            <x-empty-state>稼働中の契約がありません。</x-empty-state>
        @else
            @php($recordable = $contracts->filter(fn ($contract) => \App\View\WorkReportDisplay::contractFixedReason($contract) === null))
            @if ($contracts->count() > 1 && $recordable->isNotEmpty())
                <p>
                    @if ($recordable->contains(\App\View\WorkRecordDisplay::isInProgress(...)))
                        <x-button-link :href="route('engineer.work-records.end.create')">作業終了</x-button-link>
                    @else
                        <x-button-link :href="route('engineer.work-records.start.create')">作業開始</x-button-link>
                    @endif
                </p>
            @endif
            <x-today-work-records :contracts="$contracts" :buttons="$contracts->count() === 1" :month="$month" :month-records="$monthRecords" />
        @endif
    </x-page>
</x-layouts::app>
