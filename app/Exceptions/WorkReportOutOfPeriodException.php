<?php

namespace App\Exceptions;

use App\Models\WorkRecord;
use Illuminate\Support\Collection;

/**
 * 契約の期間外の記録があって、稼働報告を確認できないときの例外（ExecPlan 017 U1。work-record-and-report-design.md「5.3」「5.5」）。
 *
 * 文には日付も時刻も入れない（クライアント担当者には、どの記録かを見せない）。どの記録かは、見せてよい画面だけが $records から出す
 */
final class WorkReportOutOfPeriodException extends WorkRecordRuleViolationException
{
    /**
     * @param  Collection<int, WorkRecord>  $records  期間外の記録
     */
    public function __construct(string $message, public readonly Collection $records)
    {
        parent::__construct($message);
    }
}
