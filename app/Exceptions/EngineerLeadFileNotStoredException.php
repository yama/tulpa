<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 登録フォームに添えられたファイルを、サーバーに保存できなかったときの例外（ExecPlan 031 U2。App\Actions\EngineerLeadUpload::store()）。
 * 投げたとき、見込みエンジニアは増えていない。ファイルの名前と場所は入れない
 */
final class EngineerLeadFileNotStoredException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('登録フォームのファイルを保存できなかった');
    }
}
