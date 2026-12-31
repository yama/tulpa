{{-- リンクから届いた面談の補足の本文を消す前の確認（ExecPlan 036 U4。access-control-and-roles.md「6.18」）。もう消してあるものと、正式登録の後では開かない（詳細へ戻す） --}}
<x-layouts::app title="リンクから届いた文の本文の削除">
    <x-page heading="リンクから届いた文の本文の削除">
        <p>見込みエンジニア: {{ $lead->name }}</p>
        <p>次の文の本文を消します。消すと、元に戻せません。消した人と日時、リンクから届いた文だったことは、見込みエンジニアの詳細に残ります。</p>
        <x-interview-supplement :$supplement />
        <p>消しても、同じリンクで送れる数は増えません。また送られるのを止めるときは、詳細でリンクを取り消してください。</p>
        <form method="POST" action="{{ route('agent.engineers.leads.interview-supplements.erasure.destroy', [$lead, $supplement]) }}">
            @csrf
            @method('DELETE')
            <x-button>本文を消す</x-button>
        </form>
        <p><x-link :href="route('agent.engineers.leads.show', $lead)">消さずに詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
