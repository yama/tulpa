<?php

namespace App\Actions;

use Illuminate\Http\UploadedFile;

/**
 * 送られたファイルの、表示と取り出しに使う名前（hosting-and-operations-constraints.md「3.3」）。保存する場所には使わない
 */
final class UploadedFileName
{
    /** 文字数の上限（work_report_files.name と engineer_lead_files.name の長さ） */
    private const MAX = 255;

    /**
     * 文字として正しくない並びを置き換え、制御文字・改行・文字の向きを変える記号を除き、長ければ拡張子を残して縮める
     */
    public static function of(UploadedFile $file): string
    {
        $name = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '', mb_scrub($file->getClientOriginalName(), 'UTF-8'));

        if (mb_strlen($name) <= self::MAX) {
            return $name;
        }

        $extension = mb_substr('.'.pathinfo($name, PATHINFO_EXTENSION), 0, self::MAX);

        return mb_substr($name, 0, self::MAX - mb_strlen($extension)).$extension;
    }
}
