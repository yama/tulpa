<?php

use Tests\Support\PestFixture;

// phpunit.xml の failOn* で、スキップ・未完了・todo・リスキーが Pest の終了コードを非ゼロにすることを、
// tests/Fixtures/Strictness/ を本番と同じ phpunit.xml の別プロセスで実行して確かめる。
// 対照として、同じコマンドで通るフィクスチャが 0 で終わることも確かめる（別の理由の失敗で通らないため）。

test('the passing fixture exits with zero under the same configuration', function () {
    $result = PestFixture::run('tests/Fixtures/Strictness/PassingTest.php');

    expect($result->exitCode())->toBe(0, $result->output().$result->errorOutput())
        ->and($result->output())->toMatch('/^\s*Tests:\s+1 passed \(/m');
});

test('a fixture that does not pass exits non-zero', function (string $file, string $summary) {
    $result = PestFixture::run("tests/Fixtures/Strictness/{$file}");

    expect($result->exitCode())->not->toBe(0)
        ->and($result->output())->toMatch('/^\s*Tests:\s+'.preg_quote($summary, '/').' \(/m');
})->with([
    'skipped' => ['SkippedTest.php', '1 skipped'],
    'incomplete' => ['IncompleteTest.php', '1 incomplete'],
    'todo' => ['TodoTest.php', '1 todo'],
    'risky' => ['RiskyTest.php', '1 risky'],
]);
