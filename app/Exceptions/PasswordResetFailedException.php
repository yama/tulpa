<?php

namespace App\Exceptions;

use Closure;
use RuntimeException;
use Throwable;

/**
 * パスワードの再設定の処理が、途中の失敗（DB の失敗など）で終わったときの例外（ExecPlan 026 U1）。
 *
 * 元の例外の文には SQL の値（メールアドレス・ハッシュ）が、トレースの引数にはメールアドレスが入りうる。previous に入れてもログに出るので、
 * 元の例外は渡さず、どの段で落ちたかと、種類・番号・起きた場所だけを持つ。設定の誤りだけは、直し方の分かる決まった文を持つ
 */
final class PasswordResetFailedException extends RuntimeException
{
    /**
     * 導入者が .env を直せば済む誤り。文はそのままログに出るので、値を含めない
     */
    public static function misconfigured(string $message): self
    {
        return new self($message);
    }

    /**
     * $work を実行し、その戻り値を返す。使えないリンクの例外のほかは、値を持たないこの例外に替える。
     * $work は、渡された関数へ、これから行う段の名前（決まった文。値を含めない）を伝える
     *
     * @template T
     *
     * @param  Closure(Closure(string): void): T  $work
     * @return T
     *
     * @throws UnusableResetLinkException
     */
    public static function guard(Closure $work): mixed
    {
        $step = '始める前';

        try {
            return $work(function (string $next) use (&$step): void {
                $step = $next;
            });
        } catch (UnusableResetLinkException|PasswordResetFailedException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new self(sprintf(
                'パスワードの再設定の処理に失敗した（段: %s、%s、番号: %s、場所: %s:%d）',
                $step,
                $exception::class,
                $exception->getCode(),
                $exception->getFile(),
                $exception->getLine(),
            ));
        }
    }
}
