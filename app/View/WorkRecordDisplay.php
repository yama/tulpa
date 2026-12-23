<?php

namespace App\View;

use App\Models\Contract;
use App\Models\WorkRecord;

/**
 * 稼働記録の画面に出す値（ExecPlan 013 U3）。時刻・区間・日の合計の表記を返す
 */
final class WorkRecordDisplay
{
    /** 操作が稼働記録の規則に反して拒否したときの誤りの文のキー（欄に結び付かない誤り） */
    public const RULE_ERROR = 'work_record';

    /**
     * 時刻の表記（例: 9:00）。$time は WorkRecord の 'H:i:s' の時刻
     */
    public static function time(string $time): string
    {
        return (int) substr($time, 0, 2).':'.substr($time, 3, 2);
    }

    /**
     * 区間の表記（例: 9:00〜12:00。作業中の区間は 13:00〜作業中）
     */
    public static function segment(WorkRecord $record): string
    {
        return self::time($record->start_time).'〜'.($record->end_time === null ? '作業中' : self::time($record->end_time));
    }

    /**
     * 読み込んだ区間（Contract::withWorkRecordsOn）の合計の表記（例: 8時間0分）。終わった区間の和で、作業中の区間があれば数えていないと添える
     */
    public static function total(Contract $contract): string
    {
        $minutes = 0;
        foreach ($contract->workRecords as $record) {
            $minutes += $record->minutes() ?? 0;
        }

        return intdiv($minutes, 60).'時間'.($minutes % 60).'分'.(self::isInProgress($contract) ? '（作業中の区間は含みません）' : '');
    }

    /**
     * 読み込んだ区間（Contract::withWorkRecordsOn）に作業中のものがあるか（出すボタンを決める）
     */
    public static function isInProgress(Contract $contract): bool
    {
        return $contract->workRecords->contains(fn (WorkRecord $record): bool => $record->isInProgress());
    }
}
