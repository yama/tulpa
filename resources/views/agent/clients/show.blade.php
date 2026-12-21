{{--
    クライアントの詳細（ExecPlan 011 U2。requirements.md「5.3.2」のクライアント中心のビュー）。
    担当者は読むだけ（作成・編集・招待は M3）。案件の一覧と登録へのリンクは ExecPlan 011 U3
--}}
<x-layouts::app :title="$client->name">
    <x-page :heading="$client->name">
        <x-card>
            <x-description-list>
                <x-description-list.item term="クライアント名">{{ $client->name }}</x-description-list.item>
                <x-description-list.item term="住所">{{ $client->address ?? '未登録' }}</x-description-list.item>
                <x-description-list.item term="社内用メモ" multiline>{{ $client->notes ?? '未登録' }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p><x-link :href="route('agent.clients.edit', $client)">クライアントを編集する</x-link></p>

        <x-section heading="案件">
            <p><x-link :href="route('agent.clients.projects.create', $client)">案件を登録する</x-link></p>
            <x-table :headings="['案件名', '状態']" empty="案件はまだ登録されていません。">
                @foreach ($client->projects as $project)
                    <tr>
                        <td><x-link :href="route('agent.clients.projects.show', $project)">{{ $project->title }}</x-link></td>
                        <td>{{ \App\View\ProjectDisplay::stateLabel($project) }}</td>
                    </tr>
                @endforeach
            </x-table>
        </x-section>

        <x-section heading="クライアント担当者">
            <x-table :headings="['氏名', 'メールアドレス']" empty="クライアント担当者はまだいません。">
                @foreach ($client->contacts as $contact)
                    <tr>
                        <td>{{ $contact->name }}</td>
                        <td>{{ $contact->email }}</td>
                    </tr>
                @endforeach
            </x-table>
        </x-section>

        <p><x-link :href="route('agent.clients.index')">クライアントの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
