<?php

namespace App\Http\Controllers\Agent;

use App\Actions\ReturnWorkReport;
use App\Actions\SendReturnNotice;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReturnWorkReportRequest;
use App\View\Notice;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;

use function Illuminate\Support\defer;

/**
 * エージェントとオーナーが稼働報告をコメント付きで差し戻す。確認済みの報告も戻せる（ExecPlan 017 U3）。
 * 操作はクライアント担当者と共通で、外側のトランザクションで包まない
 */
final class WorkReportReturnController extends Controller
{
    public function __invoke(ReturnWorkReportRequest $request, ReturnWorkReport $return, SendReturnNotice $notice): RedirectResponse
    {
        $now = CarbonImmutable::now();
        $report = $request->workReport();
        $redirect = redirect()->route('agent.clients.contracts.work-reports.show', [$report->contract_id, WorkRecordDisplay::monthValue($report->target_month)]);

        try {
            $return->handle($request->actor(), $report, $request->openedKey(), $request->comment(), $now);
        } catch (WorkRecordRuleViolationException $exception) {
            // 書いたコメントは残す。画面を開いた時点の値は戻さない（移り先は今の内容の画面なので、確かめてそのまま送れる）
            return $redirect->withInput($request->only('comment'))->withErrors([WorkRecordDisplay::RULE_ERROR => $exception->getMessage()]);
        }

        // エンジニア本人への通知は、応答を返した後に送る（ExecPlan 037 U4）。送ったかどうかは、差し戻した人に見せない
        $contractId = $report->contract_id;
        defer(fn () => $notice->handle($contractId));

        return $redirect->with(Notice::SESSION_KEY, WorkRecordDisplay::month($report->target_month).'の稼働報告を差し戻しました');
    }
}
