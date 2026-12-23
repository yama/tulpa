{{--
    作業開始・作業終了を記録する契約を選ぶ画面（ExecPlan 013 U4。work-record-and-report-design.md「3.2」）。
    出す契約と見出しはコントローラーが決める。ボタンを押した後は、結果にかかわらずホームへ戻る
--}}
<x-layouts::app :title="$heading">
    <x-page :heading="$heading">
        @if ($contracts->isEmpty())
            <x-empty-state>{{ $empty }}</x-empty-state>
        @else
            @if ($contracts->contains(fn ($contract) => \App\View\WorkReportDisplay::contractFixedReason($contract) === null))
                <p>記録する契約を選んでください。</p>
            @endif
            <x-today-work-records :contracts="$contracts" buttons />
        @endif
        <p><x-link :href="route('engineer.dashboard')">ホームへ戻る</x-link></p>
    </x-page>
</x-layouts::app>
