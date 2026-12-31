{{--
    エンジニアの詳細（ExecPlan 011 U7。requirements.md「5.3.3」）。基本情報・スキルシート・契約（agent_client を含む全組み合わせ。
    project-contract-lifecycle.md「7」のエンジニアから契約を辿る）を出す。作成・編集は作らない（M3）。
    見込みに結ばれた人には、本人の補足の件数といちばん新しい日時を出す（ExecPlan 034 U3。本文を消したものは数えない）。書けない人には、「まだありません」でなくその理由を出す
--}}
@use('App\View\EngineerLeadDisplay')
<x-layouts::app :title="$engineer->user->name">
    <x-page :heading="$engineer->user->name">
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $engineer->user->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $engineer->user->email }}</x-description-list.item>
                @if ($engineer->engineer_lead_id !== null)
                    <x-description-list.item term="見込みエンジニアの登録">
                        <x-link :href="route('agent.engineers.leads.show', $engineer->engineer_lead_id)">登録フォームの入力内容を見る</x-link>
                    </x-description-list.item>
                @endif
            </x-description-list>
        </x-card>

        <x-section heading="スキルシート">
            @if ($engineer->skillSheet === null)
                <x-empty-state>スキルシートはまだ登録されていません。</x-empty-state>
            @else
                <x-card>
                    <x-description-list>
                        <x-description-list.item term="スキル" multiline>{{ $engineer->skillSheet->skills }}</x-description-list.item>
                        <x-description-list.item term="AIスキル" multiline>{{ $engineer->skillSheet->ai_skills ?? '未登録' }}</x-description-list.item>
                        <x-description-list.item term="経験" multiline>{{ $engineer->skillSheet->experience ?? '未登録' }}</x-description-list.item>
                    </x-description-list>
                </x-card>
            @endif
        </x-section>

        @if ($engineer->engineerLead !== null)
            <x-section :heading="EngineerLeadDisplay::SUPPLEMENTS">
                @if (($supplements = EngineerLeadDisplay::supplementSummary($engineer->engineerLead)) !== null)
                    <p>{{ $supplements }}</p>
                    @if ($engineer->engineerLead->linkedSupplementCount() > 0)
                        <p>そのうち{{ $engineer->engineerLead->linkedSupplementCount() }}件は、{{ EngineerLeadDisplay::SUPPLEMENT_FROM_LINK }}</p>
                    @endif
                    <p><x-link :href="route('agent.engineers.leads.show', $engineer->engineerLead)">見込みエンジニアの詳細で読む</x-link></p>
                @elseif ($canWriteSupplement)
                    <x-empty-state>本人の補足はまだありません。</x-empty-state>
                @endif
                @if (! $canWriteSupplement)
                    <p>{{ EngineerLeadDisplay::SUPPLEMENTS_NOT_WRITABLE }}</p>
                @endif
            </x-section>
        @endif

        <x-section heading="契約">
            <x-table wide :headings="['期間', '案件', 'クライアント', '当事者の組み合わせ']" empty="契約はまだ登録されていません。">
                @foreach ($engineer->contracts as $contract)
                    <tr>
                        <td><x-link :href="route('agent.clients.contracts.show', $contract)">{{ \App\View\ContractDisplay::period($contract) }}</x-link></td>
                        <td>{{ $contract->project->title }}</td>
                        <td>{{ $contract->project->client->name }}</td>
                        <td>{{ $contract->contract_party_type->label() }}</td>
                    </tr>
                @endforeach
            </x-table>
        </x-section>

        <p><x-link :href="route('agent.engineers.index')">エンジニアの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
