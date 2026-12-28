<?php

namespace App\Http\Controllers\Engineer;

use App\Models\Contract;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * エンジニアのホーム（ExecPlan 013 U3・U4。requirements.md「5.2.1」、work-record-and-report-design.md「3.1」「3.2」「3.5」）。
 *
 * 出すのは、本人の稼働中の契約と、今日の作業中の区間を持つ契約（Contract::shownOnEngineerHome）の、今日の区間と合計と、
 * 今月の累計と月末見込み（ExecPlan 016 U3。同「6.1」）と、
 * 差し戻された稼働報告（WorkReport::returnedOnEngineerHome。終わった契約の分も含む。ExecPlan 017 U2。同「5.5」）。
 * 単価などの契約の条件は取り出さない。前日以前の作業中の区間は出さない（催促になる。ExecPlan 013 の Decision Log）
 */
final class HomeController extends WorkRecordController
{
    public function __invoke(Request $request): View
    {
        $today = CarbonImmutable::today();
        $contracts = self::contractsOnHome($request, $today);
        $engineer = self::engineer($request);

        return view('engineer.dashboard', [
            'returnedReports' => $engineer === null ? new Collection : WorkReport::query()->returnedOnEngineerHome($engineer)->get(),
            'contracts' => $contracts,
            'month' => $today,
            'monthRecords' => self::monthRecords($contracts, $today),
        ]);
    }

    /**
     * $contracts の $month の月の区間を、契約の id ごとに分ける（区間の無い契約は入らない）。全部の契約の分を1回の問い合わせで読む
     *
     * @param  Collection<int, Contract>  $contracts
     * @return Collection<int, Collection<int, WorkRecord>>
     */
    private static function monthRecords(Collection $contracts, CarbonImmutable $month): Collection
    {
        return WorkRecord::query()
            ->whereIn('contract_id', $contracts->pluck('id'))
            ->inMonth($month)
            ->get(['id', 'contract_id', 'work_date', 'start_time', 'end_time'])
            ->toBase()
            ->groupBy(fn (WorkRecord $record): int => $record->contract_id);
    }
}
