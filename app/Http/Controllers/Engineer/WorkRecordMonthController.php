<?php

namespace App\Http\Controllers\Engineer;

use App\Models\Contract;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * 「稼働」の画面（ExecPlan 015 U1。requirements.md「4.1」、work-record-and-report-design.md「3.5」「3.6」）。
 *
 * 選んだ月（month=年-月。無ければ今日の月）の、本人の稼働記録を契約ごとに出す。終わった契約も、その月に記録があれば出す。
 * 他人の契約と本人の agent_client の契約は、問い合わせで除く（Contract::visibleToEngineer）
 */
final class WorkRecordMonthController extends WorkRecordController
{
    public function __invoke(Request $request): View
    {
        $today = CarbonImmutable::today();
        $month = self::month($request, $today);
        $engineer = self::engineer($request);

        return view('engineer.work-records.index', [
            'month' => $month,
            'today' => $today,
            // Engineer の無いエンジニアのロールのユーザーには、契約が無い（空状態を出す）
            'contracts' => $engineer === null ? new Collection : Contract::query()
                ->visibleToEngineer($engineer)
                ->withNamesInPeriodOrder()
                ->withWorkRecordsIn($month)
                ->get(),
        ]);
    }

    /**
     * 選んだ月の1日。年月の形でない値（空・配列を含む）は 404
     */
    private static function month(Request $request, CarbonImmutable $today): CarbonImmutable
    {
        if (! $request->has('month')) {
            return $today->startOfMonth();
        }

        $value = $request->input('month');
        abort_unless(is_string($value) && preg_match('/\A[1-9]\d{3}-(0[1-9]|1[0-2])\z/', $value) === 1, 404);

        return CarbonImmutable::parse($value.'-01');
    }
}
