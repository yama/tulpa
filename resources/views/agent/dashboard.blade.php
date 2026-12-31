{{--
    エージェントとオーナーの入口（requirements.md「5.3.1」、ui-and-screen-design.md「3.2」）。対応が要るものだけを出す。確認待ちの稼働報告を
    提出の古い順に（ExecPlan 017 U3）、初回連絡が未実施の登録者を登録の古い順に、受付かファイルの受け取りが上限で止まっていれば
    そのことを出す（ExecPlan 028 U3、031 U4）。いちばん新しい新規登録の通知を送れなかったことと、登録者の行に受付完了メールを送れなかったことも
    出す（ExecPlan 033 U3）。面談が今日の人は、停止と失敗の知らせの次に出す（ExecPlan 038 U4）。
    どれも無ければ「今日は対応不要です」だけを出す
--}}
@use('App\Actions\RegisterEngineerLead')
@use('App\View\AgentDisplay')
@use('App\View\EngineerLeadDisplay')
@use('App\View\WorkRecordDisplay')
<x-layouts::app title="ダッシュボード">
    <x-page heading="ダッシュボード">
        @if ($todayInterviews->isEmpty() && $waiting->isEmpty() && $leads->isEmpty() && ! $isRegistrationFull && ! $isRegistrationFileFull && $undeliveredNotice === null)
            <x-empty-state>今日は対応不要です</x-empty-state>
        @endif
        @if ($isRegistrationFull)
            <x-section heading="登録フォームの受付">
                <p>受付が止まっています。直近の24時間の登録が、上限の{{ RegisterEngineerLead::DAILY_LIMIT }}件に達しました。{{ RegisterEngineerLead::DAILY_LIMIT }}件より少なくなると、また受け付けます。</p>
            </x-section>
        @endif
        @if ($isRegistrationFileFull)
            <x-section heading="登録フォームのファイル">
                @include('agent.engineers.leads.registration-file-full')
                <p><x-link :href="route('agent.engineers.index')">エンジニアの一覧を開く</x-link></p>
            </x-section>
        @endif
        @if ($undeliveredNotice !== null)
            <x-section heading="新規登録の通知">
                <p>{{ EngineerLeadDisplay::dateTime($undeliveredNotice->recorded_at) }} の登録の通知を、共有アドレスへ送れませんでした。結果: {{ EngineerLeadDisplay::mailResult($undeliveredNotice) }}</p>
                <p>メールの設定と、送信サーバーを見てください。次の登録の通知を送れると、この表示は消えます。</p>
                <p><x-link :href="route('agent.engineers.index')">通知の宛先をエンジニアの一覧で見る</x-link></p>
            </x-section>
        @endif
        <x-today-interviews :today="$todayInterviews" />
        @if ($waiting->isNotEmpty())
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
        @if ($leads->isNotEmpty())
            <x-section heading="初回連絡が未実施の登録者">
                <p>全部で{{ $leadCount }}人です。{{ $leadCount > $leads->count() ? "登録の古い順に{$leads->count()}人を出しています。" : '' }}<x-link :href="route('agent.engineers.index')">エンジニアの一覧を見る</x-link></p>
                <x-table wide :headings="['氏名', '登録日時', '担当者']">
                    @foreach ($leads as $lead)
                        <tr>
                            <td>
                                <x-link :href="route('agent.engineers.leads.show', $lead)">{{ $lead->name }}</x-link>
                                @if ($lead->latestAcknowledgement?->isUndelivered())
                                    <x-wrapped-text>{{ EngineerLeadDisplay::undeliveredAcknowledgement($lead->latestAcknowledgement) }}</x-wrapped-text>
                                @endif
                            </td>
                            <td>{{ EngineerLeadDisplay::dateTime($lead->created_at) }}</td>
                            <td>{{ $lead->assignedAgent === null ? EngineerLeadDisplay::UNASSIGNED : AgentDisplay::name($lead->assignedAgent) }}</td>
                        </tr>
                    @endforeach
                </x-table>
            </x-section>
        @endif
    </x-page>
</x-layouts::app>
