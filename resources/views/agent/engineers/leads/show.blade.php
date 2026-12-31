{{--
    見込みエンジニアの詳細（ExecPlan 011 U7。requirements.md「5.3.3」の登録フォーム経由の新規登録者）。登録フォームの入力内容と、
    同意の記録は読むだけ（ExecPlan 028 U1）。入力された URL はリンクにしない。登録内容の編集は作らない（access-control-and-roles.md「6.10」）
    担当者と初回連絡（ExecPlan 028 U3）、正式登録（招待への入口か、招待できないときは今の状態。ExecPlan 023 U3）は、登録内容と見出しで分ける
    状態と、それを変える画面への入口も、見出しで分けて出す（ExecPlan 029 U1）。初回面談の日時と、次のアクション期日も同じ（同 U2）。期日は日付だけを出す。
    面談メモは、新しい順に並べる（同 U3）
    添えられたファイルは、登録内容の1項目として、取り出すリンクと、ウイルスの検査をしていないことを出す（ExecPlan 031 U1）
    登録を知らせるメールの結果は、新しい順に並べる（ExecPlan 033 U1）。受付完了メールを送り直すボタンか、送り直せない理由も出す（同 U3）
    面談のリマインダーを送るボタンか送れない理由と、送った記録も出す（ExecPlan 038 U1）
    重複の候補と、消す画面への入口か消せない理由も出す（ExecPlan 028 U4）
    「正式登録」には、登録した本人が登録内容を見られ、補足を書けることと、見せていないときはそのことも出す（ExecPlan 034 U1）
    本人の補足は、面談メモと別の見出しに出す（同 U3）。正式登録の前にも出す（ExecPlan 036 U1）
--}}
@use('App\View\AgentDisplay')
@use('App\View\EngineerLeadDisplay')
<x-layouts::app :title="$lead->name">
    <x-page :heading="$lead->name">
        <x-form-error :name="\App\Http\Controllers\Agent\EngineerLeadInvitationController::ERROR" />
        <x-form-error :name="\App\Http\Controllers\Agent\EngineerLeadFirstContactController::ERROR" />
        <x-form-error :name="\App\Http\Controllers\Agent\EngineerLeadStatusController::ERROR" />
        <x-form-error :name="\App\Http\Controllers\Agent\EngineerLeadInterviewController::ERROR" />
        <x-form-error :name="\App\Http\Controllers\Agent\EngineerLeadInterviewReminderController::ERROR" />
        <x-form-error :name="\App\Http\Controllers\Agent\EngineerLeadNextActionController::ERROR" />
        <x-form-error :name="\App\Http\Controllers\Agent\InterviewNoteErasureController::ERROR" />
        <x-form-error :name="\App\Http\Controllers\Agent\InterviewSupplementLinkController::ERROR" />
        <x-form-error :name="\App\Http\Controllers\Agent\InterviewSupplementErasureController::ERROR" />
        <x-form-error :name="\App\Http\Controllers\Agent\EngineerLeadAcknowledgementController::ERROR" />
        <x-form-error :name="\App\Http\Controllers\Agent\EngineerLeadDeletionController::ERROR" />
        @include('agent.engineers.leads.duplicates')
        <x-section heading="担当者">
            <form method="POST" action="{{ route('agent.engineers.leads.assignee.update', $lead) }}" novalidate>
                @csrf
                @method('PUT')
                <x-stack>
                    <x-select name="assigned_agent_id" label="連絡を受け持つ人" :options="$assignableAgents" :value="$lead->assigned_agent_id" :placeholder="EngineerLeadDisplay::UNASSIGNED" />
                    <x-button variant="secondary">担当者を保存する</x-button>
                </x-stack>
            </form>
        </x-section>
        <x-section heading="初回連絡">
            <x-card>
                <x-description-list>
                    @include('agent.engineers.leads.first-contact-items')
                </x-description-list>
            </x-card>
            @if ($lead->first_contacted_at === null)
                <p><x-button-link :href="route('agent.engineers.leads.first-contact.edit', $lead)">初回連絡を記録する</x-button-link></p>
            @else
                <p><x-link :href="route('agent.engineers.leads.first-contact.edit', $lead)">初回連絡の記録を直す</x-link></p>
            @endif
        </x-section>
        <x-section heading="状態">
            <x-card>
                <x-description-list>
                    <x-description-list.item term="今の状態">{{ EngineerLeadDisplay::stateLabel($lead) }}</x-description-list.item>
                </x-description-list>
            </x-card>
            <p><x-link :href="route('agent.engineers.leads.state.edit', $lead)">状態を変える</x-link></p>
        </x-section>
        <x-section :heading="EngineerLeadDisplay::INTERVIEW">
            <x-card>
                <x-description-list>
                    <x-description-list.item term="面談の候補日時" multiline>{{ $lead->interview_candidates ?? EngineerLeadDisplay::NOT_RECORDED }}</x-description-list.item>
                    <x-description-list.item term="面談の確定日時">{{ EngineerLeadDisplay::dateTime($lead->interview_scheduled_at) }}</x-description-list.item>
                </x-description-list>
            </x-card>
            <p><x-link :href="route('agent.engineers.leads.interview.edit', $lead)">面談の日時を記録する</x-link></p>
        </x-section>
        @include('agent.engineers.leads.interview-reminder')
        <x-section :heading="EngineerLeadDisplay::NEXT_ACTION">
            <x-card>
                <x-description-list>
                    <x-description-list.item term="今の期日">{{ EngineerLeadDisplay::date($lead->next_action_on) }}</x-description-list.item>
                </x-description-list>
            </x-card>
            @if ($engineer === null)
                <p><x-link :href="route('agent.engineers.leads.next-action.edit', $lead)">期日を入れる・変える</x-link></p>
            @elseif ($lead->next_action_on !== null)
                <p>正式登録済みなので、期日を変えることはできません。<x-link :href="route('agent.engineers.leads.next-action.edit', $lead)">期日を空にする画面へ進む</x-link></p>
            @else
                <p>正式登録済みなので、期日は入れられません。</p>
            @endif
        </x-section>
        @include('agent.engineers.leads.interview-notes.listed')
        @include('agent.engineers.leads.supplements')
        <x-section heading="正式登録">
            @if ($engineer !== null)
                <p>正式登録済みです。<x-link :href="route('agent.engineers.show', $engineer)">エンジニアの詳細を見る</x-link></p>
                @if (! $isShownToEngineer)
                    <p>登録フォームのメールアドレスと、正式登録した人のメールアドレスが違うので、登録内容は本人に見せていません。</p>
                @endif
            @elseif ($invitation !== null)
                <p>招待中です。登録リンクの期限は {{ $invitation->expires_at->format('Y-m-d H:i') }}{{ $invitation->isExpired() ? '（期限切れ）' : '' }} です。再発行と取り消しは、エンジニアの一覧の「招待中」からできます。</p>
            @else
                <p><x-button-link :href="route('agent.engineers.leads.invitations.create', $lead)">エンジニアとして招待する</x-button-link></p>
            @endif
            @if ($engineer === null)
                <p>招待から登録した人は、ログインした後、登録フォームに入力された内容（氏名・メールアドレス・居住地・経験年数・スキル・希望する働き方・自由記述メモ）を見られ、面談の補足を書けます。どちらも、招待のメールアドレスが下の「登録内容」と同じときだけです。招待を渡す前に、送り先が本人かを確かめてください。</p>
            @endif
        </x-section>
        <x-section heading="登録内容">
            <x-card>
                <x-description-list>
                    <x-description-list.item term="氏名">{{ $lead->name }}</x-description-list.item>
                    <x-description-list.item term="メールアドレス">{{ $lead->email }}</x-description-list.item>
                    <x-description-list.item term="居住地">{{ $lead->residence ?? '未登録' }}</x-description-list.item>
                    <x-description-list.item term="経験年数">{{ EngineerLeadDisplay::yearsOfExperience($lead->years_of_experience) }}</x-description-list.item>
                    <x-description-list.item term="スキル" multiline>{{ $lead->skills ?? '未登録' }}</x-description-list.item>
                    <x-description-list.item term="希望する働き方" multiline>{{ $lead->desired_work_style ?? '未登録' }}</x-description-list.item>
                    <x-description-list.item term="自由記述メモ" multiline>{{ $lead->profile_text ?? '未登録' }}</x-description-list.item>
                    <x-description-list.item :term="EngineerLeadDisplay::FILE">
                        @if ($file === null)
                            なし
                        @else
                            <x-link :href="route('agent.engineers.leads.file', $lead)">{{ $file->name }}</x-link>（{{ EngineerLeadDisplay::fileSize($file->size) }}）
                            <p>登録フォームから送られたファイルです。ウイルスの検査はしていません。</p>
                        @endif
                    </x-description-list.item>
                    <x-description-list.item term="同意の日時">{{ EngineerLeadDisplay::dateTime($lead->consented_at) }}</x-description-list.item>
                    <x-description-list.item term="同意のときに示した文">{{ $lead->consent_text ?? EngineerLeadDisplay::NOT_RECORDED }}</x-description-list.item>
                </x-description-list>
            </x-card>
        </x-section>
        <x-section heading="登録のメール">
            @forelse ($mails as $mail)
                <x-card>
                    <x-description-list>
                        <x-description-list.item term="種類">{{ $mail->type->label() }}</x-description-list.item>
                        <x-description-list.item term="日時">{{ EngineerLeadDisplay::dateTime($mail->recorded_at) }}</x-description-list.item>
                        <x-description-list.item term="結果">{{ EngineerLeadDisplay::mailResult($mail) }}</x-description-list.item>
                        @if ($mail->sentBy !== null)
                            <x-description-list.item term="送った人">{{ AgentDisplay::name($mail->sentBy) }}</x-description-list.item>
                        @endif
                    </x-description-list>
                </x-card>
            @empty
                <p>{{ EngineerLeadDisplay::NOT_RECORDED }}</p>
            @endforelse
            @include('agent.engineers.leads.resend-acknowledgement')
        </x-section>
        <x-section heading="登録の削除">
            @if ($undeletableReason !== null)
                <p>{{ $undeletableReason }}</p>
            @else
                <p><x-link :href="route('agent.engineers.leads.deletion.show', $lead)">この登録を消す画面へ進む</x-link></p>
            @endif
        </x-section>
        <p><x-link :href="route('agent.engineers.index')">エンジニアの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>
