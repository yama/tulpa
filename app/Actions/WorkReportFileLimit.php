<?php

namespace App\Actions;

use App\Models\WorkReportFile;

/**
 * 現場指定のファイル1つの、実際に送れる大きさの上限（ExecPlan 022 U2。hosting-and-operations-constraints.md「3.3」）。
 * Tulpa の上限（WorkReportFile::MAX_KILOBYTES）、PHP の upload_max_filesize、post_max_size から本文のほかの項目の分を引いた値のうち、いちばん小さいもの。
 * 入力の検査・その誤りの文・入力の画面・413 の画面が、同じ値を使う。
 *
 * PHP の2つの設定は、動いている間に ini_set で変えられないので、テストは値を渡して作り、コンテナーへ入れる
 */
final readonly class WorkReportFileLimit
{
    /**
     * 本文のうち、ファイルの中身のほかに取っておく分（キロバイト）。項目の区切りと見出し・CSRF のトークン・画面を開いた時点の値・
     * 時間と分・ファイルの名前が入る。実際は2キロバイトに満たない
     */
    public const FORM_KILOBYTES = 16;

    /** 上限（1024 バイトを1とする。Laravel の max の規則と同じ数え方） */
    public int $kilobytes;

    /**
     * @param  string|null  $uploadMax  upload_max_filesize の値（「2M」など。null なら今の設定）
     * @param  string|null  $postMax  post_max_size の値（同じ）
     */
    public function __construct(?string $uploadMax = null, ?string $postMax = null)
    {
        $upload = self::kilobytes($uploadMax ?? (string) ini_get('upload_max_filesize'));
        $post = self::kilobytes($postMax ?? (string) ini_get('post_max_size'));

        $this->kilobytes = max(0, min(WorkReportFile::MAX_KILOBYTES, $upload ?? PHP_INT_MAX, $post === null ? PHP_INT_MAX : $post - self::FORM_KILOBYTES));
    }

    /**
     * 画面に出す上限（「5MB」「4.9MB」「512KB」）。出した大きさのファイルが必ず送れるよう、端数は切り捨てる
     */
    public function label(): string
    {
        return $this->kilobytes >= 1024 ? (intdiv($this->kilobytes * 10, 1024) / 10).'MB' : $this->kilobytes.'KB';
    }

    /**
     * PHP の設定の値をキロバイトにする（端数は切り捨て）。0 以下は無制限なので null
     */
    private static function kilobytes(string $setting): ?int
    {
        $bytes = ini_parse_quantity($setting);

        return $bytes > 0 ? intdiv($bytes, 1024) : null;
    }
}
