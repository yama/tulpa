{{--
    提出済み・確認済みの月の記録を、閉じる・直す画面の URL で開いたときの画面（ExecPlan 016 U2。work-record-and-report-design.md「5.4」）。
    見出しは開いた画面のまま、欄の代わりに理由を出す。送信が同じ理由で拒否されて戻ったときは、誤りの表示だけにして同じ文を重ねない
--}}
@use('App\View\WorkRecordDisplay')
<x-layouts::app :title="$heading">
    <x-page :heading="$heading">
        <x-form-error :name="WorkRecordDisplay::RULE_ERROR" />
        @if ($errors->first(WorkRecordDisplay::RULE_ERROR) !== $reason)
            <p>{{ $reason }}</p>
        @endif
        <x-card>
            <x-description-list>
                <x-description-list.item term="案件">{{ $record->contract->project->title }}</x-description-list.item>
                <x-description-list.item term="クライアント">{{ $record->contract->project->client->name }}</x-description-list.item>
                <x-description-list.item term="日付">{{ WorkRecordDisplay::fullDay($record->work_date) }}</x-description-list.item>
                <x-description-list.item term="作業開始">{{ WorkRecordDisplay::time($record->start_time) }}</x-description-list.item>
                <x-description-list.item term="作業終了">{{ $record->end_time === null ? 'まだありません' : WorkRecordDisplay::time($record->end_time) }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p><x-link :href="route('engineer.work-records.show', $record)">稼働記録へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
