<?php

namespace App\Actions;

use App\Models\WorkRecord;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * 終わった区間の、直せる値（契約・日付・作業開始・作業終了。ExecPlan 015 U3）。時刻は日本時間の 'H:i:s'（秒は 00）
 */
final readonly class WorkRecordValues
{
    public function __construct(
        public int $contractId,
        public CarbonImmutable $workDate,
        public string $startTime,
        public string $endTime,
    ) {}

    /**
     * 記録の今の値（作業終了のある区間だけに使う）
     */
    public static function of(WorkRecord $record): self
    {
        return new self(
            $record->contract_id,
            ContractRules::date($record->work_date),
            $record->start_time,
            $record->end_time ?? throw new LogicException("稼働記録 {$record->id} に作業終了が無い"),
        );
    }

    /**
     * 4つの値を1つの文字列にしたもの。値が同じかを比べるのに使い、編集の画面は開いた時点のものを一緒に送る
     */
    public function key(): string
    {
        return implode(' ', [$this->contractId, $this->workDate->toDateString(), $this->startTime, $this->endTime]);
    }
}
