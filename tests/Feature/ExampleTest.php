<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\get;

// 未ログインで最初に開く画面が 200 を返す（ExecPlan 006 U6 ではトップページ。007 U3 で / がログインへの振り分けになり、
// 未ログインで開ける画面はログイン画面になった）

// 上の帯がデモ中かを DB から読む（ExecPlan 040 U1）
uses(RefreshDatabase::class);

test('ログイン画面が 200 を返す', function () {
    get('/login')->assertStatus(200);
});
