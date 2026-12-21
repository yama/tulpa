{{--
    契約の登録（ExecPlan 011 U4）。案件の詳細から開き、その案件に結ぶ（送り先のルートで決まる）。
    エンジニアが1人もいなければフォームを出さない。そのときに送られた要求の誤り（エンジニアの欄）は、フォームの代わりに出す
--}}
<x-layouts::app :title="$project->title.'の契約の登録'">
    <x-page :heading="$project->title.'の契約の登録'">
        <p>クライアント: {{ $project->client->name }}</p>
        @if ($engineers->isEmpty())
            <x-form-error name="engineer_id" />
            <x-empty-state>契約を登録できるエンジニアがいません。</x-empty-state>
        @else
            <form method="POST" action="{{ route('agent.clients.contracts.store', $project) }}" novalidate>
                @csrf
                <x-stack>
                    <x-form-error :name="\App\Http\Requests\ContractRequest::RULE_ERROR" />
                    @include('agent.contracts.fields', ['contract' => null, 'engineers' => $engineers])
                    <x-button>登録する</x-button>
                </x-stack>
            </form>
        @endif
        <p><x-link :href="route('agent.clients.projects.show', $project)">案件の詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
