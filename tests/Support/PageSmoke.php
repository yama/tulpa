<?php

namespace Tests\Support;

use Pest\Browser\Api\PendingAwaitablePage;

/**
 * ブラウザで開いたページに、JavaScript のエラーとコンソールの出力が無いことを確かめる（Pest Browser Testing。ExecPlan 006 U8）。
 *
 * tests/Browser/ のテストと、落ちることを確かめる tests/Fixtures/Browser/ のフィクスチャが同じ検査を使う
 * （フィクスチャで確かめた検査と、本物のテストの検査が食い違わないため）。
 * 捉えるのは、ページの読み込みから検査までに window の error イベントになったエラー（読み込んだスクリプトの例外・
 * 構文の誤りを含む）と console.log だけ。Pest が集めないので、次は捉えない:
 * - Promise の未処理の拒否（unhandledrejection）
 * - console.error・console.warn・console.info
 * - スクリプトや CSS の読み込みの失敗（404 など）
 * - 検査の時点より後に起きるエラー
 */
final class PageSmoke
{
    public static function assertClean(PendingAwaitablePage $page): void
    {
        $page->assertNoJavaScriptErrors()
            ->assertNoConsoleLogs();
    }
}
