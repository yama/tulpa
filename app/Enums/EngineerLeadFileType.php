<?php

namespace App\Enums;

/**
 * 登録フォームに添えられるファイルの種類（ExecPlan 031 U1。access-control-and-roles.md「6.13」）。値は拡張子（小文字）で、保存する名前の拡張子にも使う
 */
enum EngineerLeadFileType: string
{
    case Pdf = 'pdf';
    case Xlsx = 'xlsx';
    case Docx = 'docx';

    /**
     * 中身の種類
     */
    public function mimeType(): string
    {
        return match ($this) {
            self::Pdf => 'application/pdf',
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            self::Docx => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        };
    }
}
