<?php

namespace App\Http\Controllers\Agent;

use App\Actions\SubmitWorkReport;
use App\Actions\WorkReportFileDownload;
use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\WorkReport;
use App\Models\WorkReportFile;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * エージェントとオーナーが、契約の月の報告の提出に使った現場指定のファイルを取り出す（ExecPlan 022 U3。work-record-and-report-design.md「7」）。
 *
 * 差し替える前のファイルも取り出せるので、ファイルの id を受け取り、その報告の履歴が指すものだけを返す。ほかの契約・ほかの月のファイル、
 * agent_client の契約・無い契約（WorkReportPolicy::view）、年月の形でない月、報告の無い月は 404
 */
final class WorkReportFileController extends Controller
{
    public function show(string $contract, string $month, string $file): StreamedResponse
    {
        $target = self::monthOf($month);
        $model = Contract::query()->findOrFail($contract, ['id', 'engineer_id', 'contract_party_type']);
        Gate::authorize('view', [WorkReport::class, $model]);
        $report = SubmitWorkReport::report($model->id, $target) ?? abort(404);
        $used = WorkReportFile::query()
            ->whereIn('id', $report->events()->select('work_report_file_id'))
            ->findOrFail($file, ['id', 'name', 'path', 'type', 'size']);

        return WorkReportFileDownload::response($report, $used);
    }
}
