<?php

namespace App\Enums;

/**
 * 月次稼働報告の状態（docs/architecture/workflows/work-record-and-report-design.md「5.2」の4つに固定する）
 */
enum WorkReportStatus: string
{
    // エンジニアが確認中。報告の行の無い月もこの状態とみなす（ExecPlan 016 の Decision Log）
    case Draft = 'draft';
    // クライアントの確認待ち
    case Submitted = 'submitted';
    // 差し戻されて、修正待ち
    case Returned = 'returned';
    // クライアントが確認済み
    case Confirmed = 'confirmed';

    /**
     * その月の時間が固まっているか（同「5.2」の編集可否が「不可」の状態）
     */
    public function isFixed(): bool
    {
        return match ($this) {
            self::Submitted, self::Confirmed => true,
            self::Draft, self::Returned => false,
        };
    }

    /**
     * 画面の表記
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft => '下書き',
            self::Submitted => '提出済み',
            self::Returned => '差戻し',
            self::Confirmed => '確認済み',
        };
    }
}
