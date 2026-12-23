{{--
    1つの契約の1か月分の記録を、日ごとの区間と合計、週ごとの合計で出す（ExecPlan 015 U1、016 U1）。「稼働」と稼働報告の画面で使う。
    作業終了の無い区間はそのまま示して、作業終了を入れる画面へのリンクを添え、催促しない。終わった区間の時刻は、その記録の画面
    （修正履歴と、直す画面への入口）へのリンクにする
--}}
@props(['records', 'today'])
@use('App\View\WorkRecordDisplay')
<x-description-list>
    @foreach (WorkRecordDisplay::byDay($records) as $dayRecords)
        <x-description-list.item :term="WorkRecordDisplay::day($dayRecords->first()->work_date)">
            @foreach ($dayRecords as $record)
                <p>
                    @if ($record->isInProgress())
                        {{ WorkRecordDisplay::segmentInMonth($record, $today) }}
                        <x-link :href="route('engineer.work-records.close.edit', $record)">作業終了を入れる</x-link>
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
