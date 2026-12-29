{{-- エンジニアの招待（ExecPlan 023 U1。access-control-and-roles.md「6.7」）。送ると、登録リンクの画面（issued）になる --}}
<x-layouts::app title="エンジニアの招待">
    <x-page heading="エンジニアの招待">
        <p>本人が登録に使う、登録リンクを作ります。リンクは次の画面に出るので、普段の連絡手段で本人に送ってください。</p>
        <x-form-error :name="\App\Http\Controllers\Agent\EngineerInvitationController::RESENT_ERROR" />
        <form method="POST" action="{{ route('agent.engineers.invitations.store') }}" novalidate>
            @csrf
            <input type="hidden" name="{{ \App\View\OneTimeForm::FIELD }}" value="{{ $formKey }}">
            <x-stack>
                <x-input name="name" label="氏名" type="text" required />
                <x-input name="email" label="メールアドレス（本人がログインに使います）" type="email" required />
                <x-button>登録リンクを作る</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('agent.engineers.index')">エンジニアの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
