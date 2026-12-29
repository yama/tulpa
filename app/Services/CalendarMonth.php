<?php

namespace App\Services;

use Carbon\CarbonInterface;

/**
 * 年間カレンダーの1か月。営業日数と標準稼働時間の規則の正本は work-record-and-report-design.md「6.3」（仮決め。open-questions.md「2.5」）。
 * どちらも契約の期間によらず、月全体で数える。祝日も平日と数える月末見込み（MonthEndProjection）とは別の数え方
 */
final readonly class CalendarMonth
{
    /** 標準稼働時間の目安に使う、営業日1日あたりの時間 */
    public const HOURS_PER_BUSINESS_DAY = 8;

    /**
     * @param  non-empty-list<CalendarDay>  $days  1日から月末までの日
     */
    public function __construct(public array $days) {}

    /**
     * 営業日数
     */
    public function businessDays(): int
    {
        return count(array_filter($this->days, fn (CalendarDay $day): bool => $day->isBusinessDay()));
    }

    /**
     * 標準稼働時間（目安）
     */
    public function standardHours(): int
    {
        return $this->businessDays() * self::HOURS_PER_BUSINESS_DAY;
    }

    /**
     * 祝日・休日（日付の順）
     *
     * @return list<CalendarDay>
     */
    public function holidays(): array
    {
        return array_values(array_filter($this->days, fn (CalendarDay $day): bool => $day->holidayName !== null));
    }

    /**
     * 月曜から日曜の7日ずつに分けた日。前の月と次の月に当たるところは null
     *
     * @return list<non-empty-list<CalendarDay|null>>
     */
    public function weeks(): array
    {
        $blanks = $this->days[0]->date->dayOfWeekIso - 1;
        $weeks = array_chunk([...array_fill(0, $blanks, null), ...$this->days], CarbonInterface::DAYS_PER_WEEK);

        return array_map(fn (array $week): array => array_pad($week, CarbonInterface::DAYS_PER_WEEK, null), $weeks);
    }
}
