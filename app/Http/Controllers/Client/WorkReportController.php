<?php

namespace App\Http\Controllers\Client;

use App\Actions\ConfirmWorkReport;
use App\Actions\ReturnWorkReport;
use App\Actions\WorkReportRules;
use App\Enums\WorkReportStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReturnWorkReportRequest;
use App\Models\User;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LogicException;

/**
 * クライアント担当者が、自社の案件の稼働報告を見る画面（ExecPlan 017 U1。work-record-and-report-design.md「6.2」）。
 * 見せるのは、案件名・エンジニアの氏名・対象月・状態・合計・提出日時と、自社の担当者が書いた差戻しのコメントだけ
 * （access-control-and-roles.md「4」の補足）。日ごとの記録は、読んだ値もビューへ渡さない。他社の報告は 404（WorkReportPolicy）
 */
final class WorkReportController extends Controller
{
    /**
     * 確認待ち（提出の古い順）と、差戻し・確認済み（対象月の新しい順）。ClientContact の無いユーザーには1件も無い
     */
    public function index(Request $request): View
    {
        $contact = self::user($request)->clientContact;
        $reports = $contact === null
            ? new Collection
            : WorkReport::query()->withClientNames()->ofClient($contact->client_id)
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

        // 報告・期間外の記録の有無・コメントを同じ時点で読む。間に差戻しや再提出が入っても、違う時点の値を並べない
        // （REPEATABLE READ の、トランザクションの最初の読み取りの時点にそろう）
        [$report, $isOutOfPeriod, $comments] = DB::transaction(function () use ($workReport): array {
            $report = WorkReport::query()->withLatestEventId()->withClientNames()->findOrFail($workReport);
            Gate::authorize('viewSubmitted', $report);
            // 外部キーがあり、Policy も通ったので、契約と案件は必ずある
            $contract = $report->contract ?? throw new LogicException("稼働報告 {$report->id} の契約が無い");
            $project = $contract->project ?? throw new LogicException("契約 {$contract->id} の案件が無い");

            return [
                $report,
                ConfirmWorkReport::isConfirmable($report->status) && ConfirmWorkReport::recordsOutOfPeriod($contract, $report->target_month)->isNotEmpty(),
                WorkReportEvent::query()->whereBelongsTo($report)->commentsForClient($project->client_id)->get(),
            ];
        });

        // コメントの誤りで開き直したときは、最初に開いた時点の値のまま送る（今の値に替えると、間に入った変更に気づかずに操作できてしまう）
        $opened = $request->old(ReturnWorkReportRequest::OPENED_KEY);

        return view('client.work-reports.show', [
            'report' => $report,
            'canConfirm' => ConfirmWorkReport::isConfirmable($report->status) && ! $isOutOfPeriod,
            'canReturn' => ReturnWorkReport::isReturnable($role, $report->status),
            'isOutOfPeriod' => $isOutOfPeriod,
            'comments' => $comments,
            'openedKey' => is_string($opened) ? $opened : WorkReportRules::openedKey($report),
        ]);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new AuthenticationException;
    }
}
