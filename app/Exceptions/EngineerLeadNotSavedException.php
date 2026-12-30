<?php

namespace App\Exceptions;

use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * 登録フォームから入った見込みエンジニアを保存できなかったときの例外（ExecPlan 028 U2）。
 * 添えられたファイルの行を保存できなかったときも含む（ExecPlan 031 U2）。
 * 元の QueryException の文には保存しようとした値（氏名・ファイルの名前など）が入り、そのままログに残るので、状態の番号だけを持つ。
 * previous に入れても文がログに出るので、元の例外は渡さない
 */
final class EngineerLeadNotSavedException extends RuntimeException
{
    public static function from(QueryException $exception): self
    {
        return new self('見込みエンジニアを保存できなかった（SQLSTATE: '.$exception->getCode().'）');
    }
}
