{{--
    稼働報告の一覧。クライアント担当者の入口（ui-and-screen-design.md「5.3」。ExecPlan 017 U1。work-record-and-report-design.md「6.2」）。
    確認待ちを先に、ほかと分けて並べる。出すのは、案件名・エンジニアの氏名・対象月・状態・合計・提出日時だけ。
    自社の報告が1件も無ければ、見出しごと1つの枠にして、ここに何が並ぶかを伝える（ExecPlan 039 U4。ClientContact の無い人も同じ）
--}}
@use('App\View\WorkRecordDisplay')
@use('App\View\WorkReportDisplay')
<x-layouts::app title="稼働報告">
    <x-page heading="稼働報告">
        @if ($waiting->isEmpty() && $others->isEmpty())
            <x-empty-state>稼働報告はまだありません。エンジニアが月の稼働報告を提出すると、ここに並びます。</x-empty-state>
        @else
            @foreach ([
                ['確認待ち', $waiting, '確認待ちの稼働報告はありません。'],
                ['差戻し・確認済み', $others, '差戻し・確認済みの稼働報告はありません。'],
            ] as [$heading, $reports, $empty])
                <x-section :heading="$heading">
                    <x-table wide :headings="['対象月', '案件', 'エンジニア', '状態', '合計', '提出日時']" :empty="$empty">
                        @foreach ($reports as $report)
                            <tr>
                                <td><x-link :href="route('client.work-reports.show', $report)">{{ WorkRecordDisplay::month($report->target_month) }}</x-link></td>
                                <td>{{ $report->contract->project->title }}</td>
                                <td>{{ $report->contract->engineer->user->name }}</td>
                                <td>{{ WorkReportDisplay::clientStatusLabel($report) }}</td>
                                <td>{{ WorkRecordDisplay::duration($report->total_minutes) }}</td>
                                <td>{{ WorkRecordDisplay::dateTime($report->submitted_at) }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                </x-section>
            @endforeach
        @endif
    </x-page>
</x-layouts::app>
