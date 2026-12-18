<?php

use Illuminate\Support\Facades\DB;

// テストは開発用 DB ではなく testing DB に接続する（phpunit.xml の DB_DATABASE。設定のキャッシュがあると無視される）

test('tests run against the testing database', function () {
    expect(DB::connection()->getDatabaseName())->toBe('testing')
        ->and(DB::scalar('select database()'))->toBe('testing');
});
