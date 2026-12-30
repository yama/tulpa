<?php

namespace App\Exceptions;

/**
 * 面談メモを保存できなかったときの例外（ExecPlan 029 U3）
 */
final class InterviewNoteNotSavedException extends RecordNotSavedException
{
    protected const RECORD = '面談メモ';
}
