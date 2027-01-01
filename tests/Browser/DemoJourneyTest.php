<?php

use App\Http\Controllers\Owner\DemoController;
use App\Models\Client;
use App\Models\EngineerLead;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportFile;
use App\Services\Demo\DemoSample;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BottomTabs;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserClock;
use Tests\Support\BrowserMemory;
use Tests\Support\DemoData;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

// オーナーがデモを始め、3人が別々のブラウザでそれぞれの操作をし、オーナーがリセットするまでを、狭い画面で通す（ExecPlan 040 U5。
// access-control-and-roles.md「6.21」）。始める・リセットする画面だけの確かめは DemoTest、規則の細かい場合分けは tests/Feature/Demo*Test.php

uses(RefreshDatabase::class);

beforeEach(function () {
    BrowserClock::freeze(DemoData::NOW);
    Storage::fake(WorkReportFile::DISK);
});

/**
 * 帯がページのいちばん上に幅いっぱいにあり、上と下のどちらまで送っても、ヘッダー・本文・下部のタブのどれとも重ならないか。
 * 下部のタブが見えていれば、下まで送ったときに画面の下端に付くことも見る
 */
const DEMO_JOURNEY_BANNER_FITS = '(() => {'
    .'const box = (element) => element.getBoundingClientRect();'
    .'const banner = document.querySelector("aside[aria-label=\"デモ中のお知らせ\"]");'
    .'const others = [...document.querySelectorAll("header, main, .dock")].filter((element) => box(element).height > 0);'
    .'const apart = () => others.every((element) => box(element).top >= box(banner).bottom);'
    .'scrollTo(0, document.documentElement.scrollHeight);'
    .'const tabs = others.filter((element) => element.matches(".dock"));'
    .'const atBottom = apart() && tabs.every((element) => '.BottomTabs::IS_AT_BOTTOM.'(box(element)));'
    .'scrollTo(0, 0);'
    .'const { top, left, width, height } = box(banner);'
    .'return others.length > 0 && atBottom && apart() && top === 0 && left === 0 && width === document.documentElement.clientWidth && height > 0;'
    .'})()';

/**
 * 着いた画面を、見出しとパス（どちらも満たすまで待つ）で確かめ、帯・はみ出し・JavaScript のエラー・読みやすさを見る
 *
 * @param  string|null  $path  null なら見ない（再設定リンクの画面。失敗の文に、リンクの元の値を出さない）
 */
function assertDemoJourneyScreen(PendingAwaitablePage $page, ?string $path, string $heading, bool $hasBanner = true): void
{
    $page->assertScript('[...document.querySelectorAll("h1")].map((h1) => h1.textContent.trim()).join()', $heading);
    if ($path !== null) {
        $page->assertPathIs($path);
    }
    // CSS の読み込みの前や、取得に失敗した画面を見て、コントラストとはみ出しの検査が空振りしないようにする
    $page->assertScript('document.readyState', 'complete')
        ->assertScript('getComputedStyle(document.documentElement).getPropertyValue("--color-base-100").trim() !== ""')
        ->assertScript('[innerWidth, document.documentElement.scrollWidth <= innerWidth]', [375, true])
        ->assertScript('document.querySelectorAll("aside").length', $hasBanner ? 1 : 0);
    if ($hasBanner) {
        $page->assertScript(DEMO_JOURNEY_BANNER_FITS);
    }
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

/**
 * 新しいブラウザ（クッキーを、ほかと共有しない）の、幅 375px の画面で開く
 */
function openDemoJourney(string $path, bool $dark): PendingAwaitablePage
{
    BrowserMemory::forget();
    $page = $dark ? visit($path)->inDarkMode() : visit($path)->inLightMode();
    $page->resize(375, 800);

    return $page;
}

/**
 * 画面から文字を読む
 */
function readDemoJourney(PendingAwaitablePage $page, string $script): string
{
    $text = $page->script($script);

    return is_string($text) ? $text : throw new RuntimeException('画面の文字を読めない');
}

/**
 * オーナーが、一覧からその人の再設定リンクを出し、一覧へ戻る。リンクのパスを返す
 */
function issueLinkOnDemoJourney(PendingAwaitablePage $owner, User $user): string
{
    BrowserActions::press($owner, "main button[aria-label=\"再設定リンクを出す（{$user->name}）\"]");
    assertDemoJourneyScreen($owner, "/owner/password-resets/{$user->id}", '再設定リンクを出しました');
    $path = parse_url(readDemoJourney($owner, 'document.querySelector("main [x-ref=text]").textContent.trim()'), PHP_URL_PATH);
    BrowserActions::press($owner, 'main a:text-is("パスワードの再設定の一覧へ戻る")');
    assertDemoJourneyScreen($owner, '/owner/password-resets', 'パスワードの再設定');

    return is_string($path) ? $path : throw new RuntimeException('再設定リンクを読めない');
}

/**
 * 渡されたリンクを新しいブラウザで開き、パスワードを決め、ログインする。入口の画面で終わる
 */
function enterDemoJourney(string $link, User $user, bool $dark, string $home, string $heading): PendingAwaitablePage
{
    $page = openDemoJourney($link, $dark);
    // DB を読まない画面なので、帯は出ない
    assertDemoJourneyScreen($page, null, 'パスワードの再設定', hasBanner: false);
    $password = "demo-journey-{$user->id}";
    BrowserActions::enter($page, ['email' => $user->email, 'password' => $password, 'password_confirmation' => $password]);
    BrowserActions::press($page, 'main button:text-is("パスワードを決め直す")');
    assertDemoJourneyScreen($page, '/login', config()->string('app.name'));
    BrowserActions::enter($page, ['email' => $user->email, 'password' => $password]);
    BrowserActions::press($page, 'main button:text-is("ログイン")');
    assertDemoJourneyScreen($page, $home, $heading);

    return $page;
}

test('[U5-3] オーナーがデモを始めて3人のリンクを出し、3人が別々のブラウザでログインして操作し、リセットすると、3人ともログイン画面へ戻る', function (bool $dark) {
    DemoData::owner();
    $owner = openDemoJourney('/login', $dark);
    BrowserActions::enter($owner, ['email' => 'owner@tulpa.test', 'password' => 'password']);
    BrowserActions::press($owner, 'main button:text-is("ログイン")');
    assertDemoJourneyScreen($owner, '/agent', 'ダッシュボード', hasBanner: false);
    BrowserActions::press($owner, 'main button:text-is("デモを始める")');
    assertDemoJourneyScreen($owner, '/owner/demo', 'デモ');
    $owner->assertSee(DemoController::STARTED);

    $user = fn (string $kind): User => User::query()->where('email', DemoSample::email($kind, 1))->sole();
    [$engineerUser, $contactUser, $agentUser] = [$user('engineer'), $user('client'), $user('agent')];
    BrowserActions::press($owner, 'main a:text-is("再設定リンクを出す一覧を開く")');
    assertDemoJourneyScreen($owner, '/owner/password-resets', 'パスワードの再設定');
    $links = array_map(fn (User $person): string => issueLinkOnDemoJourney($owner, $person), [$engineerUser, $contactUser, $agentUser]);

    // 3人とも、ログインしたまま次へ進む
    $engineer = enterDemoJourney($links[0], $engineerUser, $dark, '/engineer', 'ホーム');
    $contact = enterDemoJourney($links[1], $contactUser, $dark, '/client', '稼働報告');
    $agent = enterDemoJourney($links[2], $agentUser, $dark, '/agent', 'ダッシュボード');

    // エンジニアが、契約を選んで作業開始を押す
    $open = WorkRecord::query()->whereNull('end_time')->count();
    BrowserActions::press($engineer, 'main a:text-is("作業開始")');
    assertDemoJourneyScreen($engineer, '/engineer/work-start', '作業開始');
    BrowserActions::press($engineer, 'main form >> nth=0 >> button:text-is("作業開始")');
    assertDemoJourneyScreen($engineer, '/engineer', 'ホーム');
    $engineer->assertSee('作業開始を記録しました（10:00）');
    expect(WorkRecord::query()->whereNull('end_time')->count())->toBe($open + 1);

    // クライアント担当者が、確認待ちの1件を確認する
    $waiting = (int) readDemoJourney($contact, 'String(document.querySelector("main tbody").rows.length)');
    $report = basename(readDemoJourney($contact, 'document.querySelector("main tbody a").pathname'));
    BrowserActions::press($contact, 'main tbody a >> nth=0');
    $heading = WorkReport::query()->findOrFail($report)->target_month->format('Y年n月').'の稼働報告';
    assertDemoJourneyScreen($contact, "/client/work-reports/{$report}", $heading);
    BrowserActions::press($contact, 'main button:text-is("確認する")');
    $contact->assertSee('確認済み')->assertScript('[...document.querySelectorAll("main button")].filter((button) => button.textContent.trim() === "確認する").length', 0);
    BrowserActions::press($contact, 'main a:text-is("稼働報告の一覧へ戻る")');
    assertDemoJourneyScreen($contact, '/client', '稼働報告');
    $contact->assertScript('document.querySelector("main tbody").rows.length', $waiting - 1);

    // エージェントが、担当の見込みエンジニアの初回連絡を記録する
    $lead = EngineerLead::query()->where('assigned_agent_id', $agentUser->id)->whereNull('first_contacted_at')->orderBy('id')->firstOrFail();
    BrowserActions::press($agent, "main a:text-is(\"{$lead->name}\")");
    assertDemoJourneyScreen($agent, "/agent/engineer-leads/{$lead->id}", $lead->name);
    BrowserActions::press($agent, 'main a:text-is("初回連絡を記録する")');
    assertDemoJourneyScreen($agent, "/agent/engineer-leads/{$lead->id}/first-contact", '初回連絡の記録');
    BrowserActions::enter($agent, ['contacted_at' => '2027-03-10T09:30'], ['method' => 'メール']);
    BrowserActions::press($agent, 'main button:text-is("保存する")');
    assertDemoJourneyScreen($agent, "/agent/engineer-leads/{$lead->id}", $lead->name);
    $agent->assertSee('初回連絡を記録しました。');

    // オーナーが、帯から戻ってリセットする。3人の操作の分だけ件数が変わっていても、今の件数を見て消せる
    BrowserActions::press($owner, 'aside a:text-is("デモの画面を開く")');
    assertDemoJourneyScreen($owner, '/owner/demo', 'デモ');
    $owner->check('confirmed');
    BrowserActions::press($owner, 'main button:text-is("デモをリセットする")');
    assertDemoJourneyScreen($owner, '/agent', 'ダッシュボード', hasBanner: false);
    $owner->assertSee(DemoController::RESET);
    expect(Client::query()->count())->toBe(0)->and(User::query()->pluck('email')->all())->toBe(['owner@tulpa.test']);

    // 3人とも、開いたままの画面で次に押すと、ログイン画面へ戻る
    foreach ([[$engineer, 'nav:visible :text-is("ホーム")'], [$contact, 'main tbody a >> nth=0'], [$agent, 'nav:visible :text-is("ダッシュボード")']] as [$page, $next]) {
        BrowserActions::press($page, $next);
        assertDemoJourneyScreen($page, '/login', config()->string('app.name'), hasBanner: false);
    }
})->with(['明るい表示' => [false], '暗い表示' => [true]]);
