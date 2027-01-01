{{--
    今月の稼働状況（work-record-and-report-design.md「6.1」、ui-and-screen-design.md「3.1」。ExecPlan 016 U3・039 U3）。エンジニアのホームで使う。
    契約（Contract::shownOnEngineerHome・withWorkReportIn で読んだもの）ごとに、今月の累計と月末見込み（提出済み・確認済みの月は合計だけ）を出す。
    契約が2件以上なら、どの契約の分か分かるよう案件名を添える。month-records は、契約の id ごとの、その月の区間。
    求め方の説明は、見込みを出す契約があるときに1回だけ出す
--}}
@props(['contracts', 'month', 'monthRecords'])
<x-section :heading="\App\View\WorkRecordDisplay::month($month).'の稼働状況'">
    <x-card>
        <x-stack>
            @foreach ($contracts as $contract)
                <div>
                    @if ($contracts->count() > 1)
                        <p class="font-semibold">{{ $contract->project->title }}</p>
                    @endif
                    @foreach (\App\View\WorkReportDisplay::monthTimes($contract, $month, $monthRecords->get($contract->id, collect())) as $time)
                        <p>{{ $time }}</p>
                    @endforeach
                </div>
            @endforeach
            @if ($contracts->contains(fn ($contract) => \App\View\WorkReportDisplay::contractFixedReason($contract) === null))
                <p>月末見込みは、最後に記録した日までのペースが月末まで続くとみなした時間です。平日は、契約の期間内の月曜から金曜を、祝日も含めて数えます。作業終了の無い区間は、累計にも見込みにも入りません。</p>
            @endif
        </x-stack>
    </x-card>
</x-section>
