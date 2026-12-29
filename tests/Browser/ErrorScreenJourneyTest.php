<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

// アドレス欄の無い画面でも、エラーの画面のリンクだけで自分の入口へ戻れること（ExecPlan 027 U3。ui-and-screen-design.md「5.4」）。
// 状態の番号ごとの条件は tests/Feature/ErrorScreenTest.php

uses(RefreshDatabase::class);

/**
 * 着いた画面を、見出しとパスで確かめ、横にはみ出さず、JavaScript のエラーが無く、読みやすいことを見る
 */
function assertErrorJourneyScreen(PendingAwaitablePage $page, string $path, string $heading): void
{
    $page->assertScript('[...document.querySelectorAll("h1")].map((h1) => h1.textContent.trim()).join()', $heading)
        ->assertPathIs($path)
        // CSS の読み込みの前や、取得に失敗した画面を見て、検査が空振りしないようにする
        ->assertScript('document.readyState', 'complete')
        ->assertScript('getComputedStyle(document.documentElement).getPropertyValue("--color-base-100").trim() !== ""')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

test('エンジニアが狭い画面で存在しない URL を開き、リンクだけで自分のホームへ戻れる', function () {
    User::factory()->engineer()->createOne(['email' => 'yamada@example.com']);
    $page = visit('/login');
    $page->resize(390, 844);
    BrowserActions::enter($page, ['email' => 'yamada@example.com', 'password' => 'password']);
    BrowserActions::press($page, 'ログイン');
    assertErrorJourneyScreen($page, '/engineer', 'ホーム');

    BrowserMemory::forget();
    $page->navigate('/engineer/xxx');
    assertErrorJourneyScreen($page, '/engineer/xxx', 'ページが見つかりません');

    BrowserActions::press($page, 'main a:text-is("最初の画面へ戻る")');
    assertErrorJourneyScreen($page, '/engineer', 'ホーム');
});

test('どのエラーの画面も、狭い画面で読みやすく、最初の画面へのリンクが送らずに見える', function (int $status, string $heading, bool $dark) {
    Route::get('/extra', fn () => abort($status))->middleware('web');

    $page = $dark ? visit('/extra')->inDarkMode() : visit('/extra')->inLightMode();
    $page->resize(390, 844);

    assertErrorJourneyScreen($page, '/extra', $heading);
    $page->assertScript(<<<'JS'
        (() => {
            const link = [...document.querySelectorAll('main a')].find((a) => a.textContent.trim() === '最初の画面へ戻る').getBoundingClientRect();

            return scrollY === 0 && link.height > 0 && link.top >= 0 && link.bottom <= innerHeight;
        })()
        JS);
})->with([
    '404' => [404, 'ページが見つかりません'],
    '419' => [419, 'ページの有効期限が切れました'],
    '429' => [429, 'アクセスが多すぎます'],
    '500' => [500, 'サーバーのエラー'],
    '503' => [503, 'ただいま利用できません'],
])->with(['明るい表示' => [false], '暗い表示' => [true]]);
