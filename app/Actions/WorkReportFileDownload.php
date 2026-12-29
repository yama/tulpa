<?php

namespace App\Actions;

use App\Models\WorkReport;
use App\Models\WorkReportFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 現場指定のファイルを取り出す応答（ExecPlan 022 U3。hosting-and-operations-constraints.md「3.3」）。見てよい人か、その報告のファイルかは、呼ぶ側が先に確かめる。
 *
 * ブラウザの中で開かせず、必ず保存させる。種類は保存したときに確かめたものを返し、ブラウザに推測させない。
 * 途中のキャッシュにも端末にも残させない指定（private と no-store）は、ルートのグループが付ける（routes/web.php）
 */
final class WorkReportFileDownload
{
    /**
     * @param  WorkReport  $report  ファイルを使った報告（id と対象月を読んだもの）
     * @param  WorkReportFile  $file  id・名前・場所・種類・大きさを読んだもの
     */
    public static function response(WorkReport $report, WorkReportFile $file): StreamedResponse
    {
        // 応答を始める前に開き、保存したときの大きさのままかを確かめる。送り始めてからでは、開けなくても途中で切れていても、成功の応答になってしまう。
        // Content-Length は付けない（サーバーが圧縮する設定だと、値がずれる）
        $stream = Storage::disk(WorkReportFile::DISK)->readStream($file->path);

        if ($stream === null || (fstat($stream)['size'] ?? null) !== $file->size) {
            Log::error('稼働報告のファイルを、保存した場所から元のまま読めない', ['work_report_id' => $report->id, 'work_report_file_id' => $file->id, 'path' => $file->path]);
            abort(500);
        }

        return new StreamedResponse(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, headers: [
            'Content-Type' => $file->type->mimeType(),
            'Content-Disposition' => self::disposition($report, $file),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * 保存する名前。全角の名前を読めない古い環境には、名前を変換せずに、対象月から付けた名前を渡す（変換すると「／」が「/」になり、例外になる）
     */
    private static function disposition(WorkReport $report, WorkReportFile $file): string
    {
        return HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            str_replace(['/', '\\'], '_', $file->name),
            'work-report-'.$report->target_month->format('Y-m').'.'.$file->type->value,
        );
    }
}
