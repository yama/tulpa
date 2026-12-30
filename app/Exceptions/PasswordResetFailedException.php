<?php

namespace App\Exceptions;

use Closure;
use RuntimeException;
use Throwable;

/**
 * パスワードの再設定の処理が、途中の失敗（DB の失敗など）で終わったときの例外（ExecPlan 026 U1）。
 *
 * 元の例外の文には SQL の値（メールアドレス・ハッシュ）が、トレースの引数にはメールアドレスが入りうる。previous に入れてもログに出るので、
 * 元の例外は渡さず、種類・番号・起きた場所だけを持つ
 */
final class PasswordResetFailedException extends RuntimeException
{
    /**
     * $work を実行し、その戻り値を返す。使えないリンクの例外のほかは、値を持たないこの例外に替える
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws UnusableResetLinkException
     */
    public static function guard(Closure $work): mixed
    {
        try {
            return $work();
        } catch (UnusableResetLinkException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new self(sprintf(
                'パスワードの再設定の処理に失敗した（%s、番号: %s、場所: %s:%d）',
                $exception::class,
                $exception->getCode(),
                $exception->getFile(),
                $exception->getLine(),
            ));
        }
    }
}
