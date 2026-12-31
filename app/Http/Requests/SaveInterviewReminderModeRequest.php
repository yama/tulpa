<?php

namespace App\Http\Requests;

use App\Enums\InterviewReminderMode;
use App\View\EngineerLeadDisplay;
use Illuminate\Validation\Rule;

/**
 * 面談のリマインダーの送り方を変える入力（ExecPlan 038 U3。access-control-and-roles.md「6.20」）
 */
final class SaveInterviewReminderModeRequest extends EngineerLeadRecordRequest
{
    public const OPENED_KEY = 'opened_reminder_mode';

    protected const SCREEN = 'agent.engineers.leads.interview-reminder.mode.edit';

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [EngineerLeadDisplay::REMINDER_MODE_FIELD => ['bail', 'required', 'string', Rule::enum(InterviewReminderMode::class)]];
    }

    public function mode(): InterviewReminderMode
    {
        return InterviewReminderMode::from($this->string(EngineerLeadDisplay::REMINDER_MODE_FIELD)->toString());
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [EngineerLeadDisplay::REMINDER_MODE_FIELD.'.*' => 'リマインダーの送り方は、選択肢から選んでください。'];
    }
}
