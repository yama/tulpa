<?php

use function Pest\Laravel\get;

// 未ログインで最初に開く画面が 200 を返す（ExecPlan 006 U6 ではトップページ。007 U3 で / がログインへの振り分けになり、
// 未ログインで開ける画面はログイン画面になった）

test('ログイン画面が 200 を返す', function () {
    get('/login')->assertStatus(200);
});
