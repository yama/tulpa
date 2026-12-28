{{--
    年間カレンダー（ExecPlan 019 U1・U2。work-record-and-report-design.md「6.3」）。選んだ年の1月から12月までを <x-calendar-month> で並べる。
    数字は暦から計算した目安で、稼働の指示・義務に読ませない（legal-guardrails-for-outsourcing.md「4.2」）。そのことと計算の仕方を、月の並びの前に書く
--}}
@use('App\Services\CalendarMonth')
<x-layouts::app title="年間カレンダー">
    <x-page heading="年間カレンダー">
        <x-section :heading="$year.'年'">
            @if ($previousYear !== null)
                <p><x-link :href="route('engineer.work-records.calendar', ['year' => $previousYear])">前の年（{{ $previousYear }}年）</x-link></p>
            @endif
            @if ($nextYear !== null)
                <p><x-link :href="route('engineer.work-records.calendar', ['year' => $nextYear])">次の年（{{ $nextYear }}年）</x-link></p>
            @endif
            <p>営業日数は、月曜から金曜のうち、祝日・休日（振替休日と国民の休日を含む）を除いた日数です。年末年始や会社の休業日は引いていません。</p>
            <p>標準稼働時間は、営業日数×{{ CalendarMonth::HOURS_PER_BUSINESS_DAY }}時間で計算した目安です。契約の条件ではなく、稼働する日や時間を決めるものでもありません。</p>
            <p>どちらも、契約の期間によらない月全体の数字です。</p>
            @unless ($reflectsHolidays)
                <p>ただし、{{ $year }}年の祝日は未反映です。この年の営業日数と標準稼働時間は、土日だけを除いた数字で、祝日・休日は引いていません。</p>
            @endunless
            <p>表の「記録」は、稼働記録のある日です。月の見出しを押すと、その月の稼働記録へ進めます。</p>
            <x-calendar-months>
                @foreach ($months as $month)
                    <x-calendar-month :month="$month" :reflects-holidays="$reflectsHolidays" />
                @endforeach
            </x-calendar-months>
            <p>祝日の出典: <x-link href="https://www8.cao.go.jp/chosei/shukujitsu/gaiyou.html">「国民の祝日について」（内閣府）</x-link> <x-link href="https://www.digital.go.jp/resources/open_data/public_data_license_v1.0">PDL1.0</x-link></p>
            <p>公開されている祝日の一覧の文字コードと改行を、Tulpa が変えて使っています。</p>
        </x-section>
    </x-page>
</x-layouts::app>
