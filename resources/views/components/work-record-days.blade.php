{{--
    1つの契約の1か月分の記録を、日ごとの区間と合計、週ごとの合計で出す（ExecPlan 015 U1、016 U1）。「稼働」と稼働報告の画面で使う。
    作業終了の無い区間はそのまま示して、作業終了を入れる画面へのリンクを添え、催促しない。終わった区間の時刻は、その記録の画面
    （修正履歴と、直す画面への入口）へのリンクにする。
    editable を false にすると（提出済み・確認済みの月）、作業終了を入れるリンクを出さない。
    linked を false にすると（エージェント用の画面）、エンジニア本人だけが開ける画面へのリンクをどれも出さず、時刻だけを出す（ExecPlan 017 U3）
--}}
@props(['records', 'today', 'editable' => true, 'linked' => true])
@use('App\View\WorkRecordDisplay')
<x-description-list>
    @foreach (WorkRecordDisplay::byDay($records) as $dayRecords)
        <x-description-list.item :term="WorkRecordDisplay::day($dayRecords->first()->work_date)">
            @foreach ($dayRecords as $record)
                <p>
                    @if ($record->isInProgress())
                        {{ WorkRecordDisplay::segmentInMonth($record, $today) }}
                        @if ($linked && $editable)
                            <x-link :href="route('engineer.work-records.close.edit', $record)">作業終了を入れる</x-link>
                        @endif
                    @elseif (! $linked)
                        {{ WorkRecordDisplay::segment($record) }}
                    @else
                        <x-link :href="route('engineer.work-records.show', $record)">{{ WorkRecordDisplay::segment($record) }}</x-link>
                    @endif
                </p>
            @endforeach
            <p>合計 {{ WorkRecordDisplay::total($dayRecords, WorkRecordDisplay::NOT_ENDED) }}</p>
        </x-description-list.item>
    @endforeach
</x-description-list>
@foreach (WorkRecordDisplay::byWeek($records) as $week => $weekRecords)
    <p>{{ $week }}の週の合計 {{ WorkRecordDisplay::total($weekRecords, WorkRecordDisplay::NOT_ENDED) }}</p>
@endforeach
