<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 送られた現場指定のファイルを、サーバーに保存できなかったときの例外（App\Actions\WorkReportUpload::store()。hosting-and-operations-constraints.md「3.3」）。
 * 文は日本語で、画面にそのまま出せる。投げたとき DB は何も変わっておらず、保存しかけた場所はログに残してある
 */
final class WorkReportFileNotStoredException extends RuntimeException
{
    /** 画面に出す文。PHP がファイルを受け取る途中で、サーバーの側の理由で失敗したときにも使う（WorkReportFileRequest） */
    public const MESSAGE = 'ファイルを保存できなかったので、稼働報告は提出していません。もう一度送っても同じなら、エージェントに伝えてください。';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
