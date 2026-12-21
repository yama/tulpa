{{-- 案件の編集（ExecPlan 011 U3）。クライアントは変えない --}}
<x-layouts::app :title="$project->title.'の編集'">
    <x-page :heading="$project->title.'の編集'">
        <p>クライアント: {{ $project->client->name }}</p>
        <form method="POST" action="{{ route('agent.clients.projects.update', $project) }}" novalidate>
            @csrf
            @method('PUT')
            <x-stack>
                @include('agent.projects.fields', ['project' => $project])
                <x-button>保存する</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('agent.clients.projects.show', $project)">案件の詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
