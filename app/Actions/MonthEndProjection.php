<?php

namespace App\Actions;

use App\Models\WorkRecord;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * 月末見込み（ExecPlan 016 U3。work-record-and-report-design.md「6.1」、open-questions.md「2.2」「7.17」）。
 * 最後に記録した日までのペースが月末まで続くとみなした、その月の稼働時間を求める
 *
 * - 式は「累計 × その月の平日数 ÷ 最後に記録した日までの平日数」。分の整数で計算し、1分未満は切り捨てる
 * - 平日は月曜から金曜（祝日も数える）で、その月のうち契約の期間内の日だけを数える
 * - 累計と最後に記録した日は、作業終了のある区間だけで求める。契約の期間外になった区間（途中終了など）も累計に入れる
 */
final class MonthEndProjection
{
    /**
     * 月末見込み（分）。作業終了のある区間が無いか、最後に記録した日までの平日が0日なら、求められないので null
     *
     * @param  Collection<int, WorkRecord>  $records  1つの契約の1か月分の区間
     * @param  CarbonInterface  $startDate  契約の開始日
     * @param  CarbonInterface  $endDate  契約の終了日
     */
    public static function minutes(Collection $records, CarbonInterface $startDate, CarbonInterface $endDate): ?int
    {
        $lastDate = $records
            ->reject(fn (WorkRecord $record): bool => $record->isInProgress())
            ->max(fn (WorkRecord $record): string => $record->work_date->toDateString());

        if (! is_string($lastDate)) {
            return null;
        }

        $lastDay = CarbonImmutable::parse($lastDate);
        $firstDay = $lastDay->startOfMonth()->max($startDate);
        $elapsedWeekdays = self::weekdays($firstDay, $lastDay->min($endDate));

        return $elapsedWeekdays === 0
            ? null
            : intdiv(WorkRecordRules::totalMinutes($records) * self::weekdays($firstDay, $lastDay->endOfMonth()->min($endDate)), $elapsedWeekdays);
    }

    /**
     * $from から $to まで（両端を含む）の平日の日数。$to が $from より前なら 0
     */
    private static function weekdays(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $count = 0;
        for ($day = $from->startOfDay(); $day <= $to; $day = $day->addDay()) {
            $count += $day->isWeekday() ? 1 : 0;
        }

        return $count;
    }
}
