{{--
    エンジニアの招待（ExecPlan 023 U1。access-control-and-roles.md「6.7」）。送ると、登録リンクの画面（issued）になる。
    リンクを出せない設定では、入力欄の代わりに理由と直し方を出す（App\Services\LinkIssuance）
--}}
<x-layouts::app title="エンジニアの招待">
    <x-page heading="エンジニアの招待">
        @if ($linkRefusal !== null)
            <x-form-error name="link" :text="$linkRefusal" />
        @else
            <p>本人が登録に使う、登録リンクを作ります。リンクは次の画面に出るので、普段の連絡手段で本人に送ってください。</p>
            <x-form-error :name="\App\Http\Controllers\Agent\EngineerInvitationController::RESENT_ERROR" />
            <x-form-error :name="\App\Http\Controllers\Agent\EngineerInvitationController::LEAD_ERROR" />
            @foreach ($leads as $lead)
                {{-- 同じ氏名の見込みが並んでも見分けられるよう、登録フォームから入った日を添える --}}
                <p><x-link :href="route('agent.engineers.leads.show', $lead)">{{ $lead->name }}の詳細{{ $lead->created_at === null ? '' : '（登録フォームの入力 '.$lead->created_at->format('Y-m-d').'）' }}</x-link></p>
            @endforeach
            <form method="POST" action="{{ route('agent.engineers.invitations.store') }}" novalidate>
                @csrf
                <x-stack>
                    @include('agent.engineers.invitations.fields', ['lead' => null])
                </x-stack>
            </form>
        @endif
        <p><x-link :href="route('agent.engineers.index')">エンジニアの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
