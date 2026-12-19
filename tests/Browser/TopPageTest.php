<?php

use Tests\Support\PageSmoke;

// トップページを本物のブラウザ（Playwright の Chromium）で開き、表示と JavaScript のエラーが無いことを確かめる（ExecPlan 006 U8）。
// あわせて、サーバから配信される Livewire と同梱の Alpine.js が動いていること、生成物（public/build）の CSS が当たって
// いること（daisyUI の意味の色クラス bg-base-100 で body の背景が透明でない）を確かめる。

test('トップページが表示され、JavaScript のエラーとコンソールの出力が無い', function () {
    $appName = config('app.name');
    if (! is_string($appName) || $appName === '') {
        throw new RuntimeException('config(\'app.name\') が空でない文字列でない');
    }

    $page = visit('/');

    $page->assertTitle($appName)
        ->assertSee($appName)
        ->assertScript('typeof window.Livewire === "object" && typeof window.Alpine === "object"')
        ->assertScript('getComputedStyle(document.body).backgroundColor !== "rgba(0, 0, 0, 0)"');

    PageSmoke::assertClean($page);
});
