{{-- 確認待ちの稼働報告（reports）を、提出の古い順に全件（ExecPlan 017 U3・039 U1）。見出しは agent/dashboard が出す --}}
@use('App\View\WorkRecordDisplay')
<p>全部で{{ $reports->count() }}件です。</p>
<x-table wide :headings="['対象月', '案件', 'クライアント', 'エンジニア', '合計', '提出日時']">
    @foreach ($reports as $report)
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
