<?php

use Tests\Support\PestFixture;

// tests/Support/PageSmoke.php の検査が、JavaScript のエラー・コンソールの出力のあるページで落ちることを、
// tests/Fixtures/Browser/ を本番と同じ phpunit.xml の別プロセスの Pest で実行して確かめる（ExecPlan 006 U8）。
// 対照として、どちらも無いページが 0 で終わることも確かめる（別の理由の失敗で通らないため）。

test('同じ検査で、エラーの無いページのフィクスチャが 0 で終わる', function () {
    $result = PestFixture::run('tests/Fixtures/Browser/CleanPageTest.php');

    expect($result->exitCode())->toBe(0, $result->output().$result->errorOutput())
        ->and($result->output())->toMatch('/^\s*Tests:\s+1 passed \(/m');
});

test('検査に反するページのフィクスチャが非ゼロで終わる', function (string $file, string $message, string $detail) {
    $result = PestFixture::run("tests/Fixtures/Browser/{$file}");

    expect($result->exitCode())->not->toBe(0)
        ->and($result->output())->toContain($message)
        ->toContain($detail)
        ->toMatch('/^\s*Tests:\s+1 failed \(/m');
})->with([
    'JavaScript のエラー' => ['JavaScriptErrorTest.php', 'Expected no JavaScript errors', 'browser-fixture-error'],
    'console.log' => ['ConsoleLogTest.php', 'Expected no console logs', 'browser-fixture-log'],
]);
