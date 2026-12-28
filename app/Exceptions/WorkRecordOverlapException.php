<?php

namespace App\Exceptions;

use App\Models\WorkRecord;
use Illuminate\Support\Collection;

/**
 * 書き換えた後の区間が、同じ契約の同じ日のほかの区間と時間が重なるときの例外（ExecPlan 021。work-record-and-report-design.md「3.7」）。
 *
 * どの区間と重なるかを入れた文は、画面の表記を使うので WorkRecordDisplay::ruleError() が $records から組む
 */
final class WorkRecordOverlapException extends WorkRecordRuleViolationException
{
    /**
     * @param  Collection<int, WorkRecord>  $records  重なる区間（1件以上。同じ日で、開始の順）
     */
    public function __construct(public readonly Collection $records)
    {
        parent::__construct('同じ契約の同じ日の稼働記録と時間が重なります。');
    }
}
