<?php

use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Pest\TestSuite;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Pest の設定
|--------------------------------------------------------------------------
|
| Feature のテストは Laravel のアプリを起動する Tests\TestCase で動かす。
| Arch のテストは Laravel のアプリを起動しない（Pest の素のテストケース）。CI の pint-larastan のジョブは .env を
| 作らないので、Laravel を起動すると .env を読めない警告で落ちる。Arch のテストと、そこから使う tests/Support/ の
| ArchRules・PestFixture・RepositoryFiles は、Laravel のファサードやヘルパー（base_path など）を使わない
| （使えばアプリが無いので、ローカルでもその場で落ちる）。
| 既定の実行は Unit と Feature（phpunit.xml の defaultTestSuite）。Arch は --testsuite Arch で実行する
| （scripts/verify.sh の laravel-arch）。
| tests/Fixtures/ は既定の実行に含めない（phpunit.xml の testsuites に無い）。
| フィクスチャは Feature と Arch のテストが別プロセスの Pest で実行する。
|
*/

pest()->extend(TestCase::class)->in('Feature');

// Arch のテストが Laravel のテストケースで動いていたら、各テストの前に落とす（上の in('Feature') に Arch を足すなどの
// 取り違えを、.env のある手元でも落とすため）
pest()->in('Arch')->beforeEach(function () {
    if (TestSuite::getInstance()->test instanceof LaravelTestCase) {
        throw new RuntimeException('Arch のテストが Laravel のアプリを起動するテストケースで動いている（tests/Pest.php）');
    }
});
