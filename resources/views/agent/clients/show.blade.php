{{--
    クライアントの詳細（ExecPlan 011 U2。requirements.md「5.3.2」のクライアント中心のビュー）。
    担当者は招待すると載り、狭い画面でもボタンが横に隠れないよう、表でなくカードで並べる（ExecPlan 024 U1〜U3）。案件の一覧と登録へのリンクは ExecPlan 011 U3、契約の一覧（契約履歴。project-contract-lifecycle.md「7」）は U4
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

        <x-section heading="契約">
            <x-table wide :headings="['期間', '案件', 'エンジニア', '当事者の組み合わせ']" empty="契約はまだ登録されていません。">
                @foreach ($client->contracts as $contract)
                    <tr>
                        <td><x-link :href="route('agent.clients.contracts.show', $contract)">{{ \App\View\ContractDisplay::period($contract) }}</x-link></td>
                        <td>{{ $contract->project->title }}</td>
                        <td>{{ $contract->engineer->user->name }}</td>
                        <td>{{ $contract->contract_party_type->label() }}</td>
                    </tr>
                @endforeach
            </x-table>
        </x-section>

        <x-section heading="クライアント担当者">
            <p><x-link :href="route('agent.clients.contacts.invitations.create', $client)">担当者を招待する</x-link></p>
            <x-form-error :name="\App\Http\Controllers\Agent\ClientContactInvitationController::ACTION_ERROR" />
            @if ($client->contacts->isEmpty())
                <x-empty-state>クライアント担当者はまだいません。</x-empty-state>
            @elseif ($client->contacts->contains(fn ($contact) => $contact->invitation !== null))
                @include('agent.invitations.notice')
            @endif
            @if ($client->contacts->isNotEmpty())
                <p>担当者が交代したときは、無効にできます。無効にすると、ログインも登録もできなくなり、渡した登録リンクも使えなくなります。確認・差戻しの履歴は残り、後で有効に戻せます。</p>
            @endif
            @foreach ($client->contacts as $contact)
                @include('agent.clients.contacts.listed')
            @endforeach
        </x-section>

        <p><x-link :href="route('agent.clients.index')">クライアントの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
