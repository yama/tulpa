<?php

namespace App\View;

use Carbon\CarbonInterface;

/**
 * 見込みエンジニアの画面に出す値の表記（ExecPlan 028 U1）
 */
final class EngineerLeadDisplay
{
    /** 日時や同意の記録が無いときの表記 */
    public const NOT_RECORDED = '記録なし';

    /**
     * 日時の表記（例: 2027-01-05 10:00）
     */
    public static function dateTime(?CarbonInterface $time): string
    {
        return $time?->format('Y-m-d H:i') ?? self::NOT_RECORDED;
    }

    /**
     * 経験年数の表記（例: 8年）。0年は「未登録」と分ける
     */
    public static function yearsOfExperience(?int $years): string
    {
        return $years === null ? '未登録' : "{$years}年";
    }
}
