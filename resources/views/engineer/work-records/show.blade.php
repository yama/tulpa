{{--
    1件の稼働記録の画面（ExecPlan 015 U3。work-record-and-report-design.md「3.5」「4」、contract-work-record-design.md「3.5」）。
    今の値と、修正履歴（新しい順）を出す。履歴は見せるだけで、変える操作も消す操作も置かない。
    提出済み・確認済みの月の記録には、閉じる・直す入口の代わりに理由を出す（ExecPlan 016 U2）
--}}
@use('App\View\ContractDisplay')
@use('App\View\WorkRecordDisplay')
<x-layouts::app title="稼働記録">
    <x-page heading="稼働記録">
        <x-form-error :name="WorkRecordDisplay::RULE_ERROR" />
        <x-card>
            <x-description-list>
                <x-description-list.item term="日付">{{ WorkRecordDisplay::fullDay($record->work_date) }}</x-description-list.item>
                <x-description-list.item term="作業開始">{{ WorkRecordDisplay::time($record->start_time) }}</x-description-list.item>
                <x-description-list.item term="作業終了">{{ $record->end_time === null ? 'まだありません' : WorkRecordDisplay::time($record->end_time) }}</x-description-list.item>
                <x-description-list.item term="案件">{{ $record->contract->project->title }}</x-description-list.item>
                <x-description-list.item term="クライアント">{{ $record->contract->project->client->name }}</x-description-list.item>
                <x-description-list.item term="契約の期間">{{ ContractDisplay::period($record->contract) }}</x-description-list.item>
            </x-description-list>
        </x-card>
        @if ($fixedReason !== null)
            <p>{{ $fixedReason }}</p>
        @elseif ($record->isInProgress())
            <p><x-button-link :href="route('engineer.work-records.close.edit', $record)">作業終了を入れる</x-button-link></p>
        @else
            <p><x-button-link :href="route('engineer.work-records.edit', $record)">記録を直す</x-button-link></p>
        @endif
        <x-section heading="修正履歴">
            @forelse ($revisions as $revision)
                <x-card>
                    <x-description-list>
                        <x-description-list.item term="修正日時">{{ WorkRecordDisplay::dateTime($revision->created_at) }}</x-description-list.item>
                        <x-description-list.item term="修正者">{{ $revision->changedBy->name }}</x-description-list.item>
                        <x-description-list.item term="修正前">
                            <p>日付 {{ WorkRecordDisplay::fullDay($revision->previous_work_date) }}</p>
                            <p>契約 {{ WorkRecordDisplay::contractName($revision->previousContract) }}</p>
                            <p>作業開始 {{ WorkRecordDisplay::time($revision->previous_start_time) }}</p>
                            <p>作業終了 {{ WorkRecordDisplay::time($revision->previous_end_time) }}</p>
                        </x-description-list.item>
                        <x-description-list.item term="修正後">
                            <p>日付 {{ WorkRecordDisplay::fullDay($revision->new_work_date) }}</p>
                            <p>契約 {{ WorkRecordDisplay::contractName($revision->newContract) }}</p>
                            <p>作業開始 {{ WorkRecordDisplay::time($revision->new_start_time) }}</p>
                            <p>作業終了 {{ WorkRecordDisplay::time($revision->new_end_time) }}</p>
                        </x-description-list.item>
                        <x-description-list.item term="修正理由" multiline>{{ $revision->reason }}</x-description-list.item>
                    </x-description-list>
                </x-card>
            @empty
                <x-empty-state>修正履歴はありません。</x-empty-state>
            @endforelse
        </x-section>
        <x-work-record-notes />
        <p><x-link :href="route('engineer.work-records.index', ['month' => WorkRecordDisplay::monthValue($record->work_date)])">稼働へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
