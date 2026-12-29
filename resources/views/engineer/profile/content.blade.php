{{-- 保存済みのスキルシートの内容（ExecPlan 018 U1）。項目名はエージェント用のエンジニアの詳細と揃える --}}
<x-card>
    <x-description-list>
        <x-description-list.item term="スキル" multiline>{{ $skillSheet->skills }}</x-description-list.item>
        <x-description-list.item term="AIスキル" multiline>{{ $skillSheet->ai_skills ?? '未登録' }}</x-description-list.item>
        <x-description-list.item term="経験" multiline>{{ $skillSheet->experience ?? '未登録' }}</x-description-list.item>
    </x-description-list>
</x-card>
