{{--
    新しいクライアント担当者の招待（ExecPlan 024 U1。access-control-and-roles.md「6.8」）。送ると、登録リンクの画面（agent.invitations.issued）になる。
    リンクを出せない設定では、入力欄の代わりに理由と直し方を出す（App\Services\LinkIssuance）
--}}
<x-layouts::app title="クライアント担当者の招待">
    <x-page heading="クライアント担当者の招待">
        @if ($linkRefusal !== null)
            <x-form-error name="link" :text="$linkRefusal" />
        @else
            <p>{{ $client->name }}の担当者が登録に使う、登録リンクを作ります。リンクは次の画面に出るので、普段の連絡手段で本人に送ってください。</p>
            <p>登録した人は、このクライアントのすべての案件の、提出された稼働報告を見て、確認と差戻しができます。</p>
            <x-form-error :name="\App\Http\Controllers\Agent\ClientContactInvitationController::RESENT_ERROR" />
            <form method="POST" action="{{ route('agent.clients.contacts.invitations.store', $client) }}" novalidate>
                @csrf
                <x-stack>
                    @include('agent.invitations.fields', ['person' => null])
                </x-stack>
            </form>
        @endif
        <p><x-link :href="route('agent.clients.show', $client)">クライアントの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
