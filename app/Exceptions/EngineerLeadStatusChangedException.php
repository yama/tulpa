<?php

namespace App\Exceptions;

use App\Models\EngineerLead;
use App\View\EngineerLeadDisplay;
use DomainException;

/**
 * 画面を開いた後に、ほかの人が見込みの状態を変えていたときの例外（ExecPlan 029 U1。access-control-and-roles.md「6.11」）。
 * 文は日本語で、今の状態を含み、画面にそのまま出せる。氏名とメールアドレスは入れない。投げたとき DB は何も変わっていない
 */
final class EngineerLeadStatusChangedException extends DomainException
{
    /**
     * @param  EngineerLead  $current  読み直した今の見込み
     * @param  bool  $wasOpenedKeySent  画面を開いた時点の状態が送られたか
     */
    public static function from(EngineerLead $current, bool $wasOpenedKeySent): self
    {
        $changed = $wasOpenedKeySent
            ? '画面を開いた後に、状態が変わっています。'
            : '画面を開いた時点の状態が送られなかったので、変わっていないかを確かめられません。';

        return new self($changed.'今の状態は「'.EngineerLeadDisplay::stateLabel($current).'」です。今回の操作は反映していません。');
    }
}
