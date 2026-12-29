<?php

namespace App\Http\Controllers\Agent;

use App\Actions\ConfirmWorkReport;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Exceptions\WorkReportOutOfPeriodException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReviewWorkReportRequest;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\View\Notice;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;

/**
 * エージェントとオーナーが稼働報告を確認する（ExecPlan 017 U3）。操作はクライアント担当者と共通で、外側のトランザクションで包まない。
 * 期間外の記録で確認できないときは、クライアント担当者の画面と違い、どの記録かも伝える（work-record-and-report-design.md「5.5」）
 */
final class WorkReportConfirmController extends Controller
{
    public function __invoke(ReviewWorkReportRequest $request, ConfirmWorkReport $confirm): RedirectResponse
    {
        $now = CarbonImmutable::now();
        $report = $request->workReport();
        $redirect = redirect()->route('agent.clients.contracts.work-reports.show', [$report->contract_id, WorkRecordDisplay::monthValue($report->target_month)]);

        try {
            $confirm->handle($request->actor(), $report, $request->openedKey(), $now);
        } catch (WorkReportOutOfPeriodException $exception) {
            return $redirect->withErrors([WorkRecordDisplay::RULE_ERROR => $exception->getMessage().self::recordsOf($exception, $report, $now)]);
        } catch (WorkRecordRuleViolationException $exception) {
            return $redirect->withErrors([WorkRecordDisplay::RULE_ERROR => $exception->getMessage()]);
        }

        return $redirect->with(Notice::SESSION_KEY, WorkRecordDisplay::month($report->target_month).'の稼働報告を確認しました');
    }

    /**
     * 確認を拒否した、期間外の記録の文（どの契約の、どの日のどの区間か）。期間外の記録が無ければ空（月の全部が期間の外なことは、移り先の画面が出す）
     */
    private static function recordsOf(WorkReportOutOfPeriodException $exception, WorkReport $report, CarbonImmutable $now): string
    {
        if ($exception->records->isEmpty()) {
            return '';
        }

        $records = $exception->records->map(fn (WorkRecord $record): string => WorkRecordDisplay::day($record->work_date).' '.WorkRecordDisplay::segmentInMonth($record, $now));

        return "「{$report->contract?->project?->title}」の契約の期間外の記録: ".$records->implode('、');
    }
}
