{{-- 見込みエンジニアを消す前の確認（ExecPlan 028 U4。access-control-and-roles.md「6.10」）。消せない見込みでは開かない（詳細へ戻す） --}}
@use('App\View\EngineerLeadDisplay')
<x-layouts::app title="見込みエンジニアの削除">
    <x-page heading="見込みエンジニアの削除">
        <p>次の人の登録内容と、担当者・初回連絡の記録を消します。消すと、元に戻せません。</p>
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $lead->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $lead->email }}</x-description-list.item>
                <x-description-list.item term="登録日時">{{ EngineerLeadDisplay::dateTime($lead->created_at) }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <form method="POST" action="{{ route('agent.engineers.leads.deletion.destroy', $lead) }}">
            @csrf
            @method('DELETE')
            <x-button>この登録を消す</x-button>
        </form>
        <p><x-link :href="route('agent.engineers.leads.show', $lead)">消さずに詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
