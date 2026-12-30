{{-- 面談メモの本文を消す前の確認（ExecPlan 029 U3。access-control-and-roles.md「6.11」）。もう消してある面談メモでは開かない（詳細へ戻す） --}}
<x-layouts::app title="面談メモの本文の削除">
    <x-page heading="面談メモの本文の削除">
        <p>次の面談メモの本文を消します。消すと、元に戻せません。消した人と日時は、見込みエンジニアの詳細に残ります。</p>
        <x-card>
            <x-description-list>
                <x-description-list.item term="見込みエンジニア">{{ $lead->name }}</x-description-list.item>
                @include('agent.engineers.leads.interview-notes.items')
            </x-description-list>
        </x-card>
        <form method="POST" action="{{ route('agent.engineers.leads.interview-notes.erasure.destroy', [$lead, $note]) }}">
            @csrf
            @method('DELETE')
            <x-button>本文を消す</x-button>
        </form>
        <p><x-link :href="route('agent.engineers.leads.show', $lead)">消さずに詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
