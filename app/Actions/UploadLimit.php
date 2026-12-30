<?php

namespace App\Actions;

/**
 * ファイル1つの、実際に送れる大きさの上限の求め方（hosting-and-operations-constraints.md「3.3」）。現場指定のファイル（WorkReportFileLimit）と、
 * 登録フォームの添付（EngineerLeadFileLimit）が使う。1024 バイトを1キロバイトとする（Laravel の max の規則と同じ数え方）
 */
final class UploadLimit
{
    /**
     * Tulpa の上限、PHP の upload_max_filesize、post_max_size から送信のほかの項目の分を引いた値のうち、いちばん小さいもの（キロバイト。0 以上）
     *
     * @param  int  $formKilobytes  送信の本文のうち、ファイルの中身のほかに取っておく分
     * @param  string|null  $uploadMax  upload_max_filesize の値（「2M」など。null なら今の設定）
     * @param  string|null  $postMax  post_max_size の値（同じ）
     */
    public static function kilobytes(int $maxKilobytes, int $formKilobytes, ?string $uploadMax, ?string $postMax): int
    {
        $upload = self::setting($uploadMax ?? (string) ini_get('upload_max_filesize'));
        $post = self::setting($postMax ?? (string) ini_get('post_max_size'));

        return max(0, min($maxKilobytes, $upload ?? PHP_INT_MAX, $post === null ? PHP_INT_MAX : $post - $formKilobytes));
    }

    /**
     * 画面に出す上限（「5MB」「4.9MB」「512KB」）。出した大きさのファイルが必ず送れるよう、端数は切り捨てる
     */
    public static function label(int $kilobytes): string
    {
        return $kilobytes >= 1024 ? (intdiv($kilobytes * 10, 1024) / 10).'MB' : $kilobytes.'KB';
    }

    /**
     * PHP の設定の値をキロバイトにする（端数は切り捨て）。0 以下は無制限なので null
     */
    private static function setting(string $setting): ?int
    {
        $bytes = ini_parse_quantity($setting);

        return $bytes > 0 ? intdiv($bytes, 1024) : null;
    }
}
