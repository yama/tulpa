<?php

namespace App\Services\Export;

use RuntimeException;
use SensitiveParameter;

/**
 * 書き出しの CSV を書く（ExecPlan 042。open-questions.md「2.30」）。表計算ソフトで文字が化けないよう BOM を付けた UTF-8 で、改行は CRLF。
 * 式として動くのを防ぐ守り（guard）も、ここだけに置く
 */
final class CsvWriter
{
    private const BOM = "\xEF\xBB\xBF";

    /** 式になりうる値。目に見えない文字（空白・制御文字など）を除いた最初の文字が式の始まりか、値がタブか改行で始まる */
    private const FORMULA = '/\A(?:[\t\r\n]|[\p{Z}\p{C}]*[=+\-@＝＋－＠])/u';

    /**
     * @param  resource  $stream
     * @return int 書いた行の数（見出しを除く）
     */
    public static function write($stream, ExportSheet $sheet): int
    {
        if (fwrite($stream, self::BOM) !== strlen(self::BOM)) {
            throw new RuntimeException('書き出しの一時ファイルに書けない');
        }
        self::line($stream, array_map(fn (ExportColumn $column): string => $column->heading, $sheet->columns));

        $count = 0;
        foreach ($sheet->rows() as $row) {
            self::line($stream, array_map(fn (ExportColumn $column): string => $column->isFormulaSafe ? $column->value($row) : self::guard($column->value($row)), $sheet->columns));
            $count++;
        }

        return $count;
    }

    /**
     * 表計算ソフトが式と読む値の頭に ' を付け、文字として読ませる
     */
    private static function guard(#[SensitiveParameter] string $value): string
    {
        return match (preg_match(self::FORMULA, $value)) {
            1 => "'{$value}",
            0 => $value,
            // 文字の並びが壊れていて判定できないものを、守らずに出さない
            false => throw new RuntimeException('式になりうる値かを確かめられない'),
        };
    }

    /**
     * 途中までしか書けないときは、PHP の警告を Laravel が例外にする
     *
     * @param  resource  $stream
     * @param  array<int, string>  $fields
     */
    private static function line($stream, array $fields): void
    {
        // エスケープ文字を空にしないと、\" を含む値が、ほかの道具で読めない形になる
        if (fputcsv($stream, $fields, escape: '', eol: "\r\n") === false) {
            throw new RuntimeException('書き出しの一時ファイルに書けない');
        }
    }
}
