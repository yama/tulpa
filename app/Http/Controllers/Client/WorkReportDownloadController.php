<?php

namespace App\Http\Controllers\Client;

use App\Actions\WorkReportFileDownload;
use App\Http\Controllers\Controller;
use App\Models\WorkReport;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * クライアント担当者が、自社の案件の報告の、今の提出の現場指定のファイルを取り出す（ExecPlan 025 U1。work-record-and-report-design.md「7」）。
 *
 * どのファイルかは受け取らず、報告が指すものだけを返す（差し替える前のファイルを指す方法を持たない）。渡してよいかは WorkReportPolicy::downloadFile が
 * 決める。他社の報告・無い報告・差戻しなど渡さない状態の報告・ファイルの無い報告は、どれも同じ 404 にする。findOrFail と Gate::authorize に
 * 分けると、JSON の応答の文が分かれ、報告の有無が漏れる
 */
final class WorkReportDownloadController extends Controller
{
    public function __invoke(string $workReport): StreamedResponse
    {
        $report = WorkReport::query()->withClientNames()->addSelect('work_reports.work_report_file_id')->find($workReport);
        abort_if($report === null || Gate::denies('downloadFile', $report), 404);
        // 外部キーがあり、Policy も通ったので、ファイルの行は必ずある
        $file = $report->load('file:id,name,path,type,size')->file ?? throw new LogicException("稼働報告 {$report->id} のファイルの行が無い");

        return WorkReportFileDownload::response($report, $file);
    }
}
