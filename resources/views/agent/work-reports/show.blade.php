{{--
    エージェントとオーナーが、契約の1か月分の稼働記録と稼働報告を見て、確認するか差し戻す画面（ExecPlan 017 U3。work-record-and-report-design.md「5.5」）。
    提出前の月も見せる。日ごとの区間・合計・状態・履歴（日時・行った人・合計・コメント）と、契約の期間外の記録を出す。記録を変える操作と、
    エンジニア本人の画面へのリンクは置かない。確認済みを差戻しに戻せるのは、この画面だけ。
    現場指定のファイルで出した月には、報告の合計と稼働記録の合計を並べ、ファイルを取り出せるようにする。差し替える前のファイルは、履歴の提出ごとに出す
    （ExecPlan 022 U3。同「7」）。月の全部が契約の期間の外になった報告には、確認できない理由を出す（同 U4）。
    今の提出がファイルなら、クライアント担当者が取り出せるかと、取り出せる間は、差し戻す目安を出す。履歴のファイルには、担当者が取り出せないものに
    それを出す（ExecPlan 025 U2。同「7」）。確認のボタンを画面の下へ押し出さないよう、確認の下・差戻しの上に置く。
    操作は、記録が増えても狭い画面で送らずに押せるよう、記録の上に置く
--}}
@use('App\Http\Requests\ClientRequest')
@use('App\Http\Requests\ReviewWorkReportRequest')
@use('App\Models\WorkReportFile')
@use('App\View\ContractDisplay')
@use('App\View\WorkRecordDisplay')
@use('App\View\WorkReportDisplay')
@php($fileUrl = fn (WorkReportFile $file): string => route('agent.clients.contracts.work-reports.files.show', [$contract, WorkRecordDisplay::monthValue($month), $file]))
@php($heading = WorkRecordDisplay::month($month).'の稼働報告')
@php($clientFileAccess = WorkReportDisplay::clientFileAccess($report))
<x-layouts::app :title="$heading">
    <x-page :heading="$heading">
        <x-form-error :name="WorkRecordDisplay::RULE_ERROR" />
        <x-card>
            <x-description-list>
                <x-description-list.item term="案件">{{ $contract->project->title }}</x-description-list.item>
                <x-description-list.item term="クライアント">{{ $contract->project->client->name }}</x-description-list.item>
                <x-description-list.item term="エンジニア">{{ $contract->engineer->user->name }}</x-description-list.item>
                <x-description-list.item term="状態">{{ WorkReportDisplay::statusLabel($report) }}</x-description-list.item>
                <x-work-report-totals :report="$report" :records="$records" :file-url="$report?->file === null ? null : $fileUrl($report->file)" />
                @if ($report !== null)
                    <x-description-list.item term="提出日時">{{ WorkRecordDisplay::dateTime($report->submitted_at) }}</x-description-list.item>
                @endif
            </x-description-list>
        </x-card>
        @if ($isMonthOutOfPeriod)
            <p>この契約の期間は {{ ContractDisplay::period($contract) }} です。{{ WorkRecordDisplay::month($month) }}は全部の日が期間外なので、この稼働報告は確認できません。</p>
        @endif
        @if ($outOfPeriod->isNotEmpty())
            <x-section heading="契約の期間外の稼働記録">
                <p>この契約の期間は {{ ContractDisplay::period($contract) }} です。次の記録は期間外です。期間外の記録が含まれている稼働報告は、確認できません。</p>
                @foreach ($outOfPeriod as $record)
                    <p>{{ WorkRecordDisplay::day($record->work_date) }} {{ WorkRecordDisplay::segmentInMonth($record, $today) }}</p>
                @endforeach
            </x-section>
        @endif
        @if ($canConfirm)
            <form method="POST" action="{{ route('agent.clients.work-reports.confirm', $report) }}">
                @csrf
                <input type="hidden" name="{{ ReviewWorkReportRequest::OPENED_KEY }}" value="{{ $openedKey }}">
                <x-stack>
                    <p>確認すると、この月の合計が確定します。</p>
                    <x-button>確認する</x-button>
                </x-stack>
            </form>
        @endif
        @if ($clientFileAccess !== null)
            <p>{{ $clientFileAccess }}{{ $report->isFileAvailableToClient() ? '単価・ほかの案件・報告に要らない個人情報が書かれていれば、差し戻してください。' : '' }}</p>
        @endif
        @if ($canReturn)
            <x-section heading="差戻し">
                <form method="POST" action="{{ route('agent.clients.work-reports.return', $report) }}" novalidate>
                    @csrf
                    <input type="hidden" name="{{ ReviewWorkReportRequest::OPENED_KEY }}" value="{{ $openedKey }}">
                    <x-stack>
                        <p>{{ $isConfirmed ? '差し戻すと、この月の合計の確定が外れ、エンジニアが記録を直して再提出できるようになります。' : '差し戻すと、エンジニアが記録を直して再提出できるようになります。' }}コメントはエンジニアに表示されます。クライアント担当者には表示されません。</p>
                        <x-textarea name="comment" label="差戻しのコメント" :maxlength="ClientRequest::TEXT_MAX" required />
                        <x-button :variant="$canConfirm ? 'secondary' : 'primary'">差し戻す</x-button>
                    </x-stack>
                </form>
            </x-section>
        @endif
        <x-section heading="稼働記録">
            @if ($records->isEmpty())
                <x-empty-state>この月の稼働記録はありません。</x-empty-state>
            @else
                <x-card>
                    <x-stack>
                        <x-work-record-days :records="$records" :today="$today" :linked="false" />
                    </x-stack>
                </x-card>
            @endif
        </x-section>
        @if ($events->isNotEmpty())
            <x-section heading="履歴">
                @foreach ($events as $event)
                    <x-card>
                        <x-description-list>
                            <x-description-list.item term="操作">{{ $event->type->label() }}</x-description-list.item>
                            <x-description-list.item term="日時">{{ WorkRecordDisplay::dateTime($event->occurred_at) }}</x-description-list.item>
                            <x-description-list.item term="行った人">{{ $event->actedBy->name }}</x-description-list.item>
                            <x-description-list.item term="合計">{{ WorkRecordDisplay::duration($event->total_minutes) }}</x-description-list.item>
                            @if ($event->file !== null)
                                <x-description-list.item term="現場指定のファイル"><x-link :href="$fileUrl($event->file)">{{ $event->file->name }}</x-link></x-description-list.item>
                            @endif
                            @if ($event->comment !== null)
                                <x-description-list.item term="コメント" multiline>{{ $event->comment }}</x-description-list.item>
                            @endif
                        </x-description-list>
                        @if ($event->file !== null && WorkReportDisplay::isHiddenFromClient($report, $event->file))
                            <p>このファイルは、クライアント担当者は取り出せません。</p>
                        @endif
                    </x-card>
                @endforeach
            </x-section>
        @endif
        <p><x-link :href="route('agent.clients.contracts.show', $contract)">契約へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
