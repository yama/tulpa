{{--
    エンジニアの一覧（ExecPlan 011 U7。requirements.md「5.3.3」）。エンジニアは稼働中か未稼働かを出す（稼働中は、日本時間の今日を期間に含む
    agent_engineer か client_engineer_direct の契約があること。project-contract-lifecycle.md「4.3」）。
    見込みエンジニアは、まだエンジニアに結ばれていない人だけを出す（ExecPlan 011 の Decision Log）。並べ替え・検索・ページ送りは作らない
    登録フォームの設定の状態は、どの状態でも見込みエンジニアの表と一緒に出す（ExecPlan 028 U1）。重複の候補（同 U4）と、
    届いた補足の件数（ExecPlan 036 U5）は、狭い画面でも横に隠れないよう、氏名と同じ列に出す
    招待中の人は、狭い画面でもボタンが横に隠れないよう、表でなくカードで並べる（ExecPlan 023 U2）
--}}
@use('App\View\EngineerLeadDisplay')
<x-layouts::app title="エンジニア">
    <x-page heading="エンジニア">
        <p><x-link :href="route('agent.engineers.invitations.create')">エンジニアを招待する</x-link></p>
        <x-form-error :name="\App\Http\Controllers\Agent\EngineerInvitationController::ACTION_ERROR" />

        <x-section heading="招待中">
            @if ($invitations->isEmpty())
                <x-empty-state>招待中の人はいません。</x-empty-state>
            @else
                @include('agent.invitations.notice')
            @endif
            @foreach ($invitations as $invitation)
                @include('agent.invitations.listed', [
                    'reissueUrl' => route('agent.engineers.invitations.reissue.store', $invitation->uuid),
                    'cancelUrl' => route('agent.engineers.invitations.destroy', $invitation->uuid),
                ])
            @endforeach
        </x-section>
        <x-section heading="エンジニア">
            <x-table :headings="['氏名', 'メールアドレス', '稼働']" empty="エンジニアはまだ登録されていません。" wide>
                @foreach ($engineers as $engineer)
                    <tr>
                        <td><x-link :href="route('agent.engineers.show', $engineer)">{{ $engineer->user->name }}</x-link></td>
                        <td>{{ $engineer->user->email }}</td>
                        <td>{{ $engineer->isActive() ? '稼働中' : '未稼働' }}</td>
                    </tr>
                @endforeach
            </x-table>
        </x-section>

        <x-section heading="見込みエンジニア">
            <p>登録フォームから入った、正式登録の前の人です。</p>
            @include('agent.engineers.leads.registration-form-state')
            <x-table :headings="['氏名', '状態', EngineerLeadDisplay::NEXT_ACTION, 'メールアドレス', '登録日時']" empty="正式登録の前の見込みエンジニアはいません。" wide>
                @foreach ($leads as $lead)
                    <tr>
                        <td><x-link :href="route('agent.engineers.leads.show', $lead)">{{ $lead->name }}</x-link>@if (in_array($lead->id, $duplicateLeadIds, true))<p>重複の候補あり</p>@endif @if (($supplements = EngineerLeadDisplay::supplementSummary($lead)) !== null)<p>{{ $supplements }}</p>@endif</td>
                        <td>{{ EngineerLeadDisplay::stateLabel($lead) }}</td>
                        <td>{{ $lead->next_action_on === null ? '' : EngineerLeadDisplay::date($lead->next_action_on) }}</td>
                        <td>{{ $lead->email }}</td>
                        <td>{{ EngineerLeadDisplay::dateTime($lead->created_at) }}</td>
                    </tr>
                @endforeach
            </x-table>
        </x-section>
    </x-page>
</x-layouts::app>
