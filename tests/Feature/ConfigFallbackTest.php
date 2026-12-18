<?php

use Illuminate\Support\Env;
use Tests\Support\HostingEnvDefaults;

// .env にキーが無いときの config の既定値（env() の第2引数）も、共有ホスティングで動く値であること。
// 環境変数を一時的に消して config のファイルを読み直し、HostingEnvDefaults::ALLOWED と照らす。
// config/broadcasting.php は雛形に無いので、フレームワークの既定の設定を読む。

/**
 * @return mixed 環境変数 $key を消した状態で $file を読んだときの $field の値
 */
function configWithoutEnv(string $file, string $key, string $field): mixed
{
    $saved = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
    putenv($key);
    unset($_ENV[$key], $_SERVER[$key]);

    try {
        // env() と同じ読み方（Env::get）で、キーが本当に消えたことを確かめる
        expect(Env::get($key))->toBeNull();

        $config = require $file;
        if (! is_array($config)) {
            throw new UnexpectedValueException("{$file} が配列を返さない");
        }

        if (! array_key_exists($field, $config)) {
            throw new UnexpectedValueException("{$file} に {$field} が無い");
        }

        return $config[$field];
    } finally {
        if ($saved[0] !== false) {
            putenv("{$key}={$saved[0]}");
        }
        if ($saved[1] !== null) {
            $_ENV[$key] = $saved[1];
        }
        if ($saved[2] !== null) {
            $_SERVER[$key] = $saved[2];
        }
    }
}

test('config falls back to shared hosting defaults when the env key is missing', function (string $key, string $file, string $field) {
    $path = is_file(config_path($file)) ? config_path($file) : base_path("vendor/laravel/framework/config/{$file}");

    expect(configWithoutEnv($path, $key, $field))->toBeIn(HostingEnvDefaults::ALLOWED[$key]);
})->with([
    'queue' => ['QUEUE_CONNECTION', 'queue.php', 'default'],
    'cache' => ['CACHE_STORE', 'cache.php', 'default'],
    'session' => ['SESSION_DRIVER', 'session.php', 'driver'],
    'broadcast' => ['BROADCAST_CONNECTION', 'broadcasting.php', 'default'],
]);

test('every key the checker allows has a fallback test', function () {
    expect(array_keys(HostingEnvDefaults::ALLOWED))
        ->toBe(['QUEUE_CONNECTION', 'CACHE_STORE', 'SESSION_DRIVER', 'BROADCAST_CONNECTION']);
});
