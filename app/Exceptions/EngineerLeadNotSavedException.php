<?php

namespace App\Exceptions;

/**
 * 登録フォームから入った見込みエンジニアと、その記録を保存できなかったときの例外（ExecPlan 028 U2）
 */
final class EngineerLeadNotSavedException extends RecordNotSavedException
{
    protected const RECORD = '見込みエンジニア';
}
