{{--
    初回連絡が未実施の登録者（leads）を、登録の古い順に。count は全員の数（ExecPlan 028 U3）。受付完了メールを送れなかったことは、氏名の下に添える
    （ExecPlan 033 U3）。見出しは agent/dashboard が出す
--}}
@use('App\View\AgentDisplay')
@use('App\View\EngineerLeadDisplay')
<p>全部で{{ $count }}人です。{{ $count > $leads->count() ? "登録の古い順に{$leads->count()}人を出しています。" : '' }}<x-link :href="route('agent.engineers.index')">エンジニアの一覧を見る</x-link></p>
<x-table wide :headings="['氏名', '登録日時', '担当者']">
    @foreach ($leads as $lead)
        <tr>
            <td>
                <x-link :href="route('agent.engineers.leads.show', $lead)">{{ $lead->name }}</x-link>
                @if ($lead->latestAcknowledgement?->isUndelivered())
                    <x-wrapped-text>{{ EngineerLeadDisplay::undeliveredAcknowledgement($lead->latestAcknowledgement) }}</x-wrapped-text>
                @endif
            </td>
            <td><x-one-line>{{ EngineerLeadDisplay::dateTime($lead->created_at) }}</x-one-line></td>
            <td>{{ $lead->assignedAgent === null ? EngineerLeadDisplay::UNASSIGNED : AgentDisplay::name($lead->assignedAgent) }}</td>
        </tr>
    @endforeach
</x-table>
