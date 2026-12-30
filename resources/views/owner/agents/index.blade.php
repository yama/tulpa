{{--
    エージェントの一覧（ExecPlan 030 U2、032 U1。access-control-and-roles.md「6.12」「6.14」）。オーナーだけが開ける。招待中の人の並べ方は、エンジニアの一覧と同じ。
    登録済みの人も、狭い画面で長いメールアドレスが横に隠れないよう、表でなくカードで並べる
--}}
<x-layouts::app title="エージェント">
    <x-page heading="エージェント">
        <p><x-link :href="route('owner.agents.invitations.create')">エージェントを招待する</x-link></p>
        <x-form-error :name="\App\Http\Controllers\Owner\AgentInvitationController::ACTION_ERROR" />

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
    </x-page>
</x-layouts::app>
