<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\ConfirmWorkReport;
use App\Actions\SubmitWorkReport;
use App\Actions\SubmitWorkReportWithFile;
use App\Actions\WorkRecordRules;
use App\Enums\WorkReportStatus;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\WorkReportEvent;
use App\View\Notice;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use LogicException;

/**
 * 契約の1か月分の稼働を確かめて、稼働報告として提出する画面（ExecPlan 016 U1。work-record-and-report-design.md「5.4」）。
 * 差し戻された月は、差戻しのコメントと、期間外の記録を出し、同じ操作で再提出する（ExecPlan 017 U2。同「5.5」）。
 * 現場指定のファイルで出した月は、手で入れた合計・ファイルの名前・稼働記録の合計を並べて出す（ExecPlan 022 U1。同「7」。提出は WorkReportFileController）。
 * 時間の重なる記録が残る月は、どの記録かと直す画面へのリンクを出す（ExecPlan 021 U2。同「3.7」）。
 *
 * 他人の契約・本人の agent_client の契約・無い契約は 404（WorkReportPolicy）。年月の形でない月も 404。
 * 記録も報告も無い月と未来の月は、提出できない理由を添えた空の画面にする（記録をほかの月へ移した後でも、開いていた URL が使える）。
 * 報告は操作（SubmitWorkReport）だけで作り、外側のトランザクションで包まない。今の時刻は受け付けた時点で1回だけ求める
 */
final class WorkReportController extends WorkRecordController
{
    /** 画面を開いた時点の記録と報告（SubmitWorkReport::openedKey()）を送る隠し欄の名前 */
    public const OPENED_KEY = 'opened_records';

    public function show(string $contract, string $month): View
    {
        $target = self::monthOf($month);
        // 契約の判定・記録・報告・差戻しのコメントを同じ時点で読む。間に提出や担当の変更が入っても、提出で残した合計と前の明細や、後の担当者の記録を並べない
        // （REPEATABLE READ の、トランザクションの最初の読み取りの時点にそろう）
        [$model, $records, $report, $returnComment, $outOfPeriod] = DB::transaction(function () use ($contract, $target): array {
            $model = self::reportContract($contract, 'view');

            $report = SubmitWorkReport::report($model->id, $target)?->load('file:id,name');
            $isReturned = $report?->status === WorkReportStatus::Returned;

            return [
                $model,
                SubmitWorkReport::records($model->id, $target),
                $report,
                $isReturned ? WorkReportEvent::query()->whereBelongsTo($report)->returnComments()->first() : null,
                $isReturned ? ConfirmWorkReport::recordsOutOfPeriod($model, $target) : new Collection,
            ];
        });

        $today = CarbonImmutable::today();
        $rejection = SubmitWorkReport::rejection($report, $records);
        $fileRejection = SubmitWorkReportWithFile::rejection($model, $target, $report, $records, $today);

        return view('engineer.work-reports.show', [
            'contract' => $model,
            'month' => $target,
            'today' => $today,
            'records' => $records,
            'report' => $report,
            'returnComment' => $returnComment,
            'outOfPeriod' => $outOfPeriod,
            'rejection' => $rejection,
            // 前の提出がファイルの月では、記録の無いことは出し直せない理由にならないので、ファイルで出せない理由を出す（出せるなら出さない）
            'shownRejection' => $rejection === SubmitWorkReport::NO_RECORDS && $report?->file !== null ? $fileRejection : $rejection,
            // 重なりが提出できない理由のときだけ、どの記録かを示す（固まった月には示さない）
            'overlapping' => $rejection === SubmitWorkReport::OVERLAPPING ? WorkRecordRules::overlapping($records) : new Collection,
            'canSubmitWithFile' => $fileRejection === null,
            'openedKey' => SubmitWorkReport::openedKey($records, $report),
        ]);
    }

    public function store(Request $request, SubmitWorkReport $submit, string $contract, string $month): RedirectResponse
    {
        $now = CarbonImmutable::now();
        $model = self::reportContract($contract, 'submit');
        $target = self::monthOf($month);
        $engineer = self::engineer($request) ?? throw new LogicException('Policy を通ったのに、ログインしているユーザーの Engineer が無い');
        // 欄が無いか文字列でなければ空文字（今の値と必ず違うので、操作が拒否する）
        $openedKey = $request->input(self::OPENED_KEY);
        $redirect = redirect()->route('engineer.contracts.work-reports.show', [$model, WorkRecordDisplay::monthValue($target)]);

        try {
            $submit->handle($engineer, $model->id, $target, is_string($openedKey) ? $openedKey : '', $now);
        } catch (WorkRecordRuleViolationException $exception) {
            return $redirect->withErrors([WorkRecordDisplay::RULE_ERROR => $exception->getMessage()]);
        }

        return $redirect->with(Notice::SESSION_KEY, WorkRecordDisplay::month($target).'の稼働報告を提出しました');
    }
}
