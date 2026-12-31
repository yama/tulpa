{{-- 招待中のエンジニアかエージェントの1人と、再発行・取り消しのボタン（ExecPlan 023 U2、030 U2）。送り先は $reissueUrl と $cancelUrl --}}
<x-card>
    <x-stack>
        <x-description-list>
            <x-description-list.item term="氏名">{{ $invitation->name }}</x-description-list.item>
            <x-description-list.item term="メールアドレス">{{ $invitation->email }}</x-description-list.item>
            @include('agent.invitations.expiry')
            @include('agent.invitations.mail-result')
        </x-description-list>
        @include('agent.invitations.operations')
    </x-stack>
</x-card>
