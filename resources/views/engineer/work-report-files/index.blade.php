{{--
    現場指定のファイルで稼働報告を提出する月を選ぶ画面（ExecPlan 022 U1。work-record-and-report-design.md「7」）。months は新しい順で、
    稼働記録の無い月も出す。提出済みと確認済みの月は、状態だけを出してリンクにしない
--}}
@use('App\View\ContractDisplay')
@use('App\View\WorkRecordDisplay')
@use('App\View\WorkReportDisplay')
<x-layouts::app title="現場指定のファイルで提出する月">
    <x-page heading="現場指定のファイルで提出する月">
        <p>{{ ContractDisplay::projectHeading($contract) }}（{{ ContractDisplay::period($contract) }}）</p>
        <p>クライアントが決めた様式の PDF か Excel を添えて、稼働報告を提出します。</p>
        <x-table :headings="['対象月', '状態']" empty="提出できる月はまだありません。">
            @foreach ($months as $month)
                @php($report = $reports->get(WorkRecordDisplay::monthValue($month)))
                <tr>
                    <td>
                        @if (WorkReportDisplay::fixedReason($report) === null)
                            <x-link :href="route('engineer.contracts.work-report-files.create', [$contract, WorkRecordDisplay::monthValue($month)])">{{ WorkRecordDisplay::month($month) }}</x-link>
                        @else
                            {{ WorkRecordDisplay::month($month) }}
                        @endif
                    </td>
                    <td>{{ WorkReportDisplay::statusLabel($report) }}</td>
                </tr>
            @endforeach
        </x-table>
        <p><x-link :href="route('engineer.contracts.show', $contract)">契約へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
