<?php

namespace App\Services;

use App\Exceptions\MailSendFailedException;
use App\Exceptions\OutboundMailBlockedException;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerException;
use Throwable;

/**
 * 報告された例外を控え、応答を返した後（コマンドなら終わる直前）に、知らせを送る処理へ渡す（ExecPlan 041 U2。hosting-and-operations-constraints.md「3.4」）。
 *
 * - 控えるときは、DB・キャッシュ・送信サーバーに触らない
 * - どちらの失敗も外へ出さない。Laravel は、報告の途中で例外が出ると、元のログを書かないため。report() も呼ばず、ログに1行だけ残す
 */
#[Singleton]
final class FailureNotices
{
    /** 知らせない例外。メールの送信の失敗（知らせも送れない見込みが高い）と、端末の打ち間違い */
    private const IGNORED = [MailSendFailedException::class, OutboundMailBlockedException::class, MailerException::class, ConsoleException::class];

    /** @var array<string, FailureDetails> 同じ障害は、1つの処理の中では初めの1つだけ */
    private array $pending = [];

    private bool $isRegistered = false;

    private bool $isSending = false;

    public function __construct(private readonly Application $app) {}

    /**
     * bootstrap/app.php が、報告された例外ごとに呼ぶ。このクラスを作れないときの失敗も、ここで止める
     */
    public static function capture(Throwable $exception): void
    {
        try {
            app(self::class)->record($exception);
        } catch (Throwable $failure) {
            self::logFailure('エラーの知らせのための記録に失敗した', $failure);
        }
    }

    public static function logFailure(string $message, Throwable $failure): void
    {
        // 例外の文には、宛先と送信サーバーの答えが入りうる。ログも書けないことがある
        rescue(fn () => Log::error($message, ['exception' => FailureDetails::typeOf($failure)]), report: false);
    }

    private function record(Throwable $exception): void
    {
        foreach (self::IGNORED as $type) {
            if ($exception instanceof $type) {
                return;
            }
        }
        // 知らせを送っている間の例外まで知らせると、終わらなくなる
        if ($this->isSending) {
            return;
        }
        if (! $this->isRegistered) {
            // 登録は、処理をまたいで残る
            $this->app->terminating($this->flush(...));
            $this->isRegistered = true;
        }

        $request = $this->app->bound('request') ? $this->app->make('request') : null;
        $route = $request instanceof Request ? $request->route() : null;
        $details = FailureDetails::of($exception, $route instanceof Route ? $route->uri() : null);
        $this->pending[$details->key] ??= $details;
    }

    private function flush(): void
    {
        $failures = array_values($this->pending);
        $this->pending = [];
        if ($failures === []) {
            return;
        }

        $this->isSending = true;
        try {
            $this->app->make(FailureNoticeSender::class)->send($failures);
        } catch (Throwable $failure) {
            self::logFailure('エラーの知らせを送れなかった', $failure);
        } finally {
            $this->isSending = false;
        }
    }
}
