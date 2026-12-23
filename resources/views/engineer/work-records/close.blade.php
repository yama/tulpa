{{--
    作業終了の無い区間に、作業終了だけを入れて閉じる画面（ExecPlan 015 U2。work-record-and-report-design.md「3.5」「3.6」）。
    日付・契約・作業開始は示すだけで、変えさせない。理由は求めない。催促や警告は出さない
--}}
@use('App\View\WorkRecordDisplay')
<x-layouts::app title="作業終了を入れる">
    <x-page heading="作業終了を入れる">
        <x-form-error :name="WorkRecordDisplay::RULE_ERROR" />
        <x-card>
            <x-description-list>
                <x-description-list.item term="案件">{{ $record->contract->project->title }}</x-description-list.item>
                <x-description-list.item term="クライアント">{{ $record->contract->project->client->name }}</x-description-list.item>
                <x-description-list.item term="日付">{{ WorkRecordDisplay::day($record->work_date) }}</x-description-list.item>
                <x-description-list.item term="作業開始">{{ WorkRecordDisplay::time($record->start_time) }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <form method="POST" action="{{ route('engineer.work-records.close.update', $record) }}" novalidate>
            @csrf
            @method('PUT')
            <x-stack>
                <x-input name="end_time" label="作業終了" type="time" required />
                <x-button>作業終了を記録する</x-button>
            </x-stack>
        </form>
        <p>日をまたぐ作業は、この区間を23:59までにし、翌日の分を0:00から手動入力で足します。</p>
        <x-work-record-notes />
        <p><x-link :href="route('engineer.work-records.index', ['month' => WorkRecordDisplay::monthValue($record->work_date)])">稼働へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
