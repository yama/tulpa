{{-- クライアントの今の内容。詳細と、編集の画面を開いた後に変わっていたときの編集の画面に出す --}}
<x-card>
    <x-description-list>
        <x-description-list.item term="クライアント名">{{ $client->name }}</x-description-list.item>
        <x-description-list.item term="住所">{{ $client->address ?? '未登録' }}</x-description-list.item>
        <x-description-list.item term="社内用メモ" multiline>{{ $client->notes ?? '未登録' }}</x-description-list.item>
    </x-description-list>
</x-card>
