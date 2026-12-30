<?php

namespace App\Actions;

use App\Models\EngineerLeadFile;

/**
 * 登録フォームに添えるファイル1つの、実際に送れる大きさの上限と、PHP の設定でファイルを受け取れるか（ExecPlan 031 U3。
 * hosting-and-operations-constraints.md「3.3」）。フォームの欄の説明・入力の検査・その誤りの文が、同じ値を使う。
 *
 * PHP の設定は、動いている間に ini_set で変えられないので、テストは値を渡して作り、コンテナーへ入れる
 */
final readonly class EngineerLeadFileLimit
{
    /** フォームの、長い自由記述の欄と、1行の欄の数（EngineerRegistrationRequest） */
    private const TEXT_FIELDS = 3;

    private const LINE_FIELDS = 3;

    /** その欄の文字数の上限。入力の検査（ClientRequest の TEXT_MAX・STRING_MAX）と同じ値。Actions は Requests を使えないので、同じことをテストで確かめる */
    public const TEXT_CHARACTERS = 16000;

    public const LINE_CHARACTERS = 255;

    /** UTF-8 の1文字の最大のバイト数 */
    private const CHARACTER_BYTES = 4;

    /** 項目の区切りと見出し・CSRF のトークン・同意の印・経験年数・隠し欄・ファイルの名前の分（キロバイト）。実際は4キロバイトに満たない */
    private const OTHERS_KILOBYTES = 8;

    /** 上限（1024 バイトを1とする）。0 なら、ファイルを受け取れない */
    public int $kilobytes;

    /**
     * @param  string|null  $uploadMax  upload_max_filesize の値（「2M」など。null なら今の設定）
     * @param  string|null  $postMax  post_max_size の値（同じ）
     * @param  string|null  $fileUploads  file_uploads の値（同じ）。無効だと、PHP はファイルを黙って捨てる
     * @param  string|null  $maxFileUploads  max_file_uploads の値（同じ）。0 でも同じ
     */
    public function __construct(?string $uploadMax = null, ?string $postMax = null, ?string $fileUploads = null, ?string $maxFileUploads = null)
    {
        $isEnabled = filter_var($fileUploads ?? (string) ini_get('file_uploads'), FILTER_VALIDATE_BOOLEAN)
            && (int) ($maxFileUploads ?? (string) ini_get('max_file_uploads')) > 0;

        $this->kilobytes = $isEnabled ? UploadLimit::kilobytes(EngineerLeadFile::MAX_KILOBYTES, self::formKilobytes(), $uploadMax, $postMax) : 0;
    }

    /**
     * 画面に出す上限（「5MB」など）
     */
    public function label(): string
    {
        return UploadLimit::label($this->kilobytes);
    }

    /**
     * 本文のうち、ファイルの中身のほかに取っておく分。自由記述の欄が長いので、ほかの欄をすべて上限まで埋めた大きさにする
     */
    private static function formKilobytes(): int
    {
        $characters = self::TEXT_FIELDS * self::TEXT_CHARACTERS + self::LINE_FIELDS * self::LINE_CHARACTERS;

        return intdiv($characters * self::CHARACTER_BYTES, 1024) + 1 + self::OTHERS_KILOBYTES;
    }
}
