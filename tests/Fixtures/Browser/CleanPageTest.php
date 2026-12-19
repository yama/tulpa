<?php

use Illuminate\Support\Facades\Route;
use Tests\Support\PageSmoke;
use Tests\TestCase;

// 対照: エラーもコンソールの出力も無いページ（Browser の PageSmokeFixtureTest が別プロセスで実行し、0 で終わることを確かめる）

pest()->extend(TestCase::class);

test('フィクスチャのページが検査を通る', function () {
    Route::get('/browser-fixture', fn () => '<!DOCTYPE html><html><body><p>フィクスチャのページ</p><script>window.browserFixture = 1;</script></body></html>');

    $page = visit('/browser-fixture');
    $page->assertSee('フィクスチャのページ');

    PageSmoke::assertClean($page);
});
