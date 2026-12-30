<?php

namespace App\Exceptions;

use DomainException;

/**
 * 画面を開いた後に、ほかの人が見込みの面談の記録か次のアクション期日を変えていたときの例外（ExecPlan 029 U2。access-control-and-roles.md「6.11」）。
 * 文は日本語で、画面にそのまま出せる。候補日時などの値は例外の文に入れず、今の値は、移った先の詳細に出す。投げたとき DB は何も変わっていない
 */
final class EngineerLeadRecordChangedException extends DomainException
{
    /**
     * @param  string  $heading  今の値の出ている、詳細の見出し
     * @param  bool  $wasOpenedKeySent  画面を開いた時点の記録が送られたか
     */
    public static function under(string $heading, bool $wasOpenedKeySent): self
    {
        $changed = $wasOpenedKeySent
            ? "画面を開いた後に、「{$heading}」の記録が変わっています。"
            : '画面を開いた時点の記録が送られなかったので、変わっていないかを確かめられません。';

        return new self($changed."今の値は、下の「{$heading}」に出ています。今回の操作は反映していません。");
    }
}
