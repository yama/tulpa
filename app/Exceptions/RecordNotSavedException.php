<?php

namespace App\Exceptions;

use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * 個人の情報を含む記録を保存できなかったときの例外（ExecPlan 028 U2・029 U3・034 U3）。
 * 元の QueryException の文には保存しようとした値（氏名や本文など）が入り、そのままログに残るので、状態の番号だけを持つ。
 * previous に入れても文がログに出るので、元の例外は渡さない
 *
 * @phpstan-consistent-constructor
 */
abstract class RecordNotSavedException extends RuntimeException
{
    /** @var string 記録の名前（例外の文に入れる） */
    protected const RECORD = '';

    final public static function from(QueryException $exception): static
    {
        return new static(static::RECORD.'を保存できなかった（SQLSTATE: '.$exception->getCode().'）');
    }
}
