{{-- 案件の今の内容。詳細と、編集の画面を開いた後に変わっていたときの編集の画面に出す --}}
<x-card>
    <x-description-list>
        <x-description-list.item term="クライアント">
            <x-link :href="route('agent.clients.show', $project->client)">{{ $project->client->name }}</x-link>
        </x-description-list.item>
        <x-description-list.item term="案件名">{{ $project->title }}</x-description-list.item>
        <x-description-list.item term="状態">{{ \App\View\ProjectDisplay::stateLabel($project) }}</x-description-list.item>
        <x-description-list.item term="概要" multiline>{{ $project->description ?? '未登録' }}</x-description-list.item>
        <x-description-list.item term="必要スキル" multiline>{{ $project->skills ?? '未登録' }}</x-description-list.item>
        <x-description-list.item term="単価レンジ（月額・税抜）">{{ \App\View\ProjectDisplay::rateRange($project) }}</x-description-list.item>
        <x-description-list.item term="勤務地">{{ $project->location ?? '未登録' }}</x-description-list.item>
        <x-description-list.item term="稼働率">{{ \App\View\ProjectDisplay::utilizationRate($project) }}</x-description-list.item>
        <x-description-list.item term="商流">{{ $project->commercial_flow ?? '未登録' }}</x-description-list.item>
    </x-description-list>
</x-card>
