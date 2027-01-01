{{-- 案件の編集（ExecPlan 011 U3）。クライアントは変えない --}}
<x-layouts::app :title="$project->title.'の編集'">
    <x-page :heading="$project->title.'の編集'">
        <p>クライアント: {{ $project->client->name }}</p>
        @if ($errors->has(\App\View\OpenedRowField::CHANGED))
            <x-form-error :name="\App\View\OpenedRowField::CHANGED" />
            <x-section heading="今の内容">
                @include('agent.projects.summary')
            </x-section>
        @endif
        <form method="POST" action="{{ route('agent.clients.projects.update', $project) }}" autocomplete="off" novalidate>
            @csrf
            @method('PUT')
            <input type="hidden" name="{{ \App\View\OpenedRowField::NAME }}" value="{{ $openedKey }}">
            <x-stack>
                @include('agent.projects.fields', ['project' => $project])
                <x-button>保存する</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('agent.clients.projects.show', $project)">案件の詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
