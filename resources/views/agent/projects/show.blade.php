{{-- 案件の詳細（ExecPlan 011 U3。requirements.md「4.5.2」の項目のうち、MVP の案件の列にあるもの）。契約の一覧と登録へのリンクは U4 --}}
<x-layouts::app :title="$project->title">
    <x-page :heading="$project->title">
        <x-card>
            <x-description-list>
                <x-description-list.item term="クライアント">
                    <x-link :href="route('agent.clients.show', $project->client)">{{ $project->client->name }}</x-link>
                </x-description-list.item>
                <x-description-list.item term="案件名">{{ $project->title }}</x-description-list.item>
                <x-description-list.item term="状態">{{ \App\View\ProjectDisplay::stateLabel($project) }}</x-description-list.item>
                <x-description-list.item term="概要" multiline>{{ $project->description ?? '未登録' }}</x-description-list.item>
                <x-description-list.item term="必要スキル" multiline>{{ $project->skills ?? '未登録' }}</x-description-list.item>
                <x-description-list.item term="単価レンジ（月額・税抜）">{{ \App\View\ProjectDisplay::rateRange($project) }}</x-description-list.item>
                <x-description-list.item term="勤務地">{{ $project->location ?? '未登録' }}</x-description-list.item>
                <x-description-list.item term="稼働率">{{ \App\View\ProjectDisplay::utilizationRate($project) }}</x-description-list.item>
            </x-description-list>
        </x-card>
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
