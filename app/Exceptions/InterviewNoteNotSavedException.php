<?php

namespace App\Exceptions;

use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * 面談メモを保存できなかったときの例外（ExecPlan 029 U3）。元の QueryException の文には本文が入るので、状態の番号だけを持ち、
 * 元の例外は渡さない（EngineerLeadNotSavedException と同じ理由）
 */
final class InterviewNoteNotSavedException extends RuntimeException
{
    public static function from(QueryException $exception): self
    {
        return new self('面談メモを保存できなかった（SQLSTATE: '.$exception->getCode().'）');
    }
}
