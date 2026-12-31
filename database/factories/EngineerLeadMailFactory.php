<?php

namespace Database\Factories;

use App\Enums\EngineerLeadMailReason;
use App\Enums\EngineerLeadMailResult;
use App\Enums\EngineerLeadMailType;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EngineerLeadMail>
 */
class EngineerLeadMailFactory extends Factory
{
    /**
     * モデルの既定の状態（送った通知）
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'engineer_lead_id' => EngineerLead::factory(),
            'type' => EngineerLeadMailType::RegistrationNotice,
            'result' => EngineerLeadMailResult::Sent,
            'reason' => null,
            'recorded_at' => now(),
            'sent_by_user_id' => null,
            'interview_scheduled_at' => null,
        ];
    }

    /**
     * 受付完了メール
     */
    public function acknowledgement(): static
    {
        return $this->state(['type' => EngineerLeadMailType::RegistrationAcknowledgement]);
    }

    /**
     * 担当者への面談のリマインダー
     */
    public function agentReminder(CarbonInterface|string $scheduledAt): static
    {
        return $this->state(['type' => EngineerLeadMailType::InterviewReminderAgent, 'interview_scheduled_at' => $scheduledAt]);
    }

    /**
     * 本人への面談のリマインダー
     */
    public function leadReminder(CarbonInterface|string $scheduledAt): static
    {
        return $this->state(['type' => EngineerLeadMailType::InterviewReminderLead, 'interview_scheduled_at' => $scheduledAt]);
    }

    public function pending(): static
    {
        return $this->state(['result' => EngineerLeadMailResult::Pending]);
    }

    public function failed(EngineerLeadMailReason $reason = EngineerLeadMailReason::Undelivered): static
    {
        return $this->state(['result' => EngineerLeadMailResult::Failed, 'reason' => $reason]);
    }

    public function skipped(EngineerLeadMailReason $reason = EngineerLeadMailReason::AddressMissing): static
    {
        return $this->state(['result' => EngineerLeadMailResult::Skipped, 'reason' => $reason]);
    }
}
