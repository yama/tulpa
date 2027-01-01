<?php

namespace App\Services;

use App\Enums\EngineerLeadMailResult;
use App\Enums\EngineerLeadStatus;
use App\Enums\InterviewReminderFallback;
use App\Enums\InterviewReminderMode;
use App\Enums\InterviewReminderRefusal;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * 面談のリマインダーを今送ってよいかと、誰へ送るかの判定（ExecPlan 038 U1〜U3。access-control-and-roles.md「6.20」）。画面と、送る操作
 * （SendInterviewReminder）の両方が、この1か所を使う。
 *
 * - 担当者・正式登録・前の記録は、呼ぶたびに DB から読む。見込みは渡された値を使うので、送る操作は、行をロックして読み直したものを渡す
 * - 時刻は、呼んだときの今で決める
 */
final class InterviewReminderRules
{
    /** 渡す見込みで取り出しておく列 */
    public const LEAD_COLUMNS = ['id', 'status', 'assigned_agent_id', 'interview_scheduled_at', 'email', 'reminder_mode'];

    /** 自動で送り始める、面談の当日の時刻（時） */
    public const AUTOMATIC_FROM_HOUR = 8;

    public function __construct(private readonly MailSettings $mail, private readonly RegistrationNoticeSettings $shared, private readonly EngineerRegistrationSettings $registration) {}

    public function judge(EngineerLead $lead): InterviewReminderPlan
    {
        $isRegistered = Engineer::query()->where('engineer_lead_id', $lead->id)->exists();
        $recipient = $this->recipient($lead, $lead->reminder_mode);
        $records = $lead->interviewReminders()->get(['id', 'type', 'result', 'recorded_at', 'interview_scheduled_at', 'sent_by_user_id']);

        $leadRefusal = self::leadRefusal($lead, $isRegistered, $records);
        // 判定と理由が食い違わないよう、1回だけ読む（デモ中かは、そのつど DB から読む）
        $mailProblems = $leadRefusal === null ? $this->mail->refusals() : [];
        $refusal = $leadRefusal ?? ($mailProblems === [] ? $recipient->refusal : InterviewReminderRefusal::MailUnsendable);

        return new InterviewReminderPlan(
            refusal: $refusal,
            problems: match (true) {
                $refusal === InterviewReminderRefusal::MailUnsendable => $mailProblems,
                $refusal === $recipient->refusal => $recipient->problems,
                default => [],
            },
            recipient: $recipient,
            isDueAutomatically: $leadRefusal === null && self::isAutomaticTurn($lead->interview_scheduled_at, $records),
            openedKey: hash('sha256', json_encode([
                $lead->id, $lead->interview_scheduled_at?->format('Y-m-d H:i:s'), $lead->status?->value, $isRegistered, $lead->reminder_mode->value,
                $lead->assigned_agent_id, $recipient->fallback?->name, $recipient->address, $records->last()?->id,
            ], JSON_THROW_ON_ERROR)),
        );
    }

    /**
     * その送り方で送るときの宛先と、宛先か文に書く設定が足りずに送れない理由。別の送り方の宛先へ、代わりに送ることはしない
     */
    public function recipient(EngineerLead $lead, InterviewReminderMode $mode): InterviewReminderRecipient
    {
        if ($mode === InterviewReminderMode::Lead) {
            $problems = $this->registration->senderProblems();

            return new InterviewReminderRecipient($mode, $lead->email, refusal: $problems === [] ? null : InterviewReminderRefusal::SenderMissing, problems: $problems);
        }

        $assignee = $lead->assigned_agent_id === null ? null : User::query()->find($lead->assigned_agent_id, ['id', 'name', 'email', 'role', 'is_active']);
        $fallback = self::fallback($assignee);
        if ($assignee !== null && $fallback === null) {
            return new InterviewReminderRecipient($mode, $assignee->email, agent: $assignee);
        }

        $problems = $this->shared->addressProblems();

        return $problems === []
            ? new InterviewReminderRecipient($mode, $this->shared->address(), fallback: $fallback)
            : new InterviewReminderRecipient($mode, '', fallback: $fallback, refusal: InterviewReminderRefusal::RecipientMissing, problems: $problems);
    }

    /**
     * 担当者へ送れず、共有アドレスへ送る理由（担当者へ送るなら null）
     */
    private static function fallback(?User $assignee): ?InterviewReminderFallback
    {
        return match (true) {
            $assignee === null => InterviewReminderFallback::Unassigned,
            ! in_array($assignee->role, EngineerLead::assignableRoles(), true) => InterviewReminderFallback::NotAssignable,
            $assignee->isDeactivated() => InterviewReminderFallback::Deactivated,
            default => null,
        };
    }

    /**
     * 見込みと前の記録から決まる、送れない理由。設定によらない
     *
     * @param  Collection<int, EngineerLeadMail>  $records  リマインダーの記録（作った順）
     */
    private static function leadRefusal(EngineerLead $lead, bool $isRegistered, Collection $records): ?InterviewReminderRefusal
    {
        $scheduledAt = $lead->interview_scheduled_at;

        return match (true) {
            $isRegistered => InterviewReminderRefusal::Registered,
            $lead->status === EngineerLeadStatus::NotPursued => InterviewReminderRefusal::NotPursued,
            $scheduledAt === null => InterviewReminderRefusal::NotScheduled,
            now()->gte($scheduledAt) => InterviewReminderRefusal::Started,
            now()->lt($scheduledAt->copy()->subDay()->startOfDay()) => InterviewReminderRefusal::TooEarly,
            $records->contains(fn (EngineerLeadMail $mail): bool => self::isFor($mail, $scheduledAt) && $mail->isSending()) => InterviewReminderRefusal::Sending,
            self::isDelivered($records, $scheduledAt, $lead->reminder_mode) => InterviewReminderRefusal::AlreadySent,
            default => null,
        };
    }

    /**
     * 自動で送る時刻になっていて、まだ知らせていないか。面談の時刻の前かなど、手で送るときと同じ条件は leadRefusal() が見る
     *
     * @param  Collection<int, EngineerLeadMail>  $records
     */
    private static function isAutomaticTurn(?CarbonInterface $scheduledAt, Collection $records): bool
    {
        return $scheduledAt !== null
            && now()->gte($scheduledAt->copy()->startOfDay()->setHour(self::AUTOMATIC_FROM_HOUR))
            // どの送り方で送った分も数える。自動の「送れなかった」「送らなかった」と、送れたか分からない分も、知らせた1回に数える。手で「送れなかった」分だけは数えない
            && self::latestFor($records, $scheduledAt)->every(fn (EngineerLeadMail $mail): bool => $mail->sent_by_user_id !== null && $mail->result === EngineerLeadMailResult::Failed);
    }

    /**
     * 最後に届いた知らせが、今の日時のもので、今の送り方で届いたか。送り方を変えた後は、変えた後の送り方で、手で送れる
     *
     * @param  Collection<int, EngineerLeadMail>  $records
     */
    private static function isDelivered(Collection $records, CarbonInterface $scheduledAt, InterviewReminderMode $mode): bool
    {
        return self::latestFor($records, $scheduledAt)->contains(fn (EngineerLeadMail $mail): bool => $mail->type === $mode->mailType() && $mail->result === EngineerLeadMailResult::Sent);
    }

    /**
     * 今の日時の面談の、いちばん新しい記録（まだ知らせていなければ null）。ダッシュボードの「今日の面談」が使う（ExecPlan 038 U4）
     *
     * @param  Collection<int, EngineerLeadMail>  $records  リマインダーの記録（作った順）
     */
    public static function latest(Collection $records, CarbonInterface $scheduledAt): ?EngineerLeadMail
    {
        return self::latestFor($records, $scheduledAt)->last();
    }

    /**
     * 今の日時の面談の記録のうち、別の日時の知らせを最後に送った後（送れたか分からないときを含む）のもの。日時を変えて元に戻したときに、間に別の日時を
     * 知らせていれば、前の分を数えない。前後は、日時でなく記録の id で決める（日時は秒までで、同じ秒に並ぶ）
     *
     * @param  Collection<int, EngineerLeadMail>  $records
     * @return Collection<int, EngineerLeadMail>
     */
    private static function latestFor(Collection $records, CarbonInterface $scheduledAt): Collection
    {
        $lastOther = $records->last(fn (EngineerLeadMail $mail): bool => ! self::isFor($mail, $scheduledAt)
            && in_array($mail->result, [EngineerLeadMailResult::Sent, EngineerLeadMailResult::Pending], true));

        return $records->filter(fn (EngineerLeadMail $mail): bool => self::isFor($mail, $scheduledAt) && $mail->id > ($lastOther->id ?? 0));
    }

    private static function isFor(EngineerLeadMail $mail, CarbonInterface $scheduledAt): bool
    {
        return $mail->interview_scheduled_at?->equalTo($scheduledAt) === true;
    }
}
