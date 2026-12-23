<?php

namespace Tests\Support;

use Pest\Browser\Api\PendingAwaitablePage;

/**
 * ブラウザテスト（tests/Browser/）の、押す操作と欄に入れる操作（ExecPlan 011 U9・013 U5 のテストから ExecPlan 015 U4 で移した）。
 *
 * Pest の click・fill・select は、当たる要素が無いと失敗せずに待ち続けるので、検査（満たさなければ数秒で落ちる）で、見えていることを先に見る
 */
final class BrowserActions
{
    /**
     * リンクかボタンを押す。先に前の通信のログイン状態をメモリから捨てる
     */
    public static function press(PendingAwaitablePage $page, string $target): void
    {
        $page->assertVisible($target);
        BrowserMemory::forget();
        $page->click($target);
    }

    /**
     * 入力欄に入れ（$fills）、選択欄で選ぶ（$selects。値か表記）。どちらも欄の名前（name）が鍵
     *
     * @param  array<string, string>  $fills
     * @param  array<string, string>  $selects
     */
    public static function enter(PendingAwaitablePage $page, array $fills, array $selects = []): void
    {
        foreach ([...$fills, ...$selects] as $name => $value) {
            $page->assertVisible("[name=\"{$name}\"]");
        }
        foreach ($fills as $name => $value) {
            $page->fill($name, $value);
        }
        foreach ($selects as $name => $value) {
            $page->select($name, $value);
        }
    }
}
