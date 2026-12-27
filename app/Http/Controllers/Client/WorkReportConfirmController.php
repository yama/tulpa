<?php

namespace App\Http\Controllers\Client;

use App\Actions\ConfirmWorkReport;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReviewWorkReportRequest;
use App\View\Notice;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;

/**
 * クライアント担当者が稼働報告を確認する（ExecPlan 017 U1）。操作は外側のトランザクションで包まない。
 * 誤りの文は操作の文だけを出し、期間外の記録がどれかは出さない（WorkReportOutOfPeriodException）
 */
final class WorkReportConfirmController extends Controller
{
    public function __invoke(ReviewWorkReportRequest $request, ConfirmWorkReport $confirm): RedirectResponse
    {
        $now = CarbonImmutable::now();
        $report = $request->workReport();
        $redirect = redirect()->route('client.work-reports.show', $report);

        try {
            $confirm->handle($request->actor(), $report, $request->openedKey(), $now);
        } catch (WorkRecordRuleViolationException $exception) {
            return $redirect->withErrors([WorkRecordDisplay::RULE_ERROR => $exception->getMessage()]);
        }

        return $redirect->with(Notice::SESSION_KEY, WorkRecordDisplay::month($report->target_month).'の稼働報告を確認しました');
    }
}
