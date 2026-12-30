<?php

namespace App\Exceptions;

use DomainException;
use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * 再設定リンクと入力したメールアドレスの組で、パスワードを決め直せないときの例外（access-control-and-roles.md「6.9」）。
 *
 * 理由（期限切れ・使用済み・でたらめな値・登録の無いメールアドレス・別の人のメールアドレス）を持たず、画面に出す文も1つに決める。
 * 分けると、メールアドレスが登録されているかが分かる。でたらめな送信でログが増えないよう、記録しない
 */
final class UnusableResetLinkException extends DomainException implements ShouldntReport
{
    public const MESSAGE = 'パスワードを決め直せませんでした。リンクの期限が切れた、既に使われた、新しいリンクに替わった、リンクの一部が欠けている、メールアドレスが違う、のどれかの可能性があります。メールアドレスを確かめても進めないときは、新しい再設定リンクを受け取ってください。';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
