<?php

namespace App\Enums;

/**
 * 面談のリマインダーを、担当者でなく共有アドレスへ送る理由（ExecPlan 038 U1。access-control-and-roles.md「6.20」）
 */
enum InterviewReminderFallback
{
    case Unassigned;
    case Deactivated;
    case NotAssignable;

    /**
     * 画面とメールの表記（「、共有アドレスへ送ります」などが続く）。担当者の氏名は入れない
     */
    public function because(): string
    {
        return match ($this) {
            self::Unassigned => '担当者が未定なので',
            self::Deactivated => '担当者が無効になっているので',
            self::NotAssignable => '担当者がエージェントでもオーナーでもなくなっているので',
        };
    }
}
