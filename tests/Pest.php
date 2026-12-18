<?php

use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Pest の設定
|--------------------------------------------------------------------------
|
| Feature と Arch のテストは Laravel のアプリを起動する Tests\TestCase で動かす（Arch は
| 違反のフィクスチャを別プロセスで実行するのに Laravel の Process を使う）。
| 既定の実行は Unit と Feature（phpunit.xml の defaultTestSuite）。Arch は --testsuite Arch で実行する
| （scripts/verify.sh の laravel-arch）。
| tests/Fixtures/ は既定の実行に含めない（phpunit.xml の testsuites に無い）。
| フィクスチャは Feature と Arch のテストが別プロセスの Pest で実行する。
|
*/

pest()->extend(TestCase::class)->in('Feature', 'Arch');
