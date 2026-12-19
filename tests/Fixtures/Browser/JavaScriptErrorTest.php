<?php

use Illuminate\Support\Facades\Route;
use Tests\Support\PageSmoke;
use Tests\TestCase;

// JavaScript のエラーが起きるページ（Browser の PageSmokeFixtureTest が別プロセスで実行し、非ゼロで終わることを確かめる）

pest()->extend(TestCase::class);

test('フィクスチャのページで JavaScript のエラーが起きる', function () {
    Route::get('/browser-fixture', fn () => '<!DOCTYPE html><html><body><p>フィクスチャのページ</p><script>throw new Error("browser-fixture-error");</script></body></html>');

    $page = visit('/browser-fixture');
    $page->assertSee('フィクスチャのページ');

    PageSmoke::assertClean($page);
});
