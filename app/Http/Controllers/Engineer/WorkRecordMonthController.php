<?php

namespace App\Http\Controllers\Engineer;

use App\Models\Contract;
use App\Services\JapaneseHolidays;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * 「稼働」の画面（ExecPlan 015 U1。requirements.md「4.1」、work-record-and-report-design.md「3.5」「3.6」）。
 *
 * 選んだ月（month=年-月。無ければ今日の月）の、本人の稼働記録を契約ごとに出す。終わった契約も、その月に記録があれば出す。
 * 他人の契約と本人の agent_client の契約は、問い合わせで除く（Contract::visibleToEngineer）。
 * 土日と祝日・休日の日は、画面で見分けられるようにする（ExecPlan 019 U3。同「6.3」）
 */
final class WorkRecordMonthController extends WorkRecordController
{
    public function __invoke(Request $request, JapaneseHolidays $holidays): View
    {
        $today = CarbonImmutable::today();
        $month = self::month($request, $today);
        $engineer = self::engineer($request);

        return view('engineer.work-records.index', [
            'month' => $month,
            'today' => $today,
            'holidays' => $holidays,
            // Engineer の無いエンジニアのロールのユーザーには、契約が無い（空状態を出す）
            'contracts' => $engineer === null ? new Collection : Contract::query()
                ->visibleToEngineer($engineer)
                ->withNamesInPeriodOrder()
                ->withWorkRecordsIn($month)
                ->withWorkReportIn($month)
                ->get(),
        ]);
    }

    /**
     * 選んだ月の1日。年月の形でない値（空・配列を含む）は 404
     */
    private static function month(Request $request, CarbonImmutable $today): CarbonImmutable
    {
        return $request->has('month') ? self::monthOf($request->input('month')) : $today->startOfMonth();
    }
}
