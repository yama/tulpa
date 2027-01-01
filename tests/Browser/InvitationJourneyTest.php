<?php

use App\Models\Engineer;
use App\Models\Invitation;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Pest\Browser\Playwright\Page;
use Tests\Support\BottomTabs;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\seed;

// エージェントが、本物のブラウザの狭い画面で登録リンクを作り、招待された本人が、同じ幅の画面でリンクを開いて登録し、ログインする
// （ExecPlan 023 U4。access-control-and-roles.md「6.7」）。規則の細かい場合分けは EngineerInvitationTest・InvitationRegistrationTest

uses(RefreshDatabase::class);

/** 画面に出ている登録リンク */
const INVITATION_JOURNEY_LINK = 'document.querySelector("main [x-ref=text]").textContent.trim()';

/** 登録リンクが枠からも画面からもはみ出さず、下部のタブに隠れずに全体が見えるか */
const INVITATION_JOURNEY_LINK_FITS = <<<'JS'
    (() => {
        scrollTo(0, 0);
        const link = document.querySelector('main [x-ref=text]');
        const box = link.getBoundingClientRect();

        return link.scrollWidth <= link.clientWidth && box.left >= 0 && box.right <= innerWidth
            && box.top >= 0 && box.bottom <= document.querySelector('.dock').getBoundingClientRect().top;
    })()
    JS;

/** 項目の値と登録リンクが、どれも自分の枠（カード）からはみ出していないか。送る領域にして隠した分も、はみ出しに数える */
const INVITATION_JOURNEY_VALUES_FIT = <<<'JS'
    [...document.querySelectorAll('main dd, main [x-ref=text]')].every((value) => value.scrollWidth <= value.clientWidth
        && value.getBoundingClientRect().right <= value.closest('.card').getBoundingClientRect().right)
    JS;

/** 「リンクを写す」の結果の文 */
const INVITATION_JOURNEY_COPY_RESULT = 'document.querySelector("main [x-ref=text]").parentElement.querySelector("[x-text=message]").textContent';

/**
 * 着いた画面を、見出しとパスで確かめ（どちらも満たすまで待つ）、横にはみ出さず、JavaScript のエラーが無く、読みやすいことを見る
 */
function assertInvitationJourneyScreen(PendingAwaitablePage $page, string $path, string $heading): void
{
    $page->assertScript('[...document.querySelectorAll("h1")].map((h1) => h1.textContent.trim()).join()', $heading)
        ->assertPathIs($path)
        // CSS の読み込みの前や、取得に失敗した画面を見て、コントラストとはみ出しの検査が空振りしないようにする
        ->assertScript('document.readyState', 'complete')
        ->assertScript('getComputedStyle(document.documentElement).getPropertyValue("--color-base-100").trim() !== ""')
        ->assertScript('[innerWidth, document.documentElement.scrollWidth <= innerWidth]', [390, true])
        // Readability は、送る領域の送りを外すので、その前に見る
        ->assertScript(INVITATION_JOURNEY_VALUES_FIT);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

/**
 * 押す先（リンクかボタン）が1つだけあり、下部のタブにも、ほかの要素にも隠れずに押せることを、座標で確かめる。
 * $tabs は下部のタブのある画面（ログイン後）か。$scrolls は、入力欄が縦に長く、送った先にボタンがある画面。送り切ったところで見る
 */
function assertMainActionOnInvitationJourney(PendingAwaitablePage $page, string $label, bool $tabs = true, bool $scrolls = false): void
{
    $quoted = json_encode($label, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $scrollTo = $scrolls ? 'document.documentElement.scrollHeight' : '0';
    $isAtBottom = BottomTabs::IS_AT_BOTTOM;
    $page->assertScript(<<<JS
        (() => {
            scrollTo(0, {$scrollTo});
            const actions = [...document.querySelectorAll('main :is(a, button)')].filter((element) => element.textContent.trim() === {$quoted});
            const action = actions[0]?.getBoundingClientRect();
            const tabs = document.querySelector('.dock')?.getBoundingClientRect();

            return actions.length === 1 && action.height > 0 && action.top >= 0
                && action.bottom <= (tabs?.top ?? innerHeight)
                && actions[0].contains(document.elementFromPoint(action.left + action.width / 2, action.top + action.height / 2))
                && (tabs ? {$isAtBottom}(tabs) : 'none');
        })()
        JS, $tabs ? true : 'none');
}

/**
 * エージェントが狭い画面でログインし、下部のタブから「エンジニア」を開いて、招待を送る。登録リンクを出した画面で終わる。
 * $permissions はブラウザに許す操作。$initScript は、どの画面でも、画面のスクリプトより前に実行する
 *
 * @param  list<string>  $permissions
 */
function issueOnInvitationJourney(string $name, string $email, bool $dark = false, array $permissions = [], ?string $initScript = null): PendingAwaitablePage
{
    seed(DevelopmentUserSeeder::class);
    BrowserMemory::forget();
    $login = visit('/login', ['permissions' => $permissions]);
    $page = $dark ? $login->inDarkMode() : $login->inLightMode();
    if ($initScript !== null) {
        // PendingAwaitablePage は、開いた画面のメソッドを __call で渡す。page() は型の宣言に無いので、直に呼んで型を確かめる
        $opened = $page->__call('page', []);
        assert($opened instanceof Page);
        $opened->context()->addInitScript($initScript);
    }
    $page->resize(390, 844);
    assertInvitationJourneyScreen($page, '/login', 'Tulpa');
    assertMainActionOnInvitationJourney($page, 'ログイン', tabs: false);
    BrowserActions::enter($page, ['email' => 'agent@tulpa.test', 'password' => DevelopmentUserSeeder::PASSWORD]);
    BrowserActions::press($page, 'main button:text-is("ログイン")');
    assertInvitationJourneyScreen($page, '/agent', 'ダッシュボード');
    BrowserActions::press($page, 'nav:visible :text-is("エンジニア")');
    assertInvitationJourneyScreen($page, '/agent/engineers', 'エンジニア');
    assertMainActionOnInvitationJourney($page, 'エンジニアを招待する');

    BrowserActions::press($page, 'main a:text-is("エンジニアを招待する")');
    assertInvitationJourneyScreen($page, '/agent/engineers/invitations/create', 'エンジニアの招待');
    assertMainActionOnInvitationJourney($page, '登録リンクを作る', scrolls: true);
    BrowserActions::enter($page, ['name' => $name, 'email' => $email]);
    BrowserActions::press($page, 'main button:text-is("登録リンクを作る")');
    assertInvitationJourneyScreen($page, '/agent/engineers/invitations/create', '登録リンクを作りました');

    return $page;
}

test('[023 U4] エージェントが狭い画面で招待して登録リンクを受け取り、ログアウトした後、招待された本人がリンクを開いて登録し、ログインして「プロフィール」を開ける', function (bool $dark) {
    $page = issueOnInvitationJourney('山田 花子', 'hanako@example.com', $dark);
    $page->assertScript(INVITATION_JOURNEY_LINK_FITS);
    assertMainActionOnInvitationJourney($page, 'リンクを写す');
    $link = $page->script(INVITATION_JOURNEY_LINK);
    assert(is_string($link));
    $path = (string) parse_url($link, PHP_URL_PATH);
    expect($path)->toMatch('#^/invitations/[A-Za-z0-9]{40}$#');

    // 画面の最後にあるので、下部のタブに隠れると押せない（クリックは、落ちずに待ち続ける）
    assertMainActionOnInvitationJourney($page, 'エンジニアの一覧へ戻る', scrolls: true);
    BrowserActions::press($page, 'main a:text-is("エンジニアの一覧へ戻る")');
    assertInvitationJourneyScreen($page, '/agent/engineers', 'エンジニア');
    $page->assertSee('招待中')->assertSee('hanako@example.com');
    assertMainActionOnInvitationJourney($page, '再発行する', scrolls: true);
    BrowserActions::press($page, 'ログアウト');
    assertInvitationJourneyScreen($page, '/login', 'Tulpa');

    // ここから、招待された本人。画面に出ていたリンクをそのまま開く
    BrowserMemory::forget();
    $page->navigate($link);
    assertInvitationJourneyScreen($page, $path, 'Tulpaへの登録');
    $page->assertValue('[name="name"]', '山田 花子')
        ->assertScript('document.querySelector("main input[readonly]").value', 'hanako@example.com');
    assertMainActionOnInvitationJourney($page, '登録する', tabs: false, scrolls: true);
    $password = 'himitsu-no-aikotoba';
    BrowserActions::enter($page, ['password' => $password, 'password_confirmation' => $password]);
    BrowserActions::press($page, 'main button:text-is("登録する")');
    assertInvitationJourneyScreen($page, '/login', 'Tulpa');
    $page->assertSee('登録が済みました。');

    // 使ったリンクをもう一度開いても、行き止まりにならず、ログイン画面へ行ける
    BrowserMemory::forget();
    $page->navigate($link);
    assertInvitationJourneyScreen($page, $path, 'この登録リンクは使えません');
    BrowserActions::press($page, 'main a:text-is("ログイン画面を開く")');
    assertInvitationJourneyScreen($page, '/login', 'Tulpa');
    assertMainActionOnInvitationJourney($page, 'ログイン', tabs: false);

    BrowserActions::enter($page, ['email' => 'hanako@example.com', 'password' => $password]);
    BrowserActions::press($page, 'main button:text-is("ログイン")');
    assertInvitationJourneyScreen($page, '/engineer', 'ホーム');
    BrowserActions::press($page, 'nav:visible :text-is("プロフィール")');
    assertInvitationJourneyScreen($page, '/engineer/profile', 'プロフィール');
    $page->assertSee('山田 花子')->assertSee('スキルシートはまだ登録されていません。');
    assertMainActionOnInvitationJourney($page, 'スキルシートを登録する');

    expect(Engineer::query()->sole()->user?->email)->toBe('hanako@example.com')
        ->and(Invitation::query()->count())->toBe(0);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[023 U4] 空白の無い長い氏名とメールアドレスで招待しても、登録リンクを出した狭い画面と、招待中の一覧・登録の画面が、横にはみ出さない', function () {
    [$name, $email] = [str_repeat('Abc123', 42), str_repeat('a', 64).'@'.implode('.', array_fill(0, 3, str_repeat('b', 60))).'.test'];
    $page = issueOnInvitationJourney($name, $email);

    $page->assertScript(INVITATION_JOURNEY_LINK_FITS)
        // 値が枠に収まることは assertInvitationJourneyScreen() が見る。ここでは、長い値がそのまま出ていたことを確かめる
        ->assertScript('[...document.querySelectorAll("main dd")].map((dd) => dd.innerText).slice(0, 2)', [$name, $email]);
    assertMainActionOnInvitationJourney($page, 'リンクを写す');
    $link = $page->script(INVITATION_JOURNEY_LINK);
    assert(is_string($link));

    assertMainActionOnInvitationJourney($page, 'エンジニアの一覧へ戻る', scrolls: true);
    BrowserActions::press($page, 'main a:text-is("エンジニアの一覧へ戻る")');
    assertInvitationJourneyScreen($page, '/agent/engineers', 'エンジニア');
    $page->assertSee($email);
    BrowserActions::press($page, 'ログアウト');
    $page->assertPathIs('/login');

    BrowserMemory::forget();
    $page->navigate($link);
    assertInvitationJourneyScreen($page, (string) parse_url($link, PHP_URL_PATH), 'Tulpaへの登録');
});

test('[023 U4] 「リンクを写す」を押すと、登録リンクがそのままクリップボードに入り、写せたことが出る', function () {
    $page = issueOnInvitationJourney('山田 花子', 'hanako@example.com', permissions: ['clipboard-read', 'clipboard-write']);
    $page->assertScript(INVITATION_JOURNEY_COPY_RESULT, '');

    BrowserActions::press($page, 'main button:text-is("リンクを写す")');

    $page->assertScript(INVITATION_JOURNEY_COPY_RESULT, '写しました。')
        ->assertScript('navigator.clipboard.readText().then((copied) => copied === '.INVITATION_JOURNEY_LINK.')');
    assertInvitationJourneyScreen($page, '/agent/engineers/invitations/create', '登録リンクを作りました');
});

// 許可が無いときに実際に断るかは、ブラウザと起動の仕方で変わるので、断られた状態を作る
test('[023 U4] ブラウザに断られて写せなければ、選んで写すことを伝え、登録リンクは画面に残る', function () {
    $page = issueOnInvitationJourney('山田 花子', 'hanako@example.com', initScript: <<<'JS'
        Clipboard.prototype.writeText = () => Promise.reject(new DOMException('Write permission denied.', 'NotAllowedError'));
        JS);

    BrowserActions::press($page, 'main button:text-is("リンクを写す")');

    $page->assertScript(INVITATION_JOURNEY_COPY_RESULT, '写せませんでした。上の文字を選んで写してください。')
        ->assertScript(INVITATION_JOURNEY_LINK_FITS);
    assertInvitationJourneyScreen($page, '/agent/engineers/invitations/create', '登録リンクを作りました');
});

// HTTPS でも localhost でもない開き方では、ブラウザが navigator.clipboard を出さない
test('[023 U4] クリップボードの使えない開き方では、押しても写せないボタンを出さず、登録リンクは1回押すと全体が選ばれる', function () {
    $page = issueOnInvitationJourney('山田 花子', 'hanako@example.com', initScript: 'delete Navigator.prototype.clipboard;');
    $page->assertScript('navigator.clipboard === undefined')
        // Alpine が動いた後に、ボタンが無いことを見る
        ->assertScript('window.Alpine.$data(document.querySelector("main [x-ref=text]")).message', '')
        ->assertScript('[...document.querySelectorAll("main button")].map((button) => button.textContent.trim())', []);

    BrowserActions::press($page, 'main [x-ref=text]');

    $page->assertScript('getSelection().toString().trim() === '.INVITATION_JOURNEY_LINK)
        ->assertScript(INVITATION_JOURNEY_LINK_FITS);
    assertInvitationJourneyScreen($page, '/agent/engineers/invitations/create', '登録リンクを作りました');
});
