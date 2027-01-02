<?php

use App\Http\Controllers\Auth\FirstOwnerController;
use App\Models\User;
use App\Services\FirstOwnerPassphrase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserClock;
use Tests\Support\BrowserMemory;
use Tests\Support\FirstOwnerFile;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

// 導入者が、本物のブラウザの狭い画面で、ログイン画面の案内から最初のオーナーを作り、ログインする（ExecPlan 043 U1。access-control-and-roles.md「6.24」）。
// 細かい場合分けは tests/Feature/FirstOwnerTest.php

uses(RefreshDatabase::class);

beforeEach(fn () => BrowserClock::freeze('2027-02-12 10:00'));

const FIRST_OWNER_JOURNEY_PASSWORD = 'himitsu-no-kotoba';

/**
 * 見出しとパスの画面に着き、横にはみ出さず、JavaScript のエラーが無く、読みやすい
 */
function assertFirstOwnerScreen(PendingAwaitablePage $page, string $path, string $heading): void
{
    $page->assertScript('[...document.querySelectorAll("h1")].map((h1) => h1.textContent.trim()).join()', $heading)
        ->assertPathIs($path)
        ->assertScript('document.readyState', 'complete')
        ->assertScript('[innerWidth, document.documentElement.scrollWidth <= innerWidth]', [375, true]);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

function openFirstOwnerLogin(bool $dark): PendingAwaitablePage
{
    BrowserMemory::forget();
    $page = $dark ? visit('/login')->inDarkMode() : visit('/login')->inLightMode();
    $page->resize(375, 812);

    return $page;
}

test('ログイン画面の案内から開き、合言葉の誤りを直して作ると、ログインできる。作った後に「戻る」を押しても、名前とメールアドレスの入ったフォームは出ない', function (bool $dark) {
    $page = openFirstOwnerLogin($dark);
    assertFirstOwnerScreen($page, '/login', 'Tulpa');
    BrowserActions::press($page, 'main a:text-is("最初のオーナーを作る")');
    assertFirstOwnerScreen($page, '/first-owner', '最初のオーナーを作る');
    $page->assertSee(FirstOwnerPassphrase::PATH);

    $input = ['name' => '高橋 花子', 'email' => 'takahashi@example.net', 'password' => FIRST_OWNER_JOURNEY_PASSWORD, 'password_confirmation' => FIRST_OWNER_JOURNEY_PASSWORD];
    BrowserActions::enter($page, [...$input, 'passphrase' => 'chigau']);
    BrowserActions::press($page, 'main button:text-is("オーナーを作る")');
    $page->assertVisible('#error-passphrase');
    assertFirstOwnerScreen($page, '/first-owner', '最初のオーナーを作る');
    $page->assertSee(FirstOwnerController::WRONG_PASSPHRASE)
        ->assertScript('["passphrase", "name", "email", "password"].map((name) => document.querySelector(`[name=${name}]`).value)', ['', '高橋 花子', 'takahashi@example.net', '']);

    BrowserActions::enter($page, [...$input, 'passphrase' => FirstOwnerFile::value()]);
    BrowserActions::press($page, 'main button:text-is("オーナーを作る")');
    assertFirstOwnerScreen($page, '/login', 'Tulpa');
    $page->assertSee(FirstOwnerController::CREATED);
    expect(FirstOwnerFile::names())->toBe([])->and(User::query()->count())->toBe(1);

    foreach (['直した画面', '直す前の画面'] as $_) {
        BrowserMemory::forget();
        $page->back();
        $page->assertScript('[location.pathname, document.querySelector("h1")?.textContent.trim(), document.querySelectorAll("main input").length, document.readyState]', ['/first-owner', 'ページが見つかりません', 0, 'complete']);
    }

    BrowserMemory::forget();
    $page->navigate('/login');
    $page->assertDontSee('オーナーがまだいません。');
    BrowserActions::enter($page, ['email' => 'takahashi@example.net', 'password' => FIRST_OWNER_JOURNEY_PASSWORD]);
    BrowserActions::press($page, 'main button:text-is("ログイン")');
    assertFirstOwnerScreen($page, '/agent', 'ダッシュボード');
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('作れないときの案内も、狭い画面で読め、直してから「開き直す」を押すとフォームが出る', function (bool $dark) {
    FirstOwnerFile::put('mijikai');
    $page = openFirstOwnerLogin($dark);
    BrowserActions::press($page, 'main a:text-is("最初のオーナーを作る")');
    assertFirstOwnerScreen($page, '/first-owner', '最初のオーナーを作る');
    $page->assertSee('合言葉を読み取れません。');

    unlink(FirstOwnerFile::path());
    BrowserActions::press($page, 'main a:text-is("開き直す")');
    $page->assertVisible('[name="passphrase"]');
    assertFirstOwnerScreen($page, '/first-owner', '最初のオーナーを作る');
})->with(['明るい表示' => [false], '暗い表示' => [true]]);
