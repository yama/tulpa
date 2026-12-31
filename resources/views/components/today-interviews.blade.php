{{--
    今日の面談（ExecPlan 038 U4。ui-and-screen-design.md「3.2」）。面談の時刻の早い順に、担当者とリマインダーの結果を出し、氏名から詳細へ進む。
    today は App\View\TodayInterviews。1人も居なければ何も出さない。時刻を過ぎたことは、文でも色でも示さない
--}}
@props(['today'])
@use('App\View\AgentDisplay')
@use('App\View\EngineerLeadDisplay')
@if (! $today->isEmpty())
    <x-section :heading="EngineerLeadDisplay::TODAY_INTERVIEWS">
        <p>全部で{{ $today->count }}人です。{{ $today->count > $today->leads->count() ? "時刻の早い順に{$today->leads->count()}人を出しています。" : '' }}</p>
        <x-table wide :headings="['時刻', '氏名', '担当者', 'リマインダー']">
            @foreach ($today->leads as $lead)
                <tr>
                    <td>{{ $lead->interview_scheduled_at?->format('H:i') }}</td>
                    <td><x-link :href="route('agent.engineers.leads.show', $lead)">{{ $lead->name }}</x-link></td>
                    <td>{{ $lead->assignedAgent === null ? EngineerLeadDisplay::UNASSIGNED : AgentDisplay::name($lead->assignedAgent) }}</td>
                    <td><x-wrapped-text>{{ EngineerLeadDisplay::reminderResult($lead) }}</x-wrapped-text></td>
                </tr>
            @endforeach
        </x-table>
    </x-section>
@endif
