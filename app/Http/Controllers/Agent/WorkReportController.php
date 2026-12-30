<?php

namespace App\Http\Controllers\Agent;

use App\Actions\ConfirmWorkReport;
use App\Actions\ReturnWorkReport;
use App\Actions\SubmitWorkReport;
use App\Enums\WorkReportStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReviewWorkReportRequest;
use App\Models\Contract;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\View\ContractDisplay;
use App\View\OldInputScreen;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * エージェントとオーナーが、契約の1か月分の稼働記録と稼働報告を見る画面（ExecPlan 017 U3。work-record-and-report-design.md「5.5」）。
 *
 * 現場指定のファイルで出した月には、2つの合計と、提出ごとのファイルを出す（ExecPlan 022 U3。取り出しは WorkReportFileController）。
 * 提出前の月も見せる。記録を変える操作と提出は作らない。agent_client の契約・無い契約・無い報告は 404（WorkReportPolicy）。年月の形でない月も 404。
 * 確認と差戻しは WorkReportConfirmController・WorkReportReturnController
 */
final class WorkReportController extends Controller
{
    /** 月の画面に要る契約の列（単価などの条件は読まない） */
    private const CONTRACT_COLUMNS = ['id', 'project_id', 'engineer_id', 'contract_party_type', 'start_date', 'end_date'];

    public function show(Request $request, string $contract, string $month): View
    {
        $role = self::user($request)->role;
        $target = self::monthOf($month);

        // 契約の判定・記録・報告・履歴を同じ時点で読む。間に差戻しや再提出が入っても、違う時点の値を並べない
        // （REPEATABLE READ の、トランザクションの最初の読み取りの時点にそろう）
        [$model, $records, $report, $events, $outOfPeriod] = DB::transaction(function () use ($contract, $target): array {
            $model = Contract::query()->findOrFail($contract, self::CONTRACT_COLUMNS);
            Gate::authorize('view', [WorkReport::class, $model]);
            $report = SubmitWorkReport::report($model->id, $target)?->load('file:id,name');

            return [
                ContractDisplay::loadForScreen($model),
                SubmitWorkReport::records($model->id, $target),
                $report,
                $report === null ? new Collection : WorkReportEvent::query()->whereBelongsTo($report)->withNamesNewestFirst()->get(),
                ConfirmWorkReport::recordsOutOfPeriod($model, $target),
            ];
        });

        OldInputScreen::keepOnlyFor($request, route('agent.clients.contracts.work-reports.show', [$model, WorkRecordDisplay::monthValue($target)]));
        $isMonthOutOfPeriod = ConfirmWorkReport::isMonthOutOfPeriod($model, $target);

        return view('agent.work-reports.show', [
            'contract' => $model,
            'month' => $target,
            'today' => CarbonImmutable::today(),
            'records' => $records,
            'report' => $report,
            'events' => $events,
            'outOfPeriod' => $outOfPeriod,
            'isMonthOutOfPeriod' => $report !== null && $isMonthOutOfPeriod,
            'canConfirm' => $report !== null && ConfirmWorkReport::isConfirmable($report->status) && ! $isMonthOutOfPeriod && $outOfPeriod->isEmpty(),
            'canReturn' => $report !== null && ReturnWorkReport::isReturnable($role, $report->status),
            'isConfirmed' => $report?->status === WorkReportStatus::Confirmed,
            'openedKey' => $report === null ? '' : ReviewWorkReportRequest::openedKeyToSend($request, $report),
        ]);
    }
}
