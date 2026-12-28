{{--
    年間カレンダーの1か月（ExecPlan 019 U1・U2）。月の見出しは「稼働」のその月へのリンク。営業日数・標準稼働時間（目安）と、月曜から始まる日の表、祝日・休日の名前を出す。
    month は App\Services\CalendarMonth。reflects-holidays が false なら（祝日の一覧に無い年）、数字に未反映だと添える。
    - 土日は列の見出し、祝日・休日は「祝」の字で分かる。地の色は補助で、色だけでは伝えない
    - 狭い画面のマスに名前は入らないので、見える名前は表の下に並べる。マスには、読み上げのためだけに名前を入れる
    - 稼働記録のある日は「記録」の字で示す。記録の無い日には何も出さない（法務ガードレール「4.2」）
--}}
@props(['month', 'reflectsHolidays'])
@use('App\View\WorkRecordDisplay')
@php($holidays = $month->holidays())
<div class="card bg-base-200">
    <div class="card-body gap-3 p-4">
        <h3 class="text-lg font-semibold"><x-link :href="route('engineer.work-records.index', ['month' => WorkRecordDisplay::monthValue($month->days[0]->date)])">{{ $month->days[0]->date->month }}月</x-link></h3>
        <dl class="flex flex-col gap-1">
            <div class="flex flex-wrap gap-x-2">
                <dt>営業日数</dt>
                <dd class="font-semibold">{{ $month->businessDays() }}日{{ $reflectsHolidays ? '' : '（祝日は未反映）' }}</dd>
            </div>
            <div class="flex flex-wrap gap-x-2">
                <dt>標準稼働時間（目安）</dt>
                <dd class="font-semibold">{{ $month->standardHours() }}時間{{ $reflectsHolidays ? '' : '（祝日は未反映）' }}</dd>
            </div>
        </dl>
        <table class="w-full table-fixed text-center">
            <caption class="sr-only">{{ $month->days[0]->date->month }}月の日</caption>
            <thead>
                <tr>
                    @foreach (WorkRecordDisplay::WEEKDAYS_FROM_MONDAY as $weekday)
                        <th scope="col" class="font-normal">{{ $weekday }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($month->weeks() as $week)
                    <tr>
                        @foreach ($week as $day)
                            @if ($day === null)
                                <td></td>
                            @else
                                <td @class(['h-12 border border-base-200 align-top', 'bg-base-300' => ! $day->isBusinessDay()])>
                                    <div class="flex flex-col items-center">
                                        <span>{{ $day->date->day }}</span>
                                        @if ($day->holidayName !== null)
                                            <span class="text-xs font-semibold">祝 <span class="sr-only">{{ $day->holidayName }}</span></span>
                                        @endif
                                        @if ($day->hasRecord)
                                            <span class="text-xs font-semibold">記録</span>
                                        @endif
                                    </div>
                                </td>
                            @endif
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if ($holidays !== [])
            <div class="flex flex-col gap-1">
                <p>祝日・休日（表の「祝」）</p>
                <ul class="flex flex-col gap-1">
                    @foreach ($holidays as $holiday)
                        <li>{{ WorkRecordDisplay::day($holiday->date) }} {{ $holiday->holidayName }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    </div>
</div>
