{{-- クライアント担当者の1人と、状態ごとの操作（ExecPlan 024 U2・U3）。ボタンの読み上げの名前には、誰の操作かを入れる（同じ文字のボタンが並ぶため） --}}
<x-card>
    <x-stack>
        <x-description-list>
            <x-description-list.item term="氏名">{{ $contact->name }}</x-description-list.item>
            <x-description-list.item term="メールアドレス">{{ $contact->email }}</x-description-list.item>
            <x-description-list.item term="状態">{{ \App\View\ClientContactDisplay::stateLabel($contact) }}</x-description-list.item>
            @if ($contact->invitation !== null)
                @include('agent.invitations.expiry', ['invitation' => $contact->invitation])
                @include('agent.invitations.mail-result', ['invitation' => $contact->invitation])
            @endif
        </x-description-list>
        @if ($contact->invitation !== null)
            @include('agent.invitations.operations', [
                'invitation' => $contact->invitation,
                'reissueUrl' => route('agent.clients.contacts.invitations.reissue.store', [$contact, $contact->invitation->uuid]),
                'cancelUrl' => route('agent.clients.contacts.invitations.destroy', [$contact, $contact->invitation->uuid]),
            ])
        @elseif (\App\View\ClientContactDisplay::isInvitable($contact))
            <p><x-link :href="route('agent.clients.contacts.reinvitations.create', $contact)">{{ $contact->name }}さんを招待する</x-link></p>
        @endif
        <form method="POST" action="{{ route('agent.clients.contacts.deactivation.store', $contact) }}">
            @csrf
            @if ($contact->is_active)
                <x-button variant="secondary" :aria-label="'無効にする（'.$contact->name.'）'">無効にする</x-button>
            @else
                @method('DELETE')
                <x-button variant="secondary" :aria-label="'有効に戻す（'.$contact->name.'）'">有効に戻す</x-button>
            @endif
        </form>
    </x-stack>
</x-card>
