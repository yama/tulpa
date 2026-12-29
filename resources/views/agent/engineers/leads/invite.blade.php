{{--
    見込みエンジニアからの招待（ExecPlan 023 U3。access-control-and-roles.md「6.7」）。送ると、登録リンクの画面（agent.invitations.issued）になる。
    リンクを出せない設定では、入力欄の代わりに理由と直し方を出す（App\Services\LinkIssuance）
--}}
<x-layouts::app title="見込みエンジニアの招待">
    <x-page heading="見込みエンジニアの招待">
        @if ($linkRefusal !== null)
            <x-form-error name="link" :text="$linkRefusal" />
        @else
            <p>{{ $lead->name }}さんが正式登録に使う、登録リンクを作ります。リンクは次の画面に出るので、普段の連絡手段で本人に送ってください。</p>
            <p>氏名とメールアドレスは直せます。直しても、見込みエンジニアの登録の内容は変わりません。</p>
            <form method="POST" action="{{ route('agent.engineers.leads.invitations.store', $lead) }}" novalidate>
                @csrf
                <x-stack>
                    @include('agent.invitations.fields', ['person' => $lead])
                </x-stack>
            </form>
        @endif
        <p><x-link :href="route('agent.engineers.leads.show', $lead)">見込みエンジニアの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
