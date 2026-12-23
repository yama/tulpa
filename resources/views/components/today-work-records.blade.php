{{--
    今日の稼働記録（ExecPlan 013 U3・U4。work-record-and-report-design.md「3.1」「3.5」）。ホームと、契約を選ぶ画面で使う。
    契約（Contract::shownOnEngineerHome・withWorkRecordsOn・withWorkReportIn で読んだもの）ごとに、案件名・クライアント名・今日の区間と合計を出す。
    buttons を付けると、契約ごとに状態に合うボタン（作業中なら作業終了、ほかは作業開始）も出す。
    今月の稼働報告が提出済み・確認済みの契約には、ボタンの代わりに理由を、buttons が無くても出す（ExecPlan 016 U2）。
    month と month-records（契約の id ごとの、その月の区間）を渡すと、契約ごとの今月の累計・月末見込みと、求め方の説明も出す（ExecPlan 016 U3。ホームだけ）。
    ボタンを狭い画面で送らずに押せるよう、ボタンの下に置く。
    時刻の説明（work-record-notes）と、後から入れるための「稼働」へのリンクを添え、記録の催促や警告と、契約の条件（単価など）は出さない
--}}
@props(['contracts', 'buttons' => false, 'month' => null, 'monthRecords' => null])
<x-section heading="今日の稼働記録">
    <x-card>
        <x-stack>
            @foreach ($contracts as $contract)
                @if (! $loop->first)
                    <hr>
                @endif
                <x-description-list>
                    <x-description-list.item term="案件">{{ $contract->project->title }}</x-description-list.item>
                    <x-description-list.item term="クライアント">{{ $contract->project->client->name }}</x-description-list.item>
                    <x-description-list.item term="作業開始〜作業終了">
                        @forelse ($contract->workRecords as $record)
                            <p>{{ \App\View\WorkRecordDisplay::segment($record) }}</p>
                        @empty
                            まだ記録がありません
                        @endforelse
                    </x-description-list.item>
                    @if ($contract->workRecords->isNotEmpty())
                        <x-description-list.item term="合計">{{ \App\View\WorkRecordDisplay::total($contract->workRecords) }}</x-description-list.item>
                    @endif
                </x-description-list>
                @php($fixedReason = \App\View\WorkReportDisplay::contractFixedReason($contract))
                @if ($fixedReason !== null)
                    <p>{{ $fixedReason }}</p>
                @elseif ($buttons)
                    @if (\App\View\WorkRecordDisplay::isInProgress($contract))
                        <form method="POST" action="{{ route('engineer.work-records.end.store', $contract) }}">
                            @csrf
                            <x-button>作業終了</x-button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('engineer.work-records.start.store', $contract) }}">
                            @csrf
                            <x-button>作業開始</x-button>
                        </form>
                    @endif
                @endif
                @if ($monthRecords !== null)
                    <div>
                        @foreach (\App\View\WorkReportDisplay::monthTimes($contract, $month, $monthRecords->get($contract->id, collect())) as $time)
                            <p>{{ $time }}</p>
                        @endforeach
                    </div>
                @endif
            @endforeach
            @if ($monthRecords !== null && $contracts->contains(fn ($contract) => \App\View\WorkReportDisplay::contractFixedReason($contract) === null))
                <p>月末見込みは、最後に記録した日までのペースが月末まで続くとみなした時間です。平日は、契約の期間内の月曜から金曜を、祝日も含めて数えます。作業終了の無い区間は、累計にも見込みにも入りません。</p>
            @endif
            <x-work-record-notes />
            <p><x-link :href="route('engineer.work-records.index')">「稼働」で過去の日の記録を入れる</x-link></p>
        </x-stack>
    </x-card>
</x-section>
