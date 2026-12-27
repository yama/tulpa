{{--
    エージェントとオーナーの入口（requirements.md「5.3.1」、ui-and-screen-design.md「3.2」）。対応が要るものだけを出す。今は確認待ちの稼働報告を、
    提出の古い順に出す（ExecPlan 017 U3。初回連絡の項目は M3）。1件も無ければ「今日は対応不要です」だけを出す
--}}
@use('App\View\WorkRecordDisplay')
<x-layouts::app title="ダッシュボード">
    <x-page heading="ダッシュボード">
        @if ($waiting->isEmpty())
            <x-empty-state>今日は対応不要です</x-empty-state>
        @else
            <x-section heading="確認待ちの稼働報告">
                <x-table wide :headings="['対象月', '案件', 'クライアント', 'エンジニア', '合計', '提出日時']">
                    @foreach ($waiting as $report)
                        <tr>
                            <td><x-link :href="route('agent.clients.contracts.work-reports.show', [$report->contract_id, WorkRecordDisplay::monthValue($report->target_month)])">{{ WorkRecordDisplay::month($report->target_month) }}</x-link></td>
                            <td>{{ $report->contract->project->title }}</td>
                            <td>{{ $report->contract->project->client->name }}</td>
                            <td>{{ $report->contract->engineer->user->name }}</td>
                            <td>{{ WorkRecordDisplay::duration($report->total_minutes) }}</td>
                            <td>{{ WorkRecordDisplay::dateTime($report->submitted_at) }}</td>
                        </tr>
                    @endforeach
                </x-table>
            </x-section>
        @endif
    </x-page>
</x-layouts::app>
