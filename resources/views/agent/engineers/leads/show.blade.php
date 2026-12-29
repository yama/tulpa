{{--
    見込みエンジニアの詳細（ExecPlan 011 U7。requirements.md「5.3.3」の登録フォーム経由の新規登録者）。登録フォームの入力内容を読むだけ。
    
    招待への入口か、招待できないときは今の状態を出す（ExecPlan 023 U3）。作成・編集は作らない（M3）
--}}
<x-layouts::app :title="$lead->name">
    <x-page :heading="$lead->name">
        <x-form-error :name="\App\Http\Controllers\Agent\EngineerLeadInvitationController::ERROR" />
        @if ($engineer !== null)
            <p>正式登録済みです。<x-link :href="route('agent.engineers.show', $engineer)">エンジニアの詳細を見る</x-link></p>
        @elseif ($invitation !== null)
            <p>招待中です。登録リンクの期限は {{ $invitation->expires_at->format('Y-m-d H:i') }}{{ $invitation->isExpired() ? '（期限切れ）' : '' }} です。再発行と取り消しは、エンジニアの一覧の「招待中」からできます。</p>
        @else
            <p><x-button-link :href="route('agent.engineers.leads.invitations.create', $lead)">エンジニアとして招待する</x-button-link></p>
        @endif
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
