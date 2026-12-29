<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\SubmitWorkReport;
use App\Actions\WorkReportFileDownload;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * エンジニア本人が、契約の月の、今の提出の現場指定のファイルを取り出す（ExecPlan 022 U3。work-record-and-report-design.md「7」）。
 *
 * どのファイルかは受け取らず、報告が指すものだけを返す（差し替える前のファイルは、エージェントとオーナーだけが取り出す）。
 * 他人の契約・本人の agent_client の契約・無い契約（WorkReportPolicy::view）、年月の形でない月、報告の無い月、稼働記録の和で出した月は 404
 */
final class WorkReportDownloadController extends WorkRecordController
{
    public function __invoke(string $contract, string $month): StreamedResponse
    {
        $target = self::monthOf($month);
        $report = SubmitWorkReport::report(self::reportContract($contract, 'view')->id, $target)?->load('file:id,name,path,type,size');
        abort_if($report?->file === null, 404);

        return WorkReportFileDownload::response($report, $report->file);
    }
}
