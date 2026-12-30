<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 登録フォームに添えられた Excel か Word に、マクロの部品があったときの例外（ExecPlan 031 U3。App\Actions\EngineerLeadUpload::check()）。
 * 投げたとき、DB は変わっておらず、ファイルも保存していない。ファイルの名前は入れない
 */
final class EngineerLeadFileMacroException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('登録フォームのファイルにマクロがある');
    }
}
