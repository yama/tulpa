<?php

use App\Enums\UserRole;
use App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;

// 画面を部品とレイアウトで組み立てた結果を確かめる（ExecPlan 008 U2）。部品そのものは ComponentTest、ログインの動きは LoginTest

/** 見出しと本文の枠が、画面に1つずつあることを確かめる */
function assertOneHeading(string $html, string $heading): void
{
    expect(substr_count($html, '<main'))->toBe(1)
        ->and(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toMatch('#<h1[^>]*>'.preg_quote(e($heading), '#').'</h1>#');
}

test('ログイン画面は、見出しとタイトルをエスケープして出し、入力の補助の属性を持つ', function () {
    config(['app.name' => '<b>"名前" & 記号</b>']);

    $html = (string) get('/login')->assertOk()->assertDontSee('role="alert"', false)->getContent();

    assertOneHeading($html, '<b>"名前" & 記号</b>');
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

test('入口と行き先の画面は、見出しと「準備中」を出す', function (UserRole $role, string $path, string $heading) {
    $html = (string) actingAs(User::factory()->makeOne(['role' => $role]))->get($path)->assertOk()->assertSee('準備中')->getContent();

    assertOneHeading($html, $heading);
    expect($html)->toContain("<title>{$heading}</title>");
})->with([
    [UserRole::Agent, '/agent', 'ダッシュボード'],
    [UserRole::Agent, '/agent/clients', 'クライアント'],
    [UserRole::Agent, '/agent/engineers', 'エンジニア'],
    [UserRole::Engineer, '/engineer', 'ホーム'],
    [UserRole::Engineer, '/engineer/work-records', '稼働'],
    [UserRole::Engineer, '/engineer/contracts', '契約'],
    [UserRole::Engineer, '/engineer/profile', 'プロフィール'],
    [UserRole::ClientContact, '/client', '稼働報告'],
]);

test('403 の画面は、見出しと、自分の入口へ戻るリンクを出す', function () {
    $html = (string) actingAs(User::factory()->engineer()->makeOne())->get('/agent')->assertForbidden()
        ->assertSee('href="'.url('/').'"', false)->assertSee('最初の画面へ戻る')->getContent();

    assertOneHeading($html, 'このページは開けません');
});
