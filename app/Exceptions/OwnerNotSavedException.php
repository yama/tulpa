<?php

namespace App\Exceptions;

/**
 * 最初のオーナーを保存できなかったときの例外（ExecPlan 043）。名前・メールアドレス・パスワードのハッシュをログに残さない
 */
final class OwnerNotSavedException extends RecordNotSavedException
{
    protected const RECORD = '最初のオーナー';
}
