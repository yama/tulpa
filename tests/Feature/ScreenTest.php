<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PageHeading;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;

// 画面を部品とレイアウトで組み立てた結果を確かめる（ExecPlan 008 U2）。部品そのものは ComponentTest、ログインの動きは LoginTest

// 上の帯がデモ中かを DB から読む（ExecPlan 040 U1）
uses(RefreshDatabase::class);

test('ログイン画面は、見出しとタイトルをエスケープして出し、入力の補助の属性を持つ', function () {
    config(['app.name' => '<b>"名前" & 記号</b>']);

    $html = (string) get('/login')->assertOk()->assertDontSee('role="alert"', false)->getContent();

    PageHeading::assertOne($html, '<b>"名前" & 記号</b>');
    expect($html)->toContain('<title>'.e('ログイン - <b>"名前" & 記号</b>').'</title>')
        ->toMatch('/<form [^>]*\bnovalidate\b/')
        ->toMatch('/<input\s[^>]*name="email"[^>]*\brequired\b[^>]*\bautofocus\b[^>]*autocomplete="username"/')
        ->toMatch('/<input\s[^>]*name="password"[^>]*\brequired\b[^>]*autocomplete="current-password"/');
});

test('ログインの入力の誤りは、1回ずつ、その入力欄に結び付いて出る', function () {
    $html = (string) followingRedirects()->from('/login')->post('/login', ['email' => '', 'password' => ''])->assertOk()->getContent();

    expect(substr_count($html, 'role="alert"'))->toBe(2);
    foreach (['email' => 'メールアドレスを入力してください。', 'password' => 'パスワードを入力してください。'] as $name => $message) {
        expect(substr_count($html, $message))->toBe(1)
            ->and($html)->toMatch("/<input\s[^>]*name=\"{$name}\"[^>]*aria-invalid=\"true\" aria-describedby=\"error-{$name}\"/")
            ->toMatch("/<p id=\"error-{$name}\" role=\"alert\"[^>]*>{$message}</");
    }
});

// 入口と行き先の画面の見出しと <title> は、それぞれの画面のテストが見る。
// エンジニアのホーム（/engineer）は EngineerHomeScreenTest（ExecPlan 013 U3）、
// 「稼働」（/engineer/work-records）は EngineerWorkRecordScreenTest（ExecPlan 015 U1）、
// 「プロフィール」（/engineer/profile）は EngineerProfileScreenTest（ExecPlan 018 U1）、
// クライアント担当者の入口（/client）は ClientWorkReportScreenTest（ExecPlan 017 U1）、
// エージェントとオーナーの入口（/agent）は AgentWorkReportScreenTest（ExecPlan 017 U3）

test('403 の画面は、見出しと、自分の入口へ戻るリンクを出す', function () {
    $html = (string) actingAs(User::factory()->engineer()->makeOne())->get('/agent')->assertForbidden()
        ->assertSee('href="'.url('/').'"', false)->assertSee('最初の画面へ戻る')->getContent();

    PageHeading::assertOne($html, 'このページは開けません');
});
