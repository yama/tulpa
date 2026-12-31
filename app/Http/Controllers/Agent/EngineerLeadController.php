<?php

namespace App\Http\Controllers\Agent;

use App\Actions\DeleteEngineerLead;
use App\Actions\InterviewSupplementLinkRules;
use App\Actions\ResendRegistrationAcknowledgement;
use App\Enums\EngineerLeadMailType;
use App\Http\Controllers\Controller;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\InterviewNote;
use App\Models\InterviewSupplement;
use App\Models\User;
use App\Services\EngineerLeadDuplicates;
use App\Services\InterviewReminderRules;
use App\Services\OwnEngineerLead;
use App\View\AgentDisplay;
use App\View\OldInputScreen;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 見込みエンジニアの詳細（ExecPlan 011 U7。requirements.md「5.3.3」）。一覧はエンジニアの一覧の画面に並べる。
 * ルートのロールの制限（オーナーとエージェント）に加えて、Policy を通す。招待への入口か、今の状態（招待中・正式登録済み）と（ExecPlan 023 U3）、
 * 担当者の選択肢・初回連絡の今の記録も出す（ExecPlan 028 U3）、重複の候補・消す操作か消せない理由も出す（同 U4）。面談メモも並べる（ExecPlan 029 U3）。正式登録した本人に登録内容を見せていないときは、そのことも出す（ExecPlan 034 U1）。本人の補足も、面談メモと分けて並べる（同 U3）。正式登録の前にリンクから届いた文も含む（ExecPlan 036 U1）。補足を書くリンクを出す入口か、今のリンクの期限と通数か、出せない理由も出す（同 U2・U3）。
 * 添えられたファイルの名前と大きさ（ExecPlan 031 U1）と、登録のメールの記録（ExecPlan 033 U1）も出す。受付完了メールは送り直せ、送れない設定なら理由を出す（同 U3）。面談のリマインダーは、宛先・送れない理由・記録を出す（ExecPlan 038 U1）。登録内容の編集は作らない（access-control-and-roles.md「6.10」）
 */
final class EngineerLeadController extends Controller
{
    public function show(Request $request, EngineerLead $engineerLead, EngineerLeadDuplicates $duplicates, ResendRegistrationAcknowledgement $resend, InterviewSupplementLinkRules $supplementLinks, InterviewReminderRules $reminderRules): View
    {
        Gate::authorize('view', $engineerLead);
        Gate::authorize('viewAny', InterviewNote::class);
        Gate::authorize('viewAny', InterviewSupplement::class);
        OldInputScreen::keepOnlyFor($request, route('agent.engineers.leads.show', $engineerLead));

        $registeredUser = OwnEngineerLead::registeredUser($engineerLead);

        return view('agent.engineers.leads.show', [
            'lead' => $engineerLead,
            'assignableAgents' => $engineerLead->assignableAgents()->orderBy('id')->get(AgentDisplay::NAME_COLUMNS)
                ->mapWithKeys(fn (User $agent): array => [$agent->id => AgentDisplay::name($agent)])->all(),
            'duplicateLeads' => $duplicates->leads($engineerLead),
            'duplicateAccount' => $duplicates->account($engineerLead),
            'undeletableReason' => DeleteEngineerLead::blockedReason($engineerLead),
            'engineer' => $registeredUser?->engineer,
            'isShownToEngineer' => $registeredUser !== null && OwnEngineerLead::isOwn($registeredUser, $engineerLead),
            'resendProblems' => $resend->settingsProblems(),
            'file' => $engineerLead->file()->first(['id', 'engineer_lead_id', 'name', 'size']),
            'interviewNotes' => $engineerLead->interviewNotes()->withNamesNewestFirst()->get(),
            'mails' => self::mails($engineerLead, EngineerLeadMailType::registration()),
            'reminder' => $reminderRules->judge($engineerLead),
            'reminderMails' => self::mails($engineerLead, EngineerLeadMailType::interviewReminders()),
            'supplements' => $engineerLead->interviewSupplements()->with('erasedBy:id,name')->newestFirst()->get(),
            'supplementLinkProblems' => $supplementLinks->problems(),
            'supplementLink' => $engineerLead->interviewSupplementLink()->first(['id', 'token_hash', 'expires_at', 'received_count']),
            'invitation' => $engineerLead->invitation()->first(['id', 'engineer_lead_id', 'expires_at']),
        ]);
    }

    /**
     * メールの記録（新しい順。送った人の氏名も）
     *
     * @param  list<EngineerLeadMailType>  $types
     * @return Collection<int, EngineerLeadMail>
     */
    private static function mails(EngineerLead $lead, array $types): Collection
    {
        return $lead->mails()->whereIn('type', $types)->newestFirst()
            ->with(['sentBy' => fn ($query) => $query->select(AgentDisplay::NAME_COLUMNS)])
            ->get(['id', 'engineer_lead_id', 'type', 'result', 'reason', 'recorded_at', 'interview_scheduled_at', 'sent_by_user_id']);
    }
}
