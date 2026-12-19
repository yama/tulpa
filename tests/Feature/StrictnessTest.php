<?php

use Tests\Support\PestFixture;

// phpunit.xml の failOn* で、スキップ・未完了・todo・リスキー・警告が Pest の終了コードを非ゼロにすることを、
// tests/Fixtures/Strictness/ を本番と同じ phpunit.xml の別プロセスで実行して確かめる。
// 警告は @ で抑えたものも落とす（phpunit.xml の source の ignoreSuppressionOf*）。
// 対照として、同じコマンドで通るフィクスチャが 0 で終わることも確かめる（別の理由の失敗で通らないため）。

test('同じ設定で、通るフィクスチャが 0 で終わる', function () {
    $result = PestFixture::run('tests/Fixtures/Strictness/PassingTest.php');

    expect($result->exitCode())->toBe(0, $result->output().$result->errorOutput())
        ->and($result->output())->toMatch('/^\s*Tests:\s+1 passed \(/m');
});

test('通らないフィクスチャが非ゼロで終わる', function (string $file, string $summary) {
    $result = PestFixture::run("tests/Fixtures/Strictness/{$file}");

    expect($result->exitCode())->not->toBe(0)
        ->and($result->output())->toMatch('/^\s*Tests:\s+'.preg_quote($summary, '/').' \(/m');
})->with([
    'スキップ' => ['SkippedTest.php', '1 skipped'],
    '未完了' => ['IncompleteTest.php', '1 incomplete'],
    '書きかけ（todo）' => ['TodoTest.php', '1 todo'],
    'リスキー' => ['RiskyTest.php', '1 risky'],
    '警告（E_USER_WARNING）' => ['WarningTest.php', '1 warning'],
    '@ で抑えた警告（E_USER_WARNING）' => ['SuppressedWarningTest.php', '1 warning'],
    'PHP の警告（E_WARNING）' => ['PhpWarningTest.php', '1 warning'],
    '@ で抑えた PHP の警告（E_WARNING）' => ['SuppressedPhpWarningTest.php', '1 warning'],
]);
