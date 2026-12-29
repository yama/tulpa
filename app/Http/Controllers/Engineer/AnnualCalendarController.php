<?php

namespace App\Http\Controllers\Engineer;

use App\Models\WorkRecord;
use App\Services\AnnualCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 年間カレンダー（ExecPlan 019 U1・U2。requirements.md「5.2.2」、work-record-and-report-design.md「6.3」）。
 *
 * 選んだ年（year=年。無ければ日本時間の今年）の12か月の、土日・祝日と、月ごとの営業日数・標準稼働時間（目安）を出す。
 * 数字は暦だけから決まり、契約にも記録にもよらない。本人の稼働記録のある日には印を付ける
 */
final class AnnualCalendarController extends WorkRecordController
{
    private const FIRST_YEAR = 1000;

    private const LAST_YEAR = 9999;

    public function __invoke(Request $request, AnnualCalendar $calendar): View
    {
        $year = self::year($request);

        return view('engineer.work-records.calendar', [
            'year' => $year,
            // 4桁で表せない年へは進めない（開くと 404 になるリンクを出さない）
            'previousYear' => $year > self::FIRST_YEAR ? $year - 1 : null,
            'nextYear' => $year < self::LAST_YEAR ? $year + 1 : null,
            'months' => $calendar->months($year, self::recordedDates($request, $year)),
            'reflectsHolidays' => $calendar->reflectsHolidays($year),
        ]);
    }

    /**
     * 印を付ける日。Engineer の無いエンジニアのロールのユーザーには、記録が無い
     *
     * @return list<string>
     */
    private static function recordedDates(Request $request, int $year): array
    {
        $engineer = self::engineer($request);

        return $engineer === null ? [] : array_values(WorkRecord::query()
            ->markedOnAnnualCalendar($engineer, $year)
            ->get()
            ->map(fn (WorkRecord $record): string => $record->work_date->toDateString())
            ->all());
    }

    /**
     * 選んだ年。4桁の年の形でない値（空・配列・0000 を含む）は 404
     */
    private static function year(Request $request): int
    {
        if (! $request->has('year')) {
            return CarbonImmutable::today()->year;
        }

        $value = $request->input('year');
        abort_unless(is_string($value) && preg_match('/\A[1-9]\d{3}\z/', $value) === 1, 404);

        return (int) $value;
    }
}
