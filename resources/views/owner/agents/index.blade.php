{{--
    エージェントの一覧（ExecPlan 030 U2、032 U1。access-control-and-roles.md「6.12」「6.14」）。オーナーだけが開ける。招待中の人の並べ方は、エンジニアの一覧と同じ。
    登録済みの人も、狭い画面で長いメールアドレスが横に隠れないよう、表でなくカードで並べる。
    無効の人には担当のままの見込みエンジニアを添え、招待中のクライアント担当者を、会社をまたいで最後に並べる（ExecPlan 032 U2）
--}}
<x-layouts::app title="エージェント">
    <x-page heading="エージェント">
        <p><x-link :href="route('owner.agents.invitations.create')">エージェントを招待する</x-link></p>
        <p><x-link :href="route('owner.password-resets.index')">パスワードを忘れた人に再設定リンクを出す（エンジニア・クライアント担当者も）</x-link></p>
        <p><x-link :href="route('owner.exports.index')">データの書き出し</x-link></p>
        <x-form-error :name="\App\Http\Controllers\Owner\AgentInvitationController::ACTION_ERROR" />
        @if (session(\App\Http\Controllers\Owner\AgentDeactivationController::GUIDE_KEY) === true)
            @include('owner.agents.invited-people-guide')
        @endif

        <x-section heading="招待中">
            @if ($invitations->isEmpty())
                <x-empty-state>招待中の人はいません。</x-empty-state>
            @else
                @include('agent.invitations.notice')
            @endif
            @foreach ($invitations as $invitation)
                @include('agent.invitations.listed', [
                    'reissueUrl' => route('owner.agents.invitations.reissue.store', $invitation->uuid),
                    'cancelUrl' => route('owner.agents.invitations.destroy', $invitation->uuid),
                ])
            @endforeach
        </x-section>

        <x-section heading="登録済みのエージェント">
            @if ($agents->isEmpty())
                <x-empty-state>エージェントはまだ登録されていません。</x-empty-state>
            @endif
            @foreach ($agents as $agent)
                <x-card>
                    <x-stack>
                        <x-description-list>
                            <x-description-list.item term="氏名">{{ $agent->name }}</x-description-list.item>
                            <x-description-list.item term="メールアドレス">{{ $agent->email }}</x-description-list.item>
                            <x-description-list.item term="状態">{{ \App\View\AgentDisplay::stateLabel($agent) }}</x-description-list.item>
                            @if ($agent->isDeactivated() && $agent->assignedLeads->isNotEmpty())
                                <x-description-list.item term="担当のままの見込みエンジニア">
                                    @foreach ($agent->assignedLeads as $lead)
                                        <p><x-link :href="route('agent.engineers.leads.show', $lead)">{{ $lead->name }}</x-link></p>
                                    @endforeach
                                </x-description-list.item>
                            @endif
                        </x-description-list>
                        <form method="POST" action="{{ route('owner.agents.deactivation.store', $agent) }}">
                            @csrf
                            @if ($agent->isDeactivated())
                                @method('DELETE')
                                <x-button variant="secondary" :aria-label="'有効に戻す（'.$agent->name.'）'">有効に戻す</x-button>
                            @else
                                <x-button variant="secondary" :aria-label="'無効にする（'.$agent->name.'）'">無効にする</x-button>
                            @endif
                        </form>
                    </x-stack>
                </x-card>
            @endforeach
        </x-section>

        @if ($invitedContacts->isNotEmpty())
            <x-section heading="招待中のクライアント担当者" id="invited-contacts">
                <p>招待の取り消しは、それぞれのクライアントの詳細でできます。</p>
                @foreach ($invitedContacts as $contact)
                    <x-card>
                        <x-stack>
                            <x-description-list>
                                <x-description-list.item term="氏名">{{ $contact->name }}</x-description-list.item>
                                <x-description-list.item term="クライアント">{{ $contact->client->name }}</x-description-list.item>
                                @include('agent.invitations.expiry', ['invitation' => $contact->invitation])
                            </x-description-list>
                            <p><x-link :href="route('agent.clients.show', $contact->client_id)">{{ $contact->client->name }}の詳細を見る</x-link></p>
                        </x-stack>
                    </x-card>
                @endforeach
            </x-section>
        @endif
    </x-page>
</x-layouts::app>
