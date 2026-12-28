<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * 年間カレンダー（ExecPlan 019。work-record-and-report-design.md「6.3」）。1年の月と日を、祝日の名前を付けて並べる
 */
final class AnnualCalendar
{
    public function __construct(private readonly JapaneseHolidays $holidays) {}

    /**
     * 1月から12月まで
     *
     * @return list<CalendarMonth>
     */
    public function months(int $year): array
    {
        return array_map(
            fn (int $month): CalendarMonth => $this->month(CarbonImmutable::parse(sprintf('%04d-%02d-01', $year, $month))),
            range(CarbonInterface::JANUARY, CarbonInterface::DECEMBER),
        );
    }

    /**
     * その年の祝日を反映しているか。false なら、営業日数は土日だけを除いた数字になる
     */
    public function reflectsHolidays(int $year): bool
    {
        return $this->holidays->coversYear($year);
    }

    private function month(CarbonImmutable $firstDay): CalendarMonth
    {
        return new CalendarMonth(array_map(function (int $offset) use ($firstDay): CalendarDay {
            $date = $firstDay->addDays($offset);

            return new CalendarDay($date, $this->holidays->nameOn($date));
        }, range(0, $firstDay->daysInMonth - 1)));
    }
}
