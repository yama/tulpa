{{--
    見込みエンジニアの詳細（ExecPlan 011 U7。requirements.md「5.3.3」の登録フォーム経由の新規登録者）。登録フォームの入力内容と、
    同意の記録を読むだけ（ExecPlan 028 U1）。入力された URL はリンクにしない。登録内容の編集は作らない（access-control-and-roles.md「6.10」）
    招待への入口か、招待できないときは今の状態を出す（ExecPlan 023 U3）
--}}
@use('App\View\EngineerLeadDisplay')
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
                <x-description-list.item term="居住地">{{ $lead->residence ?? '未登録' }}</x-description-list.item>
                <x-description-list.item term="経験年数">{{ EngineerLeadDisplay::yearsOfExperience($lead->years_of_experience) }}</x-description-list.item>
                <x-description-list.item term="スキル" multiline>{{ $lead->skills ?? '未登録' }}</x-description-list.item>
                <x-description-list.item term="希望する働き方" multiline>{{ $lead->desired_work_style ?? '未登録' }}</x-description-list.item>
                <x-description-list.item term="自由記述メモ" multiline>{{ $lead->profile_text ?? '未登録' }}</x-description-list.item>
                <x-description-list.item term="同意の日時">{{ EngineerLeadDisplay::dateTime($lead->consented_at) }}</x-description-list.item>
                <x-description-list.item term="同意のときに示した文">{{ $lead->consent_text ?? EngineerLeadDisplay::NOT_RECORDED }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p><x-link :href="route('agent.engineers.index')">エンジニアの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
