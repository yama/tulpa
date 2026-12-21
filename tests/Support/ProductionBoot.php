<?php

namespace Tests\Support;

use App\Providers\AppServiceProvider;
use Closure;

/**
 * 環境を production にして AppServiceProvider の起動をやり直した状態で、処理を実行する。
 * 終わったら（例外でも）元の環境に戻し、起動をもう一度やり直す。
 * 厳格な設定の警告が storage/logs へ溜まらないよう、その間のログは null のチャンネルへ送る
 */
final class ProductionBoot
{
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function run(Closure $callback): mixed
    {
        $original = app()->environment();
        $originalLogging = config('logging.default');
        app()->detectEnvironment(fn (): string => 'production');
        config(['logging.default' => 'null']);
        try {
            (new AppServiceProvider(app()))->boot();

            return $callback();
        } finally {
            app()->detectEnvironment(fn (): string => $original);
            config(['logging.default' => $originalLogging]);
            (new AppServiceProvider(app()))->boot();
        }
    }
}
