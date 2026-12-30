<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\SubmitWorkReport;
use App\Actions\SubmitWorkReportWithFile;
use App\Actions\WorkReportFileLimit;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Exceptions\WorkReportFileNotStoredException;
use App\Http\Requests\WorkReportFileRequest;
use App\Models\WorkReport;
use App\View\Notice;
use App\View\OldInputScreen;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use LogicException;

/**
 * 契約の月を選び、現場指定のファイルと手で入れた合計で、稼働報告を提出する画面（ExecPlan 022 U1。work-record-and-report-design.md「7」）。
 * 稼働記録の和で提出する画面（WorkReportController）と分け、この様式を使わない人の画面に入力欄を増やさない。
 *
 * 差し戻された月で、前の提出がファイルなら、前の合計を入れておき、ファイルを選ばなければ前のものを使う（同 U4）。
 *
 * 他人の契約・本人の agent_client の契約・無い契約は 404（WorkReportPolicy::submit）。年月の形でない月も 404。
 * 報告は操作（SubmitWorkReportWithFile）だけで作り、外側のトランザクションで包まない。今の時刻は受け付けた時点で1回だけ求める
 */
final class WorkReportFileController extends WorkRecordController
{
    /**
     * 月を選ぶ。今日までに契約の期間に入る日がある月を並べ、記録の無い月も出す。提出済みと確認済みの月は、状態だけを出す
     */
    public function index(string $contract): View
    {
        $model = self::reportContract($contract, 'submit');
        $reports = WorkReport::query()
            ->whereBelongsTo($model)
            ->get(['id', 'contract_id', 'target_month', 'status'])
            ->toBase()
            ->keyBy(fn (WorkReport $report): string => WorkRecordDisplay::monthValue($report->target_month));

        return view('engineer.work-report-files.index', [
            'contract' => $model,
            'months' => SubmitWorkReportWithFile::months($model, CarbonImmutable::today()),
            'reports' => $reports,
        ]);
    }

    public function create(Request $request, WorkReportFileLimit $limit, string $contract, string $month): View
    {
        $target = self::monthOf($month);
        // 記録と報告を同じ時点で読む（WorkReportController::show と同じ理由）
        [$model, $records, $report] = DB::transaction(function () use ($contract, $target): array {
            $model = self::reportContract($contract, 'submit');

            return [$model, SubmitWorkReport::records($model->id, $target), SubmitWorkReport::report($model->id, $target)?->load('file:id,name')];
        });
        $rejection = SubmitWorkReportWithFile::rejection($model, $target, $report, $records, CarbonImmutable::today());
        OldInputScreen::keepOnlyFor($request, route('engineer.contracts.work-report-files.create', [$model, WorkRecordDisplay::monthValue($target)]));
        // 欄の誤りで開き直したときは、最初に開いた時点の値のまま送る（今の値に替えると、間に入った変更に気づかずに提出できてしまう）
        $opened = $request->old(WorkReportFileRequest::OPENED_KEY);

        return view('engineer.work-report-files.create', [
            'contract' => $model,
            'month' => $target,
            'records' => $records,
            'rejection' => $rejection,
            // 差し戻された月で、前の提出がファイルのとき（直して出し直す元の値）
            'previous' => $rejection === null && $report?->file !== null ? $report : null,
            'limit' => $limit->label(),
            'openedKey' => is_string($opened) ? $opened : SubmitWorkReport::openedKey($records, $report),
        ]);
    }

    public function store(WorkReportFileRequest $request, SubmitWorkReportWithFile $submit): RedirectResponse
    {
        $now = CarbonImmutable::now();
        $month = $request->month();
        $engineer = self::engineer($request) ?? throw new LogicException('Policy を通ったのに、ログインしているユーザーの Engineer が無い');
        $parameters = [$request->contract(), WorkRecordDisplay::monthValue($month)];

        try {
            $submit->handle($engineer, $request->contract()->id, $month, $request->upload(), $request->totalMinutes(), $request->openedKey(), $now);
        } catch (WorkRecordRuleViolationException|WorkReportFileNotStoredException $exception) {
            // 移り先は今の内容の画面なので、画面を開いた時点の値は戻さない（戻すと、開き直しても拒否され続ける）
            return redirect()->route('engineer.contracts.work-report-files.create', $parameters)
                ->withInput($request->safe()->only(['hours', 'minutes']))
                ->withErrors([WorkRecordDisplay::RULE_ERROR => $exception->getMessage()]);
        }

        return redirect()->route('engineer.contracts.work-reports.show', $parameters)
            ->with(Notice::SESSION_KEY, WorkRecordDisplay::month($month).'の稼働報告を提出しました');
    }
}
