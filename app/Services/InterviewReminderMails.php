<?php

namespace App\Services;

use App\Enums\InterviewReminderMode;
use App\Mail\InterviewReminderAgentMail;
use App\Mail\InterviewReminderLeadMail;
use App\Models\EngineerLead;
use Carbon\CarbonInterface;

/**
 * 面談のリマインダーのメールを、送り方ごとに作る（ExecPlan 038 U3。access-control-and-roles.md「6.20」）。送る操作と、送り方を変える画面の見本の
 * 両方が、この1か所を使う（見本と、届く文を食い違わせない）
 */
final class InterviewReminderMails
{
    public function __construct(private readonly LinkIssuance $links, private readonly EngineerRegistrationSettings $registration) {}

    public function make(InterviewReminderRecipient $recipient, int $leadId, CarbonInterface $scheduledAt, bool $isToday): InterviewReminderAgentMail|InterviewReminderLeadMail
    {
        return match ($recipient->mode) {
            InterviewReminderMode::Agent => new InterviewReminderAgentMail(
                $scheduledAt,
                isToday: $isToday,
                fallback: $recipient->fallback,
                url: $this->links->publicUrl('agent.engineers.leads.show', ['engineerLead' => (string) $leadId]),
            ),
            InterviewReminderMode::Lead => new InterviewReminderLeadMail($scheduledAt, isToday: $isToday, companyName: $this->registration->companyName(), contactPoint: $this->registration->contact()),
        };
    }

    /**
     * 面談の当日に送る文の見本。確定日時が無ければ、明日の10時の面談を例にする
     *
     * @return array{subject: string, body: string}
     */
    public function sample(EngineerLead $lead, InterviewReminderRecipient $recipient): array
    {
        $mail = $this->make($recipient, $lead->id, $lead->interview_scheduled_at ?? now()->addDay()->setTime(10, 0), isToday: true);

        return ['subject' => (string) $mail->envelope()->subject, 'body' => trim($mail->sampleText())];
    }
}
