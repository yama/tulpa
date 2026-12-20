<?php

namespace Tests\Support;

use App\Providers\AppServiceProvider;
use Closure;

/**
 * 環境を production にして AppServiceProvider の起動をやり直した状態で、処理を実行する。
 * 終わったら（例外でも）元の環境に戻し、起動をもう一度やり直す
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
        app()->detectEnvironment(fn (): string => 'production');
        try {
            (new AppServiceProvider(app()))->boot();

            return $callback();
        } finally {
            app()->detectEnvironment(fn (): string => $original);
            (new AppServiceProvider(app()))->boot();
        }
    }
}
