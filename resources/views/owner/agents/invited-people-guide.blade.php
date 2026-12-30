{{-- エージェントを無効にした直後に出す、招待中の人を確かめる場所（ExecPlan 032 U2。access-control-and-roles.md「6.14」）。その人が渡した登録リンクは止まらないため --}}
<x-card>
    <x-stack>
        <p>招待中の人は、次の所で確かめて、取り消せます。</p>
        <x-description-list>
            <x-description-list.item term="エンジニア"><x-link :href="route('agent.engineers.index')">エンジニアの一覧</x-link>の「招待中」</x-description-list.item>
            <x-description-list.item term="クライアント担当者">
                @if ($invitedContacts->isEmpty())
                    今、招待中の人はいません（招待と取り消しは、クライアントの詳細でできます）。
                @else
                    <x-link href="#invited-contacts">この画面の下の並び</x-link>。取り消しは、そこから開けるクライアントの詳細でできます。
                @endif
            </x-description-list.item>
            <x-description-list.item term="エージェント">エージェントの一覧の「招待中」（この画面）</x-description-list.item>
        </x-description-list>
    </x-stack>
</x-card>
