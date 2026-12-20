<?php

use PHPUnit\Framework\ExpectationFailedException;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

// ログイン画面が、明るい表示と暗い表示のどちらでも読めることを確かめる（ExecPlan 008 U4）。
// 403・入口・行き先の画面は、RoleJourneyTest が通しの中で確かめる

test('ログイン画面は、誤りの文が出ていても、端末の設定の配色で読める', function (string $scheme) {
    $page = $scheme === 'dark' ? visit('/login')->inDarkMode() : visit('/login')->inLightMode();

    $page->assertScript('getComputedStyle(document.documentElement).colorScheme', $scheme);
    Readability::assertClean($page);

    $page->press('ログイン');
    $page->assertScript('document.querySelectorAll("[role=alert]").length', 2);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
})->with(['light', 'dark']);

// 検査が、主ボタンの色を見落とさないこと（Readability の説明の「判定できない」に落ちると、違反が出ない）
test('読みやすさの検査は、主ボタンの文字が読みにくい色を落とす', function () {
    $page = visit('/login')->inDarkMode();
    Readability::assertClean($page);

    // daisyUI の標準の dark の主ボタンの色（コントラスト比 4.12）
    $page->script('document.documentElement.style.setProperty("--color-primary", "oklch(58% 0.233 277.117)")');

    expect(fn () => Readability::assertClean($page))->toThrow(ExpectationFailedException::class, 'btn-primary');
});
