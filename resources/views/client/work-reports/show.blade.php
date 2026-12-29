{{--
    クライアント担当者が稼働報告1件を見て、確認するか、コメントを付けて差し戻す画面（ExecPlan 017 U1。work-record-and-report-design.md「5.5」「6.2」）。
    現場指定のファイルは、取り出せるとき（canDownloadFile）だけ名前とリンクを出す。前の提出がファイルの差戻しの間（isFileWithheld）は、取り出せない
    ことだけを出し、名前は出さない。稼働記録の和の報告では、ファイルに触れない（ExecPlan 025 U1。同「7」）。
    日ごとの記録・稼働記録の合計・契約の条件は出さない。期間外の記録があって確認できないときも、どの記録かは出さない。
    コメントは自社の担当者が書いたものだけで、書いた人の氏名は出さない（access-control-and-roles.md「4」の補足）
--}}
@use('App\Actions\ConfirmWorkReport')
@use('App\Http\Requests\ClientRequest')
@use('App\Http\Requests\ReviewWorkReportRequest')
@use('App\View\WorkRecordDisplay')
@use('App\View\WorkReportDisplay')
@php($heading = WorkRecordDisplay::month($report->target_month).'の稼働報告')
<x-layouts::app :title="$heading">
    <x-page :heading="$heading">
        <x-form-error :name="WorkRecordDisplay::RULE_ERROR" />
        <x-card>
            <x-description-list>
                <x-description-list.item term="案件">{{ $report->contract->project->title }}</x-description-list.item>
                <x-description-list.item term="エンジニア">{{ $report->contract->engineer->user->name }}</x-description-list.item>
                <x-description-list.item term="対象月">{{ WorkRecordDisplay::month($report->target_month) }}</x-description-list.item>
                <x-description-list.item term="状態">{{ WorkReportDisplay::clientStatusLabel($report) }}</x-description-list.item>
                <x-description-list.item term="月の合計">{{ WorkRecordDisplay::duration($report->total_minutes) }}</x-description-list.item>
                @if ($canDownloadFile)
                    <x-description-list.item term="現場指定のファイル">
                        <p><x-link :href="route('client.work-reports.file', $report)">{{ $report->file->name }}</x-link></p>
                        <p>月の合計を確かめるためのファイルです。確定するのは、この画面の月の合計です。</p>
                    </x-description-list.item>
                @elseif ($isFileWithheld)
                    <x-description-list.item term="現場指定のファイル">稼働報告が出し直されるまで、取り出せません。</x-description-list.item>
                @endif
                <x-description-list.item term="提出日時">{{ WorkRecordDisplay::dateTime($report->submitted_at) }}</x-description-list.item>
            </x-description-list>
        </x-card>
        @if ($isOutOfPeriod && $errors->first(WorkRecordDisplay::RULE_ERROR) !== ConfirmWorkReport::OUT_OF_PERIOD)
            <p>{{ ConfirmWorkReport::OUT_OF_PERIOD }}</p>
        @endif
        @if ($canConfirm)
            <form method="POST" action="{{ route('client.work-reports.confirm', $report) }}">
                @csrf
                <input type="hidden" name="{{ ReviewWorkReportRequest::OPENED_KEY }}" value="{{ $openedKey }}">
                <x-stack>
                    <p>確認すると、この月の合計が確定します。確認した後は、この画面から差し戻せません。</p>
                    <x-button>確認する</x-button>
                </x-stack>
            </form>
        @endif
        @if ($canReturn)
            <x-section heading="差戻し">
                <form method="POST" action="{{ route('client.work-reports.return', $report) }}" novalidate>
                    @csrf
                    <input type="hidden" name="{{ ReviewWorkReportRequest::OPENED_KEY }}" value="{{ $openedKey }}">
                    <x-stack>
                        <p>対象月や合計など、報告の内容が合わないときは、その点をコメントに書いて差し戻せます。</p>
                        <x-textarea name="comment" label="差戻しのコメント" :maxlength="ClientRequest::TEXT_MAX" required />
                        <x-button :variant="$canConfirm ? 'secondary' : 'primary'">差し戻す</x-button>
                    </x-stack>
                </form>
            </x-section>
        @endif
        @if ($comments->isNotEmpty())
            <x-section heading="これまでの差戻しのコメント">
                <x-card>
                    <x-description-list>
                        @foreach ($comments as $event)
                            <x-description-list.item :term="WorkRecordDisplay::dateTime($event->occurred_at)" multiline>{{ $event->comment }}</x-description-list.item>
                        @endforeach
                    </x-description-list>
                </x-card>
            </x-section>
        @endif
        <p><x-link :href="route('client.dashboard')">稼働報告の一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
