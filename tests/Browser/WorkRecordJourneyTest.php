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
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\seed;
use function Pest\Laravel\travelTo;

// 開発用のエンジニアが、本物のブラウザの狭い画面で、作業開始から作業終了までを記録する（ExecPlan 013 U5。
// work-record-and-report-design.md「3.1」〜「3.3」「3.5」）。1つ目は開発用のデータ（稼働中の契約が1件）の本線、2つ目は契約が2件のときの
// 選ぶ画面と、古い画面から押したときの誤りの表示。規則の細かい場合分けは WorkRecordActionsTest と EngineerHomeScreenTest。
// 後の2つは、過去の日の手動入力から編集・修正履歴までと、前の日の作業終了の無い区間を閉じるまで（ExecPlan 015 U4。同「3.5」「3.6」「4」。
// 規則の細かい場合分けは tests/Feature の稼働記録のテスト）。
// 時刻を固定してから開発用のデータを入れる（契約の期間が、固定した今日から決まる）。画面を開く前に BrowserMemory::forget() で前の通信の
// ログイン状態をメモリから捨てる（押すときは BrowserActions::press()）。記録の後もホームのままで見出しが変わらないので、
// 着いたことは通知・誤り・項目の値で待つ

uses(RefreshDatabase::class);

/** 画面に出ている通知・誤り・項目の値（クライアントを除く。区間は「、」でつなぎ、続く空白は1つにする）。並び順 */
const WORK_RECORD_JOURNEY_STATE = '({'
    .'notices: [...document.querySelectorAll("main [role='.Notice::ROLE.']")].map((e) => e.textContent.trim()),'
    .'errors: [...document.querySelectorAll("main [role=alert]")].map((e) => e.textContent.trim()),'
    .'items: [...document.querySelectorAll("main dt")].filter((dt) => dt.textContent.trim() !== "クライアント").map((dt) => {'
    .'const dd = dt.nextElementSibling; const lines = [...dd.querySelectorAll("p")];'
    .'return (lines.length ? lines.map((p) => p.textContent.trim()).join("、") : dd.textContent.trim()).replace(/\\s+/g, " ");'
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
        // 読み込みは CSS の取得に失敗しても終わるので、テーマの色が当たっていることも見る
        ->assertScript('getComputedStyle(document.documentElement).getPropertyValue("--color-base-100").trim() !== ""')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

/**
 * 着いた画面の主な操作（リンクかボタン）が、送らずに押せる（画面の中にあり、下部のタブに隠れない）ことを、座標で確かめる
 */
function assertMainActionOnWorkRecordJourney(PendingAwaitablePage $page, string $label): void
{
    $quoted = json_encode($label, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $page->assertScript(<<<JS
        (() => {
            const actions = [...document.querySelectorAll('main .btn')].filter((element) => element.textContent.trim() === {$quoted});
            const action = actions[0]?.getBoundingClientRect();
            const tabs = document.querySelector('.dock').getBoundingClientRect();

            return actions.length === 1 && scrollY === 0 && action.height > 0 && action.top >= 0
                && tabs.height > 0 && tabs.bottom === innerHeight && action.bottom <= tabs.top;
        })()
        JS);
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
    BrowserActions::enter($page, ['email' => DevelopmentEngineerSeeder::ENGINEER_EMAIL, 'password' => DevelopmentUserSeeder::PASSWORD]);
    BrowserActions::press($page, 'ログイン');

    return $page;
}

test('[U5-1] 開発用のエンジニアが狭い画面でログインし、ホームで作業開始と作業終了を押すと、通知と、区間の開始と終了の時刻と合計が出る', function () {
    startWorkRecordJourneyDay();
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class, DevelopmentClientSeeder::class]);
    $project = DevelopmentClientSeeder::PROJECT_TITLE;

    $page = loginOnWorkRecordJourney(dark: false);
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', [$project, 'まだ記録がありません']);

    BrowserActions::press($page, 'main button:text-is("作業開始")');
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', [$project, '9:00〜作業中', '0時間0分（作業中の区間は含みません）'], notice: '作業開始を記録しました（9:00）');

    advanceWorkRecordJourneyTo('10:30:00');
    BrowserActions::press($page, 'main button:text-is("作業終了")');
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
    BrowserActions::press($page, 'main a:text-is("作業開始")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-start', '作業開始', $none);

    // 選ぶ画面を開いたまま、別の画面（ほかの端末など）で A の作業開始を記録した
    app(StartWork::class)->handle($engineer, $a, CarbonImmutable::now());
    advanceWorkRecordJourneyTo('09:10:00');
    BrowserActions::press($page, workRecordJourneyButton($b, 'work-start'));
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', ['通しの案件A', '9:00〜作業中', $inProgress, '通しの案件B', 'まだ記録がありません'], error: StartWork::OTHER_IN_PROGRESS);

    // 契約が2件でも、主な操作のリンクは送らずに押せる（下部のタブにも隠れない）
    assertMainActionOnWorkRecordJourney($page, '作業終了');
    BrowserActions::press($page, 'main a:text-is("作業終了")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-end', '作業終了', ['通しの案件A', '9:00〜作業中', $inProgress]);
    advanceWorkRecordJourneyTo('10:00:00');
    BrowserActions::press($page, workRecordJourneyButton($a, 'work-end'));
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', ['通しの案件A', '9:00〜10:00', '1時間0分', '通しの案件B', 'まだ記録がありません'], notice: '作業終了を記録しました（10:00）');

    BrowserActions::press($page, 'main a:text-is("作業開始")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-start', '作業開始', ['通しの案件A', '9:00〜10:00', '1時間0分', '通しの案件B', 'まだ記録がありません']);
    BrowserActions::press($page, workRecordJourneyButton($b, 'work-start'));
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', ['通しの案件A', '9:00〜10:00', '1時間0分', '通しの案件B', '10:00〜作業中', $inProgress], notice: '作業開始を記録しました（10:00）');
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

/**
 * 固定した今日の年の1月 $day 日の表記（例: 1月14日（木））
 */
function workRecordJourneyDay(int $day): string
{
    $date = CarbonImmutable::today()->setDay($day);

    return $date->format('n月j日').'（'.['日', '月', '火', '水', '木', '金', '土'][$date->dayOfWeek].'）';
}

test('[015 U4] 開発用のエンジニアが狭い画面で「稼働」から前の日の区間を手動入力し、理由を付けて直すと、一覧の日付と合計が変わり、修正履歴が出る', function (bool $dark) {
    startWorkRecordJourneyDay();
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class, DevelopmentClientSeeder::class]);
    $project = DevelopmentClientSeeder::PROJECT_TITLE;
    $contract = Contract::query()->where('contract_party_type', ContractPartyType::AgentEngineer)->whereDate('start_date', CarbonImmutable::today()->startOfMonth())->sole();
    $year = CarbonImmutable::today()->year;
    $period = "{$year}年1月1日〜{$year}年9月30日";
    $contractName = "{$period} {$project}（".DevelopmentClientSeeder::CLIENT_NAME.'）';
    [$day13, $day14] = [workRecordJourneyDay(13), workRecordJourneyDay(14)];
    $dayTerms = '[...document.querySelectorAll("main hr + dl dt")].map((dt) => dt.textContent.trim())';

    $page = loginOnWorkRecordJourney($dark);
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', [$project, 'まだ記録がありません']);
    BrowserActions::press($page, 'nav:visible :text-is("稼働")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records', '稼働');
    $page->assertSee('この月の稼働記録はありません。');
    assertMainActionOnWorkRecordJourney($page, '手動入力');

    BrowserActions::press($page, 'main a:text-is("手動入力")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records/create', '手動入力');
    assertMainActionOnWorkRecordJourney($page, '記録を足す');
    BrowserActions::enter($page, ['work_date' => "{$year}-01-14", 'start_time' => '09:00', 'end_time' => '12:00'], ['contract_id' => $contractName]);
    // 同じ案件の新旧の契約を見分けられるよう、閉じた選択欄に、選んだ契約の期間が切れずに出る（先頭にあり、欄の幅に収まる）
    $page->assertScript(<<<JS
        (() => {
            const select = document.querySelector('main select[name="contract_id"]');
            const style = getComputedStyle(select);
            const context = document.createElement('canvas').getContext('2d');
            context.font = style.font;

            return style.font !== '' && select.selectedOptions[0].textContent.trim().startsWith('{$period}')
                && context.measureText('{$period}').width <= select.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        })()
        JS);
    BrowserActions::press($page, 'main button:text-is("記録を足す")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records', '稼働', [$project, $period, '3時間0分', '9:00〜12:00、合計 3時間0分'], notice: "稼働記録を足しました（{$day14} 9:00〜12:00）");
    $page->assertScript($dayTerms, [$day14]);
    assertMainActionOnWorkRecordJourney($page, '手動入力');

    $record = $contract->workRecords()->sole();
    BrowserActions::press($page, 'main a:text-is("9:00〜12:00")');
    assertWorkRecordJourneyScreen($page, "/engineer/work-records/{$record->id}", '稼働記録', ["{$year}年{$day14}", '9:00', '12:00', $project, $period]);
    $page->assertSee('修正履歴はありません。');
    assertMainActionOnWorkRecordJourney($page, '記録を直す');

    BrowserActions::press($page, 'main a:text-is("記録を直す")');
    assertWorkRecordJourneyScreen($page, "/engineer/work-records/{$record->id}/edit", '記録を直す');
    assertMainActionOnWorkRecordJourney($page, '修正を記録する');
    advanceWorkRecordJourneyTo('10:30:00');
    BrowserActions::enter($page, ['work_date' => "{$year}-01-13", 'start_time' => '09:30', 'reason' => '入力の誤り']);
    BrowserActions::press($page, 'main button:text-is("修正を記録する")');
    assertWorkRecordJourneyScreen($page, "/engineer/work-records/{$record->id}", '稼働記録', [
        "{$year}年{$day13}", '9:30', '12:00', $project, $period,
        // 修正履歴（修正日時・修正者・修正前・修正後・修正理由）
        "{$year}年".workRecordJourneyDay(15).' 10:30',
        '開発用のエンジニア',
        "日付 {$year}年{$day14}、契約 {$contractName}、作業開始 9:00、作業終了 12:00",
        "日付 {$year}年{$day13}、契約 {$contractName}、作業開始 9:30、作業終了 12:00",
        '入力の誤り',
    ], notice: '稼働記録を直しました');
    assertMainActionOnWorkRecordJourney($page, '記録を直す');

    BrowserActions::press($page, 'main a:text-is("稼働へ戻る")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records', '稼働', [$project, $period, '2時間30分', '9:30〜12:00、合計 2時間30分']);
    $page->assertScript($dayTerms, [$day13]);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[015 U4] 開発用のエンジニアが狭い画面で、前の日の作業終了の無い区間に作業終了だけを入れると、区間が閉じて合計に入る', function () {
    startWorkRecordJourneyDay();
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class, DevelopmentClientSeeder::class]);
    $project = DevelopmentClientSeeder::PROJECT_TITLE;
    $contract = Contract::query()->where('contract_party_type', ContractPartyType::AgentEngineer)->whereDate('start_date', CarbonImmutable::today()->startOfMonth())->sole();
    $year = CarbonImmutable::today()->year;
    $period = "{$year}年1月1日〜{$year}年9月30日";
    $day14 = workRecordJourneyDay(14);
    // 前の日に作業開始を記録し、作業終了を押し忘れた
    $record = app(StartWork::class)->handle(Engineer::query()->sole(), $contract, CarbonImmutable::yesterday()->setTime(9, 0));

    $page = loginOnWorkRecordJourney(dark: false);
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', [$project, 'まだ記録がありません']);
    BrowserActions::press($page, 'nav:visible :text-is("稼働")');
    $none = '0時間0分（作業終了の無い区間は含みません）';
    assertWorkRecordJourneyScreen($page, '/engineer/work-records', '稼働', [$project, $period, $none, "9:00〜（作業終了なし） 作業終了を入れる、合計 {$none}"]);

    BrowserActions::press($page, 'main a:text-is("作業終了を入れる")');
    assertWorkRecordJourneyScreen($page, "/engineer/work-records/{$record->id}/close", '作業終了を入れる', [$project, $day14, '9:00']);
    assertMainActionOnWorkRecordJourney($page, '作業終了を記録する');
    BrowserActions::enter($page, ['end_time' => '17:30']);
    BrowserActions::press($page, 'main button:text-is("作業終了を記録する")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records', '稼働', [$project, $period, '8時間30分', '9:00〜17:30、合計 8時間30分'], notice: "作業終了を記録しました（{$day14} 9:00〜17:30）");
});
