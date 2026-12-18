<?php

use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Pest の設定
|--------------------------------------------------------------------------
|
| Feature のテストは Laravel のアプリを起動する Tests\TestCase で動かす。
| tests/Fixtures/ は既定の実行に含めない（phpunit.xml の testsuites に無い）。
| フィクスチャは Feature のテストが別プロセスの Pest で実行する。
|
*/

pest()->extend(TestCase::class)->in('Feature');
