{{-- 案件の詳細（ExecPlan 011 U3。requirements.md「4.5.2」の項目のうち、MVP の案件の列にあるもの）。契約の一覧と登録へのリンクは U4 --}}
<x-layouts::app :title="$project->title">
    <x-page :heading="$project->title">
        @include('agent.projects.summary')
        <p><x-link :href="route('agent.clients.projects.edit', $project)">案件を編集する</x-link></p>

        <x-section heading="契約">
            <p><x-link :href="route('agent.clients.contracts.create', $project)">契約を登録する</x-link></p>
            <x-table wide :headings="['期間', 'エンジニア', '当事者の組み合わせ']" empty="契約はまだ登録されていません。">
                @foreach ($project->contracts as $contract)
                    <tr>
                        <td><x-link :href="route('agent.clients.contracts.show', $contract)">{{ \App\View\ContractDisplay::period($contract) }}</x-link></td>
                        <td>{{ $contract->engineer->user->name }}</td>
                        <td>{{ $contract->contract_party_type->label() }}</td>
                    </tr>
                @endforeach
            </x-table>
        </x-section>

        <p><x-link :href="route('agent.clients.show', $project->client)">クライアントの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
