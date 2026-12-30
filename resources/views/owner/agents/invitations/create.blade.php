{{-- エージェントの招待（ExecPlan 030 U1。access-control-and-roles.md「6.12」）。送ると、登録リンクの画面（agent.invitations.issued）になる --}}
<x-layouts::app title="エージェントの招待">
    <x-page heading="エージェントの招待">
        <x-invitation-form :action="route('owner.agents.invitations.store')" :$linkRefusal :$formKey>
            <p>本人が登録に使う、登録リンクを作ります。リンクは次の画面に出るので、普段の連絡手段で本人に送ってください。</p>
            <p>{{ \App\View\InvitationDisplay::AGENT_SCOPE }}</p>
            <x-form-error :name="\App\Http\Controllers\Owner\AgentInvitationController::RESENT_ERROR" />
        </x-invitation-form>
        <p><x-link :href="route('owner.agents.index')">エージェントの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
