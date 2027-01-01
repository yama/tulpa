<?php

namespace App\Services\Demo;

/**
 * 見本の PDF を作る（デモのサンプルと、開発用の Seeder が使う）。日本語はフォントの埋め込みが要るので、中の文は半角の英数字だけにする
 */
final class SamplePdf
{
    /**
     * 1ページの PDF。開くと $text が1行出る
     *
     * @param  string  $text  半角の英数字・空白・ハイフンなど（かっこと逆斜線は使えない）
     */
    public static function make(string $text): string
    {
        $text = "BT /F1 18 Tf 60 760 Td ({$text}) Tj ET";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($text)." >>\nstream\n{$text}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $body = "%PDF-1.4\n";
        $table = "0000000000 65535 f \n";
        foreach ($objects as $index => $object) {
            $table .= sprintf("%010d 00000 n \n", strlen($body));
            $body .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $count = count($objects) + 1;

        return "{$body}xref\n0 {$count}\n{$table}trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n".strlen($body)."\n%%EOF\n";
    }
}
