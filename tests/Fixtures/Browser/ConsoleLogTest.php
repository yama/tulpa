<?php

use Illuminate\Support\Facades\Route;
use Tests\Support\PageSmoke;
use Tests\TestCase;

// console.log を出すページ（Browser の PageSmokeFixtureTest が別プロセスで実行し、非ゼロで終わることを確かめる）

pest()->extend(TestCase::class);

test('フィクスチャのページがコンソールに出力する', function () {
    Route::get('/browser-fixture', fn () => '<!DOCTYPE html><html><body><p>フィクスチャのページ</p><script>console.log("browser-fixture-log");</script></body></html>');

    $page = visit('/browser-fixture');
    $page->assertSee('フィクスチャのページ');

    PageSmoke::assertClean($page);
});
