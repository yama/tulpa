{{-- クライアントの登録（ExecPlan 011 U2） --}}
<x-layouts::app title="クライアントの登録">
    <x-page heading="クライアントの登録">
        <form method="POST" action="{{ route('agent.clients.store') }}" novalidate>
            @csrf
            <x-stack>
                @include('agent.clients.fields', ['client' => null])
                <x-button>登録する</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('agent.clients.index')">クライアントの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
