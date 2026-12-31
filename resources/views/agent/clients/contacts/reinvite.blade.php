{{--
    未招待のクライアント担当者の招待（ExecPlan 024 U2。access-control-and-roles.md「6.8」）。送ると、登録リンクの画面（agent.invitations.issued）になる。
--}}
<x-layouts::app title="クライアント担当者の招待">
    <x-page heading="クライアント担当者の招待">
        <x-invitation-form :action="route('agent.clients.contacts.reinvitations.store', $contact)" :$linkRefusal :$mailRefusals :$formKey :person="$contact">
            <p>{{ $contact->name }}さんが登録に使う、登録リンクを作ります。</p>
            <p>氏名とメールアドレスは直せます。直すと、担当者の一覧の氏名とメールアドレスも変わります。</p>
        </x-invitation-form>
        <p><x-link :href="route('agent.clients.show', $contact->client_id)">クライアントの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
