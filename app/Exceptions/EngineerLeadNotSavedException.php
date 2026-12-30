<?php

namespace App\Exceptions;

/**
 * 登録フォームから入った見込みエンジニアと、その記録を保存できなかったときの例外（ExecPlan 028 U2）。
 * 添えられたファイルの行を保存できなかったときも含む（ExecPlan 031 U2）。値（氏名・ファイルの名前など）と元の例外は、基底が残さない
 */
final class EngineerLeadNotSavedException extends RecordNotSavedException
{
    protected const RECORD = '見込みエンジニア';
}
