{{--
    未招待のクライアント担当者の招待（ExecPlan 024 U2。access-control-and-roles.md「6.8」）。送ると、登録リンクの画面（agent.invitations.issued）になる。
    リンクを出せない設定では、入力欄の代わりに理由と直し方を出す（App\Services\LinkIssuance）
--}}
<x-layouts::app title="クライアント担当者の招待">
    <x-page heading="クライアント担当者の招待">
        @if ($linkRefusal !== null)
            <x-form-error name="link" :text="$linkRefusal" />
        @else
            <p>{{ $contact->name }}さんが登録に使う、登録リンクを作ります。リンクは次の画面に出るので、普段の連絡手段で本人に送ってください。</p>
            <p>氏名とメールアドレスは直せます。直すと、担当者の一覧の氏名とメールアドレスも変わります。</p>
            <form method="POST" action="{{ route('agent.clients.contacts.reinvitations.store', $contact) }}" novalidate>
                @csrf
                <x-stack>
                    @include('agent.invitations.fields', ['person' => $contact])
                </x-stack>
            </form>
        @endif
        <p><x-link :href="route('agent.clients.show', $contact->client_id)">クライアントの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
