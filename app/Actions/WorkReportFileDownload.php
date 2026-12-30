<?php

namespace App\Actions;

use App\Models\WorkReport;
use App\Models\WorkReportFile;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 現場指定のファイルを取り出す応答（ExecPlan 022 U3。形は StoredFileDownload）。見てよい人か、その報告のファイルかは、呼ぶ側が先に確かめる
 */
final class WorkReportFileDownload
{
    /**
     * @param  WorkReport  $report  ファイルを使った報告（id と対象月を読んだもの）
     * @param  WorkReportFile  $file  id・名前・場所・種類・大きさを読んだもの
     */
    public static function response(WorkReport $report, WorkReportFile $file): StreamedResponse
    {
        $fallback = 'work-report-'.$report->target_month->format('Y-m').'.'.$file->type->value;
        $response = StoredFileDownload::response(WorkReportFile::DISK, $file->path, $file->size, $file->type->mimeType(), $file->name, $fallback);

        if ($response === null) {
            Log::error('稼働報告のファイルを、保存した場所から元のまま読めない', ['work_report_id' => $report->id, 'work_report_file_id' => $file->id, 'path' => $file->path]);
            abort(500);
        }

        return $response;
    }
}
