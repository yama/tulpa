{{--
    稼働記録の手動入力（ExecPlan 015 U1。work-record-and-report-design.md「3.6」）。区間を1件ずつ足す。規則は操作が確かめる。
    説明は、狭い画面でも欄とボタンが先に見えるよう、フォームの下に置く
--}}
<x-layouts::app title="手動入力">
    <x-page heading="手動入力">
        <x-form-error :name="\App\View\WorkRecordDisplay::RULE_ERROR" />
        @if ($contracts->isEmpty())
            <x-empty-state>稼働記録を付けられる契約がありません。</x-empty-state>
        @else
            <form method="POST" action="{{ route('engineer.work-records.store') }}" novalidate>
                @csrf
                <x-stack>
                    <x-select name="contract_id" label="契約" :options="\App\View\WorkRecordDisplay::contractOptions($contracts)" placeholder="選んでください" required />
                    <x-input name="work_date" label="日付" type="date" required />
                    <x-input name="start_time" label="作業開始" type="time" required />
                    <x-input name="end_time" label="作業終了" type="time" required />
                    <x-button>記録を足す</x-button>
                </x-stack>
            </form>
            <p>日をまたぐ作業は、当日を23:59まで、翌日を0:00からに分けて入れます。</p>
            <x-work-record-notes />
        @endif
        <p><x-link :href="route('engineer.work-records.index')">稼働へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
