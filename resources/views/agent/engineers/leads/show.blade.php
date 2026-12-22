{{--
    見込みエンジニアの詳細（ExecPlan 011 U7。requirements.md「5.3.3」の登録フォーム経由の新規登録者）。登録フォームの入力内容を読むだけ。
    作成・編集・正式登録は作らない（M3）
--}}
<x-layouts::app :title="$lead->name">
    <x-page :heading="$lead->name">
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $lead->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $lead->email }}</x-description-list.item>
                <x-description-list.item term="スキル" multiline>{{ $lead->skills ?? '未登録' }}</x-description-list.item>
                <x-description-list.item term="プロフィール" multiline>{{ $lead->profile_text ?? '未登録' }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p><x-link :href="route('agent.engineers.index')">エンジニアの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
