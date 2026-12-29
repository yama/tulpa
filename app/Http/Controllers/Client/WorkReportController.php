<?php

namespace App\Http\Controllers\Client;

use App\Actions\ConfirmWorkReport;
use App\Actions\ReturnWorkReport;
use App\Enums\WorkReportStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReviewWorkReportRequest;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\View\OldInputScreen;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LogicException;

/**
 * クライアント担当者が、自社の案件の稼働報告を見る画面（ExecPlan 017 U1。work-record-and-report-design.md「6.2」）。
 * 見せるのは、案件名・エンジニアの氏名・対象月・状態・合計・提出日時、自社の担当者が書いた差戻しのコメント、今の提出の現場指定のファイル
 * （詳細の画面だけ。取り出せるときだけ。ExecPlan 025 U1）に限る（access-control-and-roles.md「4」の補足）。日ごとの記録は、読んだ値もビューへ渡さない。
 * 他社の報告は 404（WorkReportPolicy）
 */
final class WorkReportController extends Controller
{
    /**
     * 確認待ち（提出の古い順）と、差戻し・確認済み（対象月の新しい順）。ClientContact の無いユーザーには1件も無い
     */
    public function index(Request $request): View
    {
        $clientId = self::user($request)->contactClientId();
        $reports = $clientId === null
            ? new Collection
            : WorkReport::query()->withClientNames()->ofClient($clientId)
                ->orderByDesc('target_month')->orderByDesc('id')
                ->get()->toBase();
        [$waiting, $others] = $reports->partition(fn (WorkReport $report): bool => $report->status === WorkReportStatus::Submitted);

        return view('client.dashboard', [
            'waiting' => $waiting->sortBy([['submitted_at', 'asc'], ['id', 'asc']])->values(),
            'others' => $others->values(),
        ]);
    }

    public function show(Request $request, string $workReport): View
    {
        $role = self::user($request)->role;

        // 報告・契約の期間に合わないか・コメントを同じ時点で読む。間に差戻しや再提出が入っても、違う時点の値を並べない
        // （REPEATABLE READ の、トランザクションの最初の読み取りの時点にそろう）
        [$report, $isOutOfPeriod, $comments, $canDownloadFile] = DB::transaction(function () use ($workReport): array {
            $report = WorkReport::query()->withLatestEventId()->withClientNames()->addSelect('work_reports.work_report_file_id')->findOrFail($workReport);
            Gate::authorize('viewSubmitted', $report);
            // 外部キーがあり、Policy も通ったので、契約と案件は必ずある
            $contract = $report->contract ?? throw new LogicException("稼働報告 {$report->id} の契約が無い");
            $project = $contract->project ?? throw new LogicException("契約 {$contract->id} の案件が無い");

            // 取り出せないときは、名前も読まない（間違ったファイルの名前に、ほかの会社や個人の情報が入りうる）
            $canDownloadFile = Gate::allows('downloadFile', $report);
            if ($canDownloadFile) {
                $report->load('file:id,name');
            }

            return [
                $report,
                ConfirmWorkReport::isConfirmable($report->status) && ConfirmWorkReport::isOutOfPeriod($contract, $report->target_month),
                WorkReportEvent::query()->whereBelongsTo($report)->commentsForClient($project->client_id)->get(),
                $canDownloadFile,
            ];
        });

        OldInputScreen::keepOnlyFor($request, route('client.work-reports.show', $report));

        return view('client.work-reports.show', [
            'report' => $report,
            'canConfirm' => ConfirmWorkReport::isConfirmable($report->status) && ! $isOutOfPeriod,
            'canReturn' => ReturnWorkReport::isReturnable($role, $report->status),
            'isOutOfPeriod' => $isOutOfPeriod,
            'canDownloadFile' => $canDownloadFile,
            // 前の提出がファイルの差戻し。出し直されるまで取り出せないことだけを伝える
            'isFileWithheld' => $report->status === WorkReportStatus::Returned && $report->work_report_file_id !== null,
            'comments' => $comments,
            'openedKey' => ReviewWorkReportRequest::openedKeyToSend($request, $report),
        ]);
    }
}
