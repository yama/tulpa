<?php

use Illuminate\Support\Facades\DB;

// CI の Pest の行列（.github/workflows/ci.yml の pest）の各行が、行の DB サーバに本当に接続していることを確かめる（ExecPlan 006 U5）。
// EXPECTED_DB_SERVER は行列の値（mysql-8.0 か mariadb-10.6）。未設定（ローカルの Sail）なら mysql-8.0 を期待する。
// 行が誤ったサービスやドライバに向いていれば落ちる（MariaDB の行が MySQL で通ってしまうことを防ぐ）

test('the database driver and server version match EXPECTED_DB_SERVER', function () {
    $raw = getenv('EXPECTED_DB_SERVER');
    $expected = $raw === false ? 'mysql-8.0' : $raw;

    [$driver, $pattern] = match ($expected) {
        'mysql-8.0' => ['mysql', '/^8\.0\.\d+$/'],
        'mariadb-10.6' => ['mariadb', '/^10\.6\.\d+-MariaDB/'],
        default => throw new RuntimeException("知らない EXPECTED_DB_SERVER: {$expected}（mysql-8.0 か mariadb-10.6）"),
    };

    expect(DB::connection()->getDriverName())->toBe($driver)
        ->and(DB::scalar('select version()'))->toBeString()->toMatch($pattern);
});
