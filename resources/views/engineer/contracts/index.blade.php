{{--
    エンジニア本人の契約の一覧（ExecPlan 011 U8。requirements.md「5.2.3」）。出すのは本人の agent_engineer と client_engineer_direct の
    契約だけで、コントローラーが DB の問い合わせで絞る（agent_client は本人の契約でも出さない。access-control-and-roles.md「4」の補足）。
    並べ替え・検索・ページ送りは作らない
--}}
<x-layouts::app title="契約">
    <x-page heading="契約">
        <x-table wide :headings="['期間', '案件', 'クライアント', '当事者の組み合わせ']" empty="契約はまだありません。">
            @foreach ($contracts as $contract)
                <tr>
                    <td><x-link :href="route('engineer.contracts.show', $contract)">{{ \App\View\ContractDisplay::period($contract) }}</x-link></td>
                    <td>{{ $contract->project->title }}</td>
                    <td>{{ $contract->project->client->name }}</td>
                    <td>{{ $contract->contract_party_type->label() }}</td>
                </tr>
            @endforeach
        </x-table>
    </x-page>
</x-layouts::app>
