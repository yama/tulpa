<?php

namespace App\Exceptions;

/**
 * 本人の面談の補足を保存できなかったときの例外（ExecPlan 034 U3）
 */
final class InterviewSupplementNotSavedException extends RecordNotSavedException
{
    protected const RECORD = '面談の補足';
}
