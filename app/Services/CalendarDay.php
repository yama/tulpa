<?php

namespace App\Services;

use Carbon\CarbonImmutable;

/**
 * 年間カレンダーの1日（ExecPlan 019）
 */
final readonly class CalendarDay
{
    /**
     * @param  string|null  $holidayName  祝日・休日の名前。祝日・休日でないか、祝日が未反映の年なら null
     * @param  bool  $hasRecord  本人の稼働記録があり、印を付ける日か（ExecPlan 019 U2。WorkRecord::markedOnAnnualCalendar）
     */
    public function __construct(
        public CarbonImmutable $date,
        public ?string $holidayName,
        public bool $hasRecord,
    ) {}

    /**
     * 営業日か（月曜から金曜で、祝日・休日でない日。work-record-and-report-design.md「6.3」）
     */
    public function isBusinessDay(): bool
    {
        return $this->date->isWeekday() && $this->holidayName === null;
    }
}
