{{-- クライアントの一覧（ExecPlan 011 U2）。並べ替え・検索・ページ送りは作らない（ロードマップ「4.1」） --}}
<x-layouts::app title="クライアント">
    <x-page heading="クライアント">
        <p><x-link :href="route('agent.clients.create')">クライアントを登録する</x-link></p>
        <x-table :headings="['クライアント名', '住所']" empty="クライアントはまだ登録されていません。">
            @foreach ($clients as $client)
                <tr>
                    <td><x-link :href="route('agent.clients.show', $client)">{{ $client->name }}</x-link></td>
                    <td>{{ $client->address ?? '未登録' }}</td>
                </tr>
            @endforeach
        </x-table>
    </x-page>
</x-layouts::app>
