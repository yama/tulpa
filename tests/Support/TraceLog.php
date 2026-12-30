<?php

namespace Tests\Support;

use Closure;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * アプリのログと、記録された例外のスタックトレースを、本物の書式のファイルで捕まえる（ExecPlan 023 U1）。
 *
 * Sail の php.ini は例外の引数を残さないので、そのままでは値が漏れることを見つけられない。PHP の既定（引数を残し、文字列は先頭
 * 15バイトまで。共有ホスティングは既定のままのことがある）にして実行する
 */
final class TraceLog
{
    /**
     * $send を実行し、その戻り値と、その間のログ（例外は文とトレース、原因の例外も含む）を返す
     *
     * @template T
     *
     * @param  Closure(): T  $send
     * @return array{T, string}
     */
    public static function capture(Closure $send): array
    {
        $path = tempnam(sys_get_temp_dir(), 'tulpa-log-');
        if ($path === false) {
            throw new RuntimeException('ログの一時ファイルを作れない');
        }
        config(['logging.default' => 'trace_log', 'logging.channels.trace_log' => ['driver' => 'single', 'path' => $path]]);
        // 作ったチャネルは使い回される。捨てないと、同じテストの2回目のログが、前の回のファイルへ書かれる
        Log::forgetChannel('trace_log');
        $traces = '';
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$traces): void {
            $exception = $event->context['exception'] ?? null;
            for (; $exception instanceof Throwable; $exception = $exception->getPrevious()) {
                $traces .= $exception->getMessage()."\n".$exception->getTraceAsString()."\n";
            }
        });
        $previous = [
            'zend.exception_ignore_args' => ini_set('zend.exception_ignore_args', '0'),
            'zend.exception_string_param_max_len' => ini_set('zend.exception_string_param_max_len', '15'),
        ];

        try {
            if (ini_get('zend.exception_ignore_args') !== '0') {
                throw new RuntimeException('例外の引数を残す設定にできない');
            }
            $result = $send();

            return [$result, file_get_contents($path)."\n".$traces];
        } finally {
            foreach ($previous as $name => $value) {
                ini_set($name, $value === false ? '' : $value);
            }
            unlink($path);
        }
    }
}
