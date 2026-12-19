<?php

use App\Enums\UserRole;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Auth\AuthManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PageSmoke;

use function Pest\Laravel\seed;

// 4ロールそれぞれが、本物のブラウザで「ログイン → 自分の入口 → 範囲外の入口で 403 → ログアウト → 入口を開くとログイン画面」を
// 通す（ExecPlan 007 U6）。ユーザーは DevelopmentUserSeeder の4人。
// ブラウザの通信は、Pest がテストのプロセスの中で立てたサーバが受けるので、DB はテストのトランザクション（RefreshDatabase）を
// そのまま見て、セッション（phpunit.xml の array）はプロセスのメモリの保存先に残る。ただし、認証のガードが覚えたユーザーと
// セッションのオブジェクトの中身も次の通信へ持ち越されるので、画面を開く前に forgetMemory() で捨て、ログインの状態が
// ブラウザのクッキーで運ばれたセッションの保存先から読み直されるようにする（tests/Support/SessionClient.php と同じ考え方）

uses(RefreshDatabase::class);

/**
 * 前の通信のログイン状態をメモリから捨てる。セッションの保存先は残す
 */
function forgetMemory(): void
{
    app(AuthManager::class)->forgetGuards();
    app('session.store')->flush();
}

dataset('journeys', [
    'オーナー' => [UserRole::Owner, '/agent', 'エージェント用ダッシュボード', '/engineer'],
    'エージェント' => [UserRole::Agent, '/agent', 'エージェント用ダッシュボード', '/client'],
    'エンジニア' => [UserRole::Engineer, '/engineer', 'エンジニア用ダッシュボード', '/agent'],
    'クライアント担当者' => [UserRole::ClientContact, '/client', 'クライアント担当者用ダッシュボード', '/engineer'],
]);

test('ログインして自分の入口に着き、範囲外の入口は 403 の画面で、ログアウトすると入口を開いてもログイン画面になる', function (UserRole $role, string $entry, string $heading, string $forbidden) {
    seed(DevelopmentUserSeeder::class);
    $email = array_search($role, DevelopmentUserSeeder::USERS, true);
    expect($email)->toBeString();

    $page = visit('/login');
    $page->assertPathIs('/login')->assertSee('メールアドレス');
    PageSmoke::assertClean($page);

    $page->fill('email', (string) $email)
        ->fill('password', DevelopmentUserSeeder::PASSWORD)
        ->press('ログイン');
    $page->assertPathIs($entry)->assertSee($heading);
    PageSmoke::assertClean($page);

    forgetMemory();
    $page->navigate($forbidden);
    $page->assertPathIs($forbidden)
        ->assertTitle('このページは開けません')
        ->assertSee('このページを開く権限がありません。')
        ->assertDontSee($heading);
    PageSmoke::assertClean($page);

    forgetMemory();
    $page->press('ログアウト');
    $page->assertPathIs('/login')->assertSee('メールアドレス');
    PageSmoke::assertClean($page);

    forgetMemory();
    $page->navigate($entry);
    $page->assertPathIs('/login')->assertSee('メールアドレス')->assertDontSee($heading);
    PageSmoke::assertClean($page);
})->with('journeys');
