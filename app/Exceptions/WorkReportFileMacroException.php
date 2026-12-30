<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 送られた現場指定の Excel に、マクロの部品があったときの例外（App\Actions\WorkReportUpload::check()。work-record-and-report-design.md「7」）。
 * 文は日本語で、画面にそのまま出せる。投げたとき、DB は変わっておらず、ファイルも保存していない
 */
final class WorkReportFileMacroException extends RuntimeException
{
    /** 画面に出す文 */
    public const MESSAGE = 'この Excel にはマクロが入っているので、受け付けられません。Excel で開き、マクロの無い「Excel ブック（.xlsx）」として保存し直してから、もう一度選んでください。';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
