<?php

namespace App\Enums;

/**
 * 稼働報告の履歴に残す操作の種類（ExecPlan 017 U1。work-record-and-report-design.md「5.5」）
 */
enum WorkReportEventType: string
{
    // エンジニアの提出（再提出を含む）
    case Submitted = 'submitted';
    // 差戻し。コメントが付く
    case Returned = 'returned';
    // 確認
    case Confirmed = 'confirmed';

    /**
     * 画面の表記
     */
    public function label(): string
    {
        return match ($this) {
            self::Submitted => '提出',
            self::Returned => '差戻し',
            self::Confirmed => '確認',
        };
    }
}
