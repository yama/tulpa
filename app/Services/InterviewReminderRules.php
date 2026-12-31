<?php

namespace App\Services;

use App\Enums\EngineerLeadMailResult;
use App\Enums\EngineerLeadMailType;
use App\Enums\EngineerLeadStatus;
use App\Enums\InterviewReminderFallback;
use App\Enums\InterviewReminderRefusal;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * 面談のリマインダーを今送ってよいかと、誰へ送るかの判定（ExecPlan 038 U1。access-control-and-roles.md「6.20」）。画面と、送る操作
 * （SendInterviewReminder）の両方が、この1か所を使う。
 *
 * - 担当者・正式登録・前の記録は、呼ぶたびに DB から読む。見込みは渡された値を使うので、送る操作は、行をロックして読み直したものを渡す
 * - 時刻は、呼んだときの今で決める
 */
final class InterviewReminderRules
{
    /** 渡す見込みで取り出しておく列 */
    public const LEAD_COLUMNS = ['id', 'status', 'assigned_agent_id', 'interview_scheduled_at'];

    public function __construct(private readonly MailSettings $mail, private readonly RegistrationNoticeSettings $shared) {}

    public function judge(EngineerLead $lead): InterviewReminderPlan
    {
        $isRegistered = Engineer::query()->where('engineer_lead_id', $lead->id)->exists();
        $assignee = $lead->assigned_agent_id === null ? null : User::query()->find($lead->assigned_agent_id, ['id', 'name', 'email', 'role', 'is_active']);
        $fallback = self::fallback($assignee);
        $records = EngineerLeadMail::query()->where('engineer_lead_id', $lead->id)->whereIn('type', EngineerLeadMailType::interviewReminders())
            ->orderBy('id')->get(['id', 'result', 'recorded_at', 'interview_scheduled_at']);
        $address = match (true) {
            $assignee !== null && $fallback === null => $assignee->email,
            $this->shared->addressProblems() === [] => $this->shared->address(),
            default => '',
        };

        $refusal = self::leadRefusal($lead, $isRegistered, $records) ?? match (true) {
            ! $this->mail->isSendable() => InterviewReminderRefusal::MailUnsendable,
            $address === '' => InterviewReminderRefusal::RecipientMissing,
            default => null,
        };

        return new InterviewReminderPlan(
            refusal: $refusal,
            problems: match ($refusal) {
                InterviewReminderRefusal::MailUnsendable => $this->mail->refusals(),
                InterviewReminderRefusal::RecipientMissing => $this->shared->addressProblems(),
                default => [],
            },
            agent: $fallback === null ? $assignee : null,
            fallback: $fallback,
            address: $address,
            openedKey: hash('sha256', json_encode([
                $lead->interview_scheduled_at?->format('Y-m-d H:i:s'), $lead->status?->value, $isRegistered,
                $lead->assigned_agent_id, $fallback?->name, $address, $records->last()?->id,
            ], JSON_THROW_ON_ERROR)),
        );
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
            self::isDelivered($records, $scheduledAt) => InterviewReminderRefusal::AlreadySent,
            default => null,
        };
    }

    /**
     * 最後に届いた知らせが、今の日時のものか。今の日時の「送った」があっても、それより後に、別の日時の知らせを送っていれば（送れたか分からないときを
     * 含む）false。前後は、日時でなく記録の id で決める（日時は秒までで、同じ秒に並ぶ）
     *
     * @param  Collection<int, EngineerLeadMail>  $records
     */
    private static function isDelivered(Collection $records, CarbonInterface $scheduledAt): bool
    {
        $lastOther = $records->last(fn (EngineerLeadMail $mail): bool => ! self::isFor($mail, $scheduledAt)
            && in_array($mail->result, [EngineerLeadMailResult::Sent, EngineerLeadMailResult::Pending], true));

        return $records->contains(fn (EngineerLeadMail $mail): bool => self::isFor($mail, $scheduledAt)
            && $mail->result === EngineerLeadMailResult::Sent && $mail->id > ($lastOther->id ?? 0));
    }

    private static function isFor(EngineerLeadMail $mail, CarbonInterface $scheduledAt): bool
    {
        return $mail->interview_scheduled_at?->equalTo($scheduledAt) === true;
    }
}
