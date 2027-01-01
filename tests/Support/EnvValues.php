<?php

namespace Tests\Support;

use Closure;

/**
 * 環境変数を、手元の .env の中身に左右されない値にして、config のファイルなどを読む（ExecPlan 041）。
 * env() は $_SERVER・$_ENV・putenv の順に見て、空の値でも先に見つけたものを返すので、3つとも外してから入れ、終わったら3つとも戻す
 */
final class EnvValues
{
    /**
     * @template T
     *
     * @param  array<string, string|null>  $values  null は、項目が無い状態
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function during(array $values, Closure $callback): mixed
    {
        $saved = [];
        foreach ($values as $key => $value) {
            $saved[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            self::set($key, false, $value, null);
        }

        try {
            return $callback();
        } finally {
            foreach ($saved as $key => [$process, $env, $server]) {
                self::set($key, $process, $env, $server);
            }
        }
    }

    private static function set(string $key, string|false $process, mixed $env, mixed $server): void
    {
        putenv($process === false ? $key : "{$key}={$process}");
        unset($_ENV[$key], $_SERVER[$key]);
        if ($env !== null) {
            $_ENV[$key] = $env;
        }
        if ($server !== null) {
            $_SERVER[$key] = $server;
        }
    }
}
