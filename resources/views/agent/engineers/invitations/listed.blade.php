{{-- 招待中のエンジニアの1人と、再発行・取り消しのボタン（ExecPlan 023 U2） --}}
<x-card>
    <x-stack>
        <x-description-list>
            <x-description-list.item term="氏名">{{ $invitation->name }}</x-description-list.item>
            <x-description-list.item term="メールアドレス">{{ $invitation->email }}</x-description-list.item>
            @include('agent.invitations.expiry')
        </x-description-list>
        @include('agent.invitations.operations', [
            'reissueUrl' => route('agent.engineers.invitations.reissue.store', $invitation->uuid),
            'cancelUrl' => route('agent.engineers.invitations.destroy', $invitation->uuid),
        ])
    </x-stack>
</x-card>
