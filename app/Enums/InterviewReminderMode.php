<?php

namespace App\Enums;

/**
 * 面談のリマインダーの送り方。見込みごとに1つ持つ（ExecPlan 038 U3。access-control-and-roles.md「6.20」）
 */
enum InterviewReminderMode: string
{
    case Agent = 'agent';
    case Lead = 'lead';

    /**
     * 画面の表記
     */
    public function label(): string
    {
        return match ($this) {
            self::Agent => '担当者へ知らせる',
            self::Lead => '本人へ送る',
        };
    }

    /**
     * この送り方で残す記録の種類
     */
    public function mailType(): EngineerLeadMailType
    {
        return match ($this) {
            self::Agent => EngineerLeadMailType::InterviewReminderAgent,
            self::Lead => EngineerLeadMailType::InterviewReminderLead,
        };
    }
}
