<?php

namespace App\Enums;

/**
 * 稼働報告に添えられる現場指定のファイルの種類（ExecPlan 022 U1。work-record-and-report-design.md「7」）。値は拡張子（小文字）で、保存する名前の拡張子にも使う
 */
enum WorkReportFileType: string
{
    case Pdf = 'pdf';
    case Xlsx = 'xlsx';

    /**
     * 中身の種類
     */
    public function mimeType(): string
    {
        return match ($this) {
            self::Pdf => 'application/pdf',
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        };
    }
}
