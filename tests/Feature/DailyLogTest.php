<?php

use Dotenv\Dotenv;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\File;
use Tests\Support\RepositoryFiles;

// ログを日ごとのファイルに分け、14個だけ残す（ExecPlan 041 U1。hosting-and-operations-constraints.md「4.2」）。
// Monolog はファイルの名前に OS の時計を使い、テストの時計（travelTo）では動かない。名前は、書く前後で同じだった日付と比べる

const DAILY_LOG_STORAGE = 'tulpa-daily-log-';

beforeEach(function () {
    $storage = sys_get_temp_dir().'/'.DAILY_LOG_STORAGE.bin2hex(random_bytes(8));
    File::makeDirectory("{$storage}/logs", recursive: true);
    app()->useStoragePath($storage);
});

// アプリはテストごとに作り直されるので、置き場所は戻さなくてよい
afterEach(function () {
    if (str_contains(storage_path(), DAILY_LOG_STORAGE)) {
        File::deleteDirectory(storage_path());
    }
});

/**
 * LOG_ で始まる環境変数を $values だけにして config/logging.php を読み、既定のチャンネルへ1行ずつ書く
 *
 * @param  array<string, string|null>  $values
 * @return string 書いた日
 */
function writeDailyLog(array $values, int $lines = 1): string
{
    $keys = array_unique([...array_filter(array_keys(getenv() + $_ENV + $_SERVER), fn (int|string $key): bool => str_starts_with((string) $key, 'LOG_')), ...array_keys($values)]);
    $saved = [];
    foreach ($keys as $key) {
        $saved[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
        if (isset($values[$key])) {
            $_ENV[$key] = $values[$key];
        }
    }

    try {
        config(['logging' => require config_path('logging.php')]);
    } finally {
        foreach ($saved as $key => [$process, $env, $server]) {
            putenv($process === false ? $key : "{$key}={$process}");
            unset($_ENV[$key]);
            if ($env !== null) {
                $_ENV[$key] = $env;
            }
            if ($server !== null) {
                $_SERVER[$key] = $server;
            }
        }
    }

    $log = new LogManager(app());
    $before = date('Y-m-d');
    for ($line = 1; $line <= $lines; $line++) {
        $log->error("確かめの行 {$line}");
    }

    // 書いている間に日が変わったら、新しい日でもう一度書く
    return $before === date('Y-m-d') ? $before : writeDailyLog($values, $lines);
}

/**
 * @return list<string>
 */
function dailyLogFiles(): array
{
    return array_values(array_diff(scandir(storage_path('logs')) ?: [], ['.', '..']));
}

/**
 * 別々の日のファイルを14個置く
 *
 * @return list<string>
 */
function fourteenOldLogs(): array
{
    $names = array_map(fn (int $day): string => sprintf('laravel-2026-01-%02d.log', $day), range(1, 14));
    foreach ($names as $name) {
        File::put(storage_path("logs/{$name}"), "前の行\n");
    }

    return $names;
}

test('[041 U1] .env.example のままなら、日付の付いたファイルに書き、laravel.log は作らない', function () {
    $day = writeDailyLog(Dotenv::parse(RepositoryFiles::contents('.env.example')));

    expect(dailyLogFiles())->toContain("laravel-{$day}.log")
        ->and(dailyLogFiles())->not->toContain('laravel.log')
        ->and(File::get(storage_path("logs/laravel-{$day}.log")))->toContain('確かめの行 1');
});

test('[041 U1] LOG_ の環境変数が1つも無くても、同じになる', function () {
    $day = writeDailyLog([]);

    expect(dailyLogFiles())->toContain("laravel-{$day}.log")
        ->and(dailyLogFiles())->not->toContain('laravel.log');
});

test('[041 U1] 14個あるときに次の日の分を書くと、いちばん古い1個だけが消える', function () {
    $old = fourteenOldLogs();

    $day = writeDailyLog([], lines: 2);

    expect(dailyLogFiles())->toBe([...array_slice($old, 1), "laravel-{$day}.log"]);
});

test('[041 U1] LOG_DAILY_DAYS=30 なら、古いファイルは消えない', function () {
    $old = fourteenOldLogs();

    $day = writeDailyLog(['LOG_DAILY_DAYS' => '30'], lines: 2);

    expect(dailyLogFiles())->toBe([...$old, "laravel-{$day}.log"]);
});

test('[041 U1] 導入ガイドに、今動いている環境の移り方と、残す数の変え方がある', function () {
    $guide = RepositoryFiles::contents('docs/setup/installation.md');
    $update = explode("\n## ", explode("\n## 新しい版にするとき\n", $guide)[1] ?? '')[0];
    $public = explode("\n## ", explode("\n## 公開する場所\n", $guide)[1] ?? '')[0];

    expect($update)->toContain('`.env` の `LOG_STACK=single` を `LOG_STACK=daily` に書き換える')
        ->and($update)->toContain('前の `storage/logs/laravel.log` は、自動では消えない。要らなくなったら、手で消す')
        ->and($update)->toContain('`LOG_DAILY_DAYS=30`')
        ->and($update)->toContain('別のユーザーで動かしていると、毎日、その日に先に書いた側の持ち主でファイルができる')
        ->and($public)->toMatch('#/storage/logs/laravel-\d{4}-\d{2}-\d{2}\.log#');
});
