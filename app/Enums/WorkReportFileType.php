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

    /**
     * 拡張子（大文字と小文字は区別しない）と、中身から求めた種類の両方が合うもの。受け付けない種類か、2つが食い違えば null
     */
    public static function detect(string $extension, ?string $contentMimeType): ?self
    {
        $type = self::tryFrom(strtolower($extension));

        return $type?->mimeType() === $contentMimeType ? $type : null;
    }
}
