<?php

namespace App\Exceptions;

use App\Enums\InterviewReminderMode;
use DomainException;

/**
 * 面談のリマインダーの送り方を変えなかったときの例外（ExecPlan 038 U3。access-control-and-roles.md「6.20」）。
 * 文は画面にそのまま出せる。氏名とメールアドレスは入れない。投げたとき DB は何も変わっていない
 */
final class InterviewReminderModeNotSavedException extends DomainException
{
    /**
     * @param  InterviewReminderMode  $current  読み直した今の送り方
     * @param  bool  $wasOpenedKeySent  画面を開いた時点の送り方が送られたか
     */
    public static function changed(InterviewReminderMode $current, bool $wasOpenedKeySent): self
    {
        $changed = $wasOpenedKeySent
            ? '画面を開いた後に、リマインダーの送り方が変わっています。'
            : '画面を開いた時点の送り方が送られなかったので、変わっていないかを確かめられません。';

        return new self("{$changed}今の送り方は「{$current->label()}」です。今回の操作は反映していません。");
    }

    public static function registered(): self
    {
        return new self('正式登録済みなので、リマインダーの送り方は変えられません。今回の操作は反映していません。');
    }
}
