<?php

namespace App\Exceptions;

use DomainException;

/**
 * 編集の画面を開いた後に、ほかの人が同じ行を変えていたときの例外（App\Actions\OpenedRow）。
 * 文は日本語で、画面にそのまま出せる。だれが変えたかと、値は入れない。今の内容は、戻った編集の画面に出す。投げたとき DB は何も変わっていない
 */
final class ChangedSinceOpenedException extends DomainException
{
    /**
     * @param  string  $name  行の呼び名（例: 契約）
     * @param  bool  $wasOpenedKeySent  画面を開いた時点の内容が送られたか
     */
    public static function of(string $name, bool $wasOpenedKeySent): self
    {
        $changed = $wasOpenedKeySent
            ? "画面を開いた後に、{$name}の内容が変わっています。"
            : "画面を開いた時点の{$name}の内容が送られなかったので、変わっていないかを確かめられません。";

        return new self($changed.'今回の操作は反映していません。今の内容は、この画面に出ています。確かめて、必要ならもう一度送ってください。');
    }
}
