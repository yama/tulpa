<?php

use App\Actions\StartWork;
use App\Enums\ContractPartyType;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Database\Seeders\DevelopmentClientSeeder;
use Database\Seeders\DevelopmentEngineerSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserMemory;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\seed;
use function Pest\Laravel\travelTo;

// 開発用のエンジニアが、本物のブラウザの狭い画面で、作業開始から作業終了までを記録する（ExecPlan 013 U5。
// work-record-and-report-design.md「3.1」〜「3.3」「3.5」）。1つ目は開発用のデータ（稼働中の契約が1件）の本線、2つ目は契約が2件のときの
// 選ぶ画面と、古い画面から押したときの誤りの表示。規則の細かい場合分けは WorkRecordActionsTest と EngineerHomeScreenTest。
// 時刻を固定してから開発用のデータを入れる（契約の期間が、固定した今日から決まる）。画面を開く前に BrowserMemory::forget() で前の通信の
// ログイン状態をメモリから捨てる（押すときは pressOnWorkRecordJourney()）。記録の後もホームのままで見出しが変わらないので、
// 着いたことは通知・誤り・項目の値で待つ

uses(RefreshDatabase::class);

/** 画面に出ている通知・誤り・項目の値（クライアントを除く。区間は「、」でつなぐ）。並び順 */
const WORK_RECORD_JOURNEY_STATE = '({'
    .'notices: [...document.querySelectorAll("main [role='.Notice::ROLE.']")].map((e) => e.textContent.trim()),'
    .'errors: [...document.querySelectorAll("main [role=alert]")].map((e) => e.textContent.trim()),'
    .'items: [...document.querySelectorAll("main dt")].filter((dt) => dt.textContent.trim() !== "クライアント").map((dt) => {'
    .'const dd = dt.nextElementSibling; const lines = [...dd.querySelectorAll("p")];'
    .'return lines.length ? lines.map((p) => p.textContent.trim()).join("、") : dd.textContent.trim();'
    .'})})';

/**
 * 来年の1月15日（日本時間）の9時0分に固定する。年は問わない。今より前の日にすると、ログインのクッキーの期限が過去になり、ブラウザが捨てる
 */
function startWorkRecordJourneyDay(): void
{
    travelTo(CarbonImmutable::create(CarbonImmutable::now('Asia/Tokyo')->year + 1, 1, 15, 9, 0, 0, 'Asia/Tokyo'));
}

/**
 * 固定した日のまま、時刻を $time に進める。1つのテストの中で進めるのは、セッションの期限（120分）より短くする
 */
function advanceWorkRecordJourneyTo(string $time): void
{
    travelTo(CarbonImmutable::today()->setTimeFromTimeString($time));
}

/**
 * 着いた画面を、見出し・パス・通知と誤りと項目の値で確かめ（どれも満たすまで待つ）、横にはみ出さず、JavaScript のエラーが無く、
 * 読みやすいことを見る
 *
 * @param  list<string>  $items  項目の値（案件名、区間、合計の順。合計は区間があるときだけ）
 */
function assertWorkRecordJourneyScreen(PendingAwaitablePage $page, string $path, string $heading, array $items = [], ?string $notice = null, ?string $error = null): void
{
    $page->assertScript(WORK_RECORD_JOURNEY_STATE, [
        'notices' => $notice === null ? [] : [$notice],
        'errors' => $error === null ? [] : [$error],
        'items' => $items,
    ])
        ->assertScript('[...document.querySelectorAll("h1")].map((h1) => h1.textContent.trim()).join()', $heading)
        ->assertPathIs($path)
        // CSS の読み込みの前に検査すると、色の付いていない画面を見てコントラストとはみ出しの検査が空振りする
        ->assertScript('document.readyState', 'complete')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

/**
 * リンクかボタンを押す。先に前の通信のログイン状態をメモリから捨てる。押す前に、見えていることを確かめる
 * （Pest の click は、当たる要素が無いと失敗せずに待ち続けるので、検査（満たさなければ数秒で落ちる）で先に見る）
 */
function pressOnWorkRecordJourney(PendingAwaitablePage $page, string $target): void
{
    $page->assertVisible($target);
    BrowserMemory::forget();
    $page->click($target);
}

/**
 * 契約の作業開始（work-start）か作業終了（work-end）のボタン
 */
function workRecordJourneyButton(Contract $contract, string $action): string
{
    return "main form[action$=\"/engineer/contracts/{$contract->id}/{$action}\"] button";
}

/**
 * 開発用のエンジニアで、狭い画面からログインする
 */
function loginOnWorkRecordJourney(bool $dark): PendingAwaitablePage
{
    BrowserMemory::forget();
    $page = $dark ? visit('/login')->inDarkMode() : visit('/login')->inLightMode();
    $page->resize(390, 844);
    assertWorkRecordJourneyScreen($page, '/login', config()->string('app.name'));
    $page->fill('email', DevelopmentEngineerSeeder::ENGINEER_EMAIL)
        ->fill('password', DevelopmentUserSeeder::PASSWORD);
    pressOnWorkRecordJourney($page, 'ログイン');

    return $page;
}

test('[U5-1] 開発用のエンジニアが狭い画面でログインし、ホームで作業開始と作業終了を押すと、通知と、区間の開始と終了の時刻と合計が出る', function () {
    startWorkRecordJourneyDay();
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class, DevelopmentClientSeeder::class]);
    $project = DevelopmentClientSeeder::PROJECT_TITLE;

    $page = loginOnWorkRecordJourney(dark: false);
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', [$project, 'まだ記録がありません']);

    pressOnWorkRecordJourney($page, 'main button:text-is("作業開始")');
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', [$project, '9:00〜作業中', '0時間0分（作業中の区間は含みません）'], notice: '作業開始を記録しました（9:00）');

    advanceWorkRecordJourneyTo('10:30:00');
    pressOnWorkRecordJourney($page, 'main button:text-is("作業終了")');
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', [$project, '9:00〜10:30', '1時間30分'], notice: '作業終了を記録しました（10:30）');
    $page->assertVisible('main button:text-is("作業開始")');
});

test('[U5] 契約が2件なら、ホームのリンクから契約を選んで記録し、ホームへ戻る。別の画面で先に記録した後に古い画面のボタンを押すと、誤りの文が出る', function (bool $dark) {
    startWorkRecordJourneyDay();
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class]);
    $engineer = Engineer::query()->sole();
    [$a, $b] = array_map(fn (string $title): Contract => Contract::factory()
        ->for(Project::factory()->for(Client::factory())->state(['title' => $title]))
        ->for($engineer)
        ->createOne([
            'contract_party_type' => ContractPartyType::AgentEngineer,
            'start_date' => CarbonImmutable::today()->startOfMonth()->toDateString(),
            'end_date' => CarbonImmutable::today()->endOfMonth()->toDateString(),
        ]), ['通しの案件A', '通しの案件B']);
    $none = ['通しの案件A', 'まだ記録がありません', '通しの案件B', 'まだ記録がありません'];
    $inProgress = '0時間0分（作業中の区間は含みません）';

    $page = loginOnWorkRecordJourney($dark);
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', $none);
    pressOnWorkRecordJourney($page, 'main a:text-is("作業開始")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-start', '作業開始', $none);

    // 選ぶ画面を開いたまま、別の画面（ほかの端末など）で A の作業開始を記録した
    app(StartWork::class)->handle($engineer, $a, CarbonImmutable::now());
    advanceWorkRecordJourneyTo('09:10:00');
    pressOnWorkRecordJourney($page, workRecordJourneyButton($b, 'work-start'));
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', ['通しの案件A', '9:00〜作業中', $inProgress, '通しの案件B', 'まだ記録がありません'], error: StartWork::OTHER_IN_PROGRESS);

    // 契約が2件でも、主な操作のリンクは送らずに押せる（下部のタブにも隠れない）
    $page->assertScript('(() => { const link = [...document.querySelectorAll("main a")].find((a) => a.textContent.trim() === "作業終了").getBoundingClientRect(); return link.top >= 0 && link.bottom <= document.querySelector(".dock").getBoundingClientRect().top; })()');
    pressOnWorkRecordJourney($page, 'main a:text-is("作業終了")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-end', '作業終了', ['通しの案件A', '9:00〜作業中', $inProgress]);
    advanceWorkRecordJourneyTo('10:00:00');
    pressOnWorkRecordJourney($page, workRecordJourneyButton($a, 'work-end'));
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', ['通しの案件A', '9:00〜10:00', '1時間0分', '通しの案件B', 'まだ記録がありません'], notice: '作業終了を記録しました（10:00）');

    pressOnWorkRecordJourney($page, 'main a:text-is("作業開始")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-start', '作業開始', ['通しの案件A', '9:00〜10:00', '1時間0分', '通しの案件B', 'まだ記録がありません']);
    pressOnWorkRecordJourney($page, workRecordJourneyButton($b, 'work-start'));
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', ['通しの案件A', '9:00〜10:00', '1時間0分', '通しの案件B', '10:00〜作業中', $inProgress], notice: '作業開始を記録しました（10:00）');
})->with(['明るい表示' => [false], '暗い表示' => [true]]);
