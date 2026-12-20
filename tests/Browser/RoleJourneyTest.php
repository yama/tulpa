<?php

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Auth\AuthManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\seed;

// 4ロールそれぞれが、本物のブラウザの狭い画面と広い画面で「ログイン → 自分の入口 → ナビゲーションの全項目 → 範囲外の入口で 403 →
// ログアウト → 入口を開くとログイン画面」を通す（ExecPlan 007 U6・008 U4）。ユーザーは DevelopmentUserSeeder の4人。
// 配色は visit() の直後にしか選べない（後から呼ぶと、別のページが開く）。寸法は途中でも替えられる。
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

// 画面の寸法。Tailwind の lg（幅 1024px）より狭いか、それ以上か
const JOURNEY_SIZES = ['狭い画面' => [390, 844], '広い画面' => [1280, 800]];

/** 見えているナビゲーションの位置。下端に全幅で付いていれば「下」、左端にあって本文より左で終われば「左」 */
const VISIBLE_NAVIGATIONS = <<<'JS'
    (() => [...document.querySelectorAll('nav, [role=navigation]')]
        .map((nav) => nav.getBoundingClientRect())
        .filter((rect) => rect.width > 0 && rect.height > 0)
        .map((rect) => {
            if (rect.left === 0 && rect.right === innerWidth && rect.bottom === innerHeight && rect.top > innerHeight / 2) {
                return '下';
            }

            return rect.left === 0 && rect.right <= document.querySelector('main').getBoundingClientRect().left ? '左' : 'ほかの位置';
        })
        .join())()
    JS;

const NO_HORIZONTAL_OVERFLOW = 'document.documentElement.scrollWidth <= innerWidth';

/**
 * 着いた画面を、パスと h1 と配色で確かめる。入口の見出しはナビゲーションの項目と同じ文字なので、画面の中の文字では見分けられない
 */
function assertScreen(PendingAwaitablePage $page, string $path, string $heading, bool $dark): void
{
    $page->assertPathIs($path)
        ->assertScript('[...document.querySelectorAll("h1")].map((h1) => h1.textContent.trim()).join()', $heading)
        ->assertScript('getComputedStyle(document.documentElement).colorScheme', $dark ? 'dark' : 'light')
        ->assertScript(NO_HORIZONTAL_OVERFLOW);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

// 項目（表示名・着く画面のパス）は、App\View\Navigation から作らず、設計書（ui-and-screen-design.md「5. ナビゲーション」）から直に書く。
// 最後の値は、暗い表示で通す画面の寸法（もう一方は明るい表示）。どの画面も両方の配色で1回ずつ見て、オーナーとエージェントは
// 同じ画面なので組み合わせを逆にし、タブと列のどちらも両方の配色で見る
dataset('journeys', [
    'オーナー' => [UserRole::Owner, ['ダッシュボード' => '/agent', 'クライアント' => '/agent/clients', 'エンジニア' => '/agent/engineers'], '/engineer', '広い画面'],
    'エージェント' => [UserRole::Agent, ['ダッシュボード' => '/agent', 'クライアント' => '/agent/clients', 'エンジニア' => '/agent/engineers'], '/client', '狭い画面'],
    'エンジニア' => [UserRole::Engineer, ['ホーム' => '/engineer', '稼働' => '/engineer/work-records', '契約' => '/engineer/contracts', 'プロフィール' => '/engineer/profile'], '/agent', '広い画面'],
    'クライアント担当者' => [UserRole::ClientContact, [], '/engineer', '狭い画面'],
]);

test('ログインして全項目を押して移り、範囲外の入口は 403 の画面で、ログアウトすると入口を開いてもログイン画面になる', function (UserRole $role, array $items, string $forbidden, string $darkSize, string $size) {
    /** @var array<string, string> $items */
    seed(DevelopmentUserSeeder::class);
    $email = array_search($role, DevelopmentUserSeeder::USERS, true);
    expect($email)->toBeString();
    $entry = $items === [] ? '/client' : reset($items);
    $heading = $items === [] ? '稼働報告' : array_key_first($items);

    $dark = $size === $darkSize;
    $page = $dark ? visit('/login')->inDarkMode() : visit('/login')->inLightMode();
    $page->resize(...JOURNEY_SIZES[$size]);
    assertScreen($page, '/login', config()->string('app.name'), $dark);
    $page->assertSee('メールアドレス');

    $page->fill('email', (string) $email)
        ->fill('password', DevelopmentUserSeeder::PASSWORD)
        ->press('ログイン');
    assertScreen($page, $entry, $heading, $dark);
    $page->assertScript('document.querySelectorAll("nav, [role=navigation]").length > 0', $items !== [])
        ->assertScript(VISIBLE_NAVIGATIONS, match (true) {
            $items === [] => '',
            $size === '狭い画面' => '下',
            default => '左',
        });

    // 入口から始めて、2つ目からの項目を順に押し、最後に1つ目を押して入口へ戻る
    foreach ([...array_slice($items, 1), ...array_slice($items, 0, 1)] as $label => $path) {
        forgetMemory();
        $page->click("nav:visible :text-is(\"{$label}\")");
        assertScreen($page, $path, $label, $dark);
    }

    forgetMemory();
    $page->navigate($forbidden);
    assertScreen($page, $forbidden, 'このページは開けません', $dark);
    $page->assertTitle('このページは開けません')
        ->assertSee('このページを開く権限がありません。')
        ->assertDontSee($heading);

    forgetMemory();
    $page->press('ログアウト');
    $page->assertPathIs('/login')->assertSee('メールアドレス');
    PageSmoke::assertClean($page);

    forgetMemory();
    $page->navigate($entry);
    $page->assertPathIs('/login')->assertSee('メールアドレス')->assertDontSee($heading);
    PageSmoke::assertClean($page);
})->with('journeys')->with(array_keys(JOURNEY_SIZES));

test('画面より長い本文を送っても、ナビゲーションは同じ位置に残り、本文の最後がタブに隠れない', function () {
    Route::get('/agent/long', fn () => Blade::render(<<<'BLADE'
        <x-layouts::app title="長い画面">
            <x-page heading="長い画面">
                @foreach (range(1, 100) as $line)
                    <p>{{ $line }} 行目</p>
                @endforeach
            </x-page>
        </x-layouts::app>
        BLADE))->middleware(['web', 'auth']);
    actingAs(User::factory()->agent()->makeOne());

    $page = visit('/agent/long');

    // 1023 と 1024 は、タブと列が入れ替わる境目
    foreach ([[390, 844, '下'], [1023, 800, '下'], [1024, 800, '左'], [1280, 800, '左']] as [$width, $height, $navigation]) {
        $page->resize($width, $height);
        $page->script('scrollTo(0, 0)');
        $page->assertScript('document.querySelector("main").getBoundingClientRect().bottom > innerHeight * 2')
            ->assertScript(NO_HORIZONTAL_OVERFLOW)
            ->assertScript(VISIBLE_NAVIGATIONS, $navigation);

        $page->script('scrollTo(0, document.documentElement.scrollHeight)');
        $page->assertScript('scrollY > 0 && Math.abs(scrollY + innerHeight - document.documentElement.scrollHeight) <= 1')
            ->assertScript(VISIBLE_NAVIGATIONS, $navigation);
        $bottom = $navigation === '下' ? 'document.querySelector("nav.dock").getBoundingClientRect().top' : 'innerHeight';
        $page->assertScript("document.querySelector('main > :last-child').getBoundingClientRect().bottom <= {$bottom}");
    }
    PageSmoke::assertClean($page);
});
