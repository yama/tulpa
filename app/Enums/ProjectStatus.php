<?php

namespace App\Enums;

/**
 * 案件の状態（docs/architecture/workflows/project-contract-lifecycle.md「3」の最低限の3つ）。
 * 契約から導かず、人が選ぶ（ExecPlan 010 の Decision Log）
 */
enum ProjectStatus: string
{
    case BeforeStart = 'before_start';
    case Active = 'active';
    case Ended = 'ended';

    /**
     * 画面の表記（ExecPlan 011 U3）
     */
    public function label(): string
    {
        return match ($this) {
            self::BeforeStart => '稼働前',
            self::Active => '稼働中',
            self::Ended => '終了',
        };
    }
}
