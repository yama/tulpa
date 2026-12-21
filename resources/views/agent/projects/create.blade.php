{{-- 案件の登録（ExecPlan 011 U3）。クライアントの詳細から開き、そのクライアントに結ぶ（送り先のルートで決まる） --}}
<x-layouts::app :title="$client->name.'の案件の登録'">
    <x-page :heading="$client->name.'の案件の登録'">
        <form method="POST" action="{{ route('agent.clients.projects.store', $client) }}" novalidate>
            @csrf
            <x-stack>
                @include('agent.projects.fields', ['project' => null])
                <x-button>登録する</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('agent.clients.show', $client)">クライアントの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
