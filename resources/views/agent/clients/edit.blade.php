{{-- クライアントの編集（ExecPlan 011 U2） --}}
<x-layouts::app :title="$client->name.'の編集'">
    <x-page :heading="$client->name.'の編集'">
        @if ($errors->has(\App\View\OpenedRowField::CHANGED))
            <x-form-error :name="\App\View\OpenedRowField::CHANGED" />
            <x-section heading="今の内容">
                @include('agent.clients.summary')
            </x-section>
        @endif
        <form method="POST" action="{{ route('agent.clients.update', $client) }}" autocomplete="off" novalidate>
            @csrf
            @method('PUT')
            <input type="hidden" name="{{ \App\View\OpenedRowField::NAME }}" value="{{ $openedKey }}">
            <x-stack>
                @include('agent.clients.fields', ['client' => $client])
                <x-button>保存する</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('agent.clients.show', $client)">クライアントの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
