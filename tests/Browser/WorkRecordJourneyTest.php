<?php

use App\Actions\AddWorkRecord;
use App\Actions\CorrectWorkRecord;
use App\Actions\StartWork;
use App\Actions\SubmitWorkReport;
use App\Actions\WorkRecordValues;
use App\Enums\ContractPartyType;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\WorkRecord;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Database\Seeders\DevelopmentClientSeeder;
use Database\Seeders\DevelopmentEngineerSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BottomTabs;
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
// その後は、記録から稼働報告の提出、提出した月の記録を直す入口が無いことまで（ExecPlan 016 U4。同「5.4」「6.1」。規則の細かい場合分けは
// tests/Feature の稼働報告と月末見込みのテスト）。
// 最後の3つは、時間の重なりの拒否から提出まで、前から残る重なりの一覧、直す画面の再読み込み（ExecPlan 021 U3。同「3.7」「5.4」。規則の細かい
// 場合分けは WorkRecordOverlapTest）。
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
    $isAtBottom = BottomTabs::IS_AT_BOTTOM;
    $quoted = json_encode($label, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $page->assertScript(<<<JS
        (() => {
            const actions = [...document.querySelectorAll('main .btn')].filter((element) => element.textContent.trim() === {$quoted});
            const action = actions[0]?.getBoundingClientRect();
            const tabs = document.querySelector('.dock').getBoundingClientRect();

            return actions.length === 1 && scrollY === 0 && action.height > 0 && action.top >= 0
                && {$isAtBottom}(tabs) && action.bottom <= tabs.top;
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
 * 固定した今日と同じ月の $day 日の表記（例: 1月14日（木））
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

/** 契約ごとの今月の時間の文（ホーム。累計と月末見込み、提出した後は合計）。並び順 */
const WORK_REPORT_JOURNEY_MONTH_TIMES = '[...document.querySelectorAll("main p")].map((p) => p.textContent.trim())'
    .'.filter((text) => /^(\\d+年\\d+月の(累計|合計)|月末見込み) /.test(text))';

/**
 * 来年以降で最初の、うるう年でない年の2月15日（日本時間）の9時0分に固定する。28日ある2月は、どの年も平日が20日で、7日までに5日、
 * 14日までに10日あるので、月末見込みの期待値が年で変わらない。今より後の日にする理由は startWorkRecordJourneyDay() と同じ
 */
function startWorkReportJourneyDay(): void
{
    $nextYear = CarbonImmutable::now('Asia/Tokyo')->startOfYear()->addYear();
    travelTo(CarbonImmutable::create($nextYear->isLeapYear() ? $nextYear->year + 1 : $nextYear->year, 2, 15, 9, 0, 0, 'Asia/Tokyo'));
}

test('[016 U4] 開発用のエンジニアが狭い画面で、手動入力した月の稼働報告を契約から開いて提出すると、ホームの累計と見込み・報告の合計が記録と合い、提出した月の記録を直す入口が無くなる', function (bool $dark) {
    startWorkReportJourneyDay();
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class, DevelopmentClientSeeder::class]);
    $project = DevelopmentClientSeeder::PROJECT_TITLE;
    $contract = Contract::query()->where('contract_party_type', ContractPartyType::AgentEngineer)->whereDate('start_date', CarbonImmutable::today()->startOfMonth())->sole();
    $year = CarbonImmutable::today()->year;
    $period = "{$year}年2月1日〜{$year}年10月31日";
    [$day7, $day14, $day15] = [workRecordJourneyDay(7), workRecordJourneyDay(14), workRecordJourneyDay(15)];
    $dayTerms = '[...document.querySelectorAll("main dt")].map((dt) => dt.textContent.trim()).filter((term) => /^\\d+月\\d+日（.）$/.test(term))';
    $reportPath = "/engineer/contracts/{$contract->id}/work-reports/{$year}-02";
    $reportHeading = "{$year}年2月の稼働報告";
    $fixedReason = "この契約の{$year}年2月の稼働報告は提出済みなので、差し戻されるまで、この月の記録は足すことも変えることもできません。";
    // 7日に4時間の記録がある
    app(AddWorkRecord::class)->handle(Engineer::query()->sole(), $contract->id, CarbonImmutable::today()->setDay(7), '09:00', '13:00', CarbonImmutable::now());

    $page = loginOnWorkRecordJourney($dark);
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', [$project, 'まだ記録がありません']);
    // 4時間 × 平日20日 ÷ 7日までの平日5日
    $page->assertScript(WORK_REPORT_JOURNEY_MONTH_TIMES, ["{$year}年2月の累計 4時間0分", '月末見込み 16時間0分']);

    BrowserActions::press($page, 'nav:visible :text-is("稼働")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records', '稼働', [$project, $period, '4時間0分', '9:00〜13:00、合計 4時間0分']);
    BrowserActions::press($page, 'main a:text-is("手動入力")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records/create', '手動入力');
    BrowserActions::enter($page, ['work_date' => "{$year}-02-14", 'start_time' => '09:00', 'end_time' => '12:30'], ['contract_id' => (string) $contract->id]);
    BrowserActions::press($page, 'main button:text-is("記録を足す")');
    $days = ['9:00〜13:00、合計 4時間0分', '9:00〜12:30、合計 3時間30分'];
    assertWorkRecordJourneyScreen($page, '/engineer/work-records', '稼働', [$project, $period, '7時間30分', ...$days], notice: "稼働記録を足しました（{$day14} 9:00〜12:30）");

    BrowserActions::press($page, 'nav:visible :text-is("ホーム")');
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', [$project, 'まだ記録がありません']);
    // 7時間30分 × 平日20日 ÷ 14日までの平日10日
    $page->assertScript(WORK_REPORT_JOURNEY_MONTH_TIMES, ["{$year}年2月の累計 7時間30分", '月末見込み 15時間0分'])
        ->assertVisible('main button:text-is("作業開始")');

    BrowserActions::press($page, 'nav:visible :text-is("契約")');
    assertWorkRecordJourneyScreen($page, '/engineer/contracts', '契約');
    BrowserActions::press($page, "main a:text-is(\"{$period}\")");
    assertWorkRecordJourneyScreen($page, "/engineer/contracts/{$contract->id}", "{$project}の契約", [
        // 契約の条件（当事者の組み合わせ・期間・単価・精算幅・支払いサイト・次回更新日・続きを始められる日）と、案件の項目
        ContractPartyType::AgentEngineer->label(), $period, '650,000円', '140〜180時間', '30日（月末締め）', "{$year}年11月1日", "{$year}年11月1日",
        $project, '販売管理システムを、Laravel で作り直す。要件定義の後の設計から担当する。', 'PHP、Laravel、MySQL', '東京都千代田区（週2日の出社）', '100%',
    ]);
    $page->assertScript('[...document.querySelectorAll("main tbody tr")].map((tr) => [...tr.cells].map((cell) => cell.textContent.trim()))', [["{$year}年2月", '下書き', '7時間30分']]);

    BrowserActions::press($page, "main a:text-is(\"{$year}年2月\")");
    assertWorkRecordJourneyScreen($page, $reportPath, $reportHeading, [$project, '下書き', '7時間30分', ...$days]);
    $page->assertScript($dayTerms, [$day7, $day14]);
    assertMainActionOnWorkRecordJourney($page, '提出する');

    advanceWorkRecordJourneyTo('09:30:00');
    BrowserActions::press($page, 'main button:text-is("提出する")');
    assertWorkRecordJourneyScreen($page, $reportPath, $reportHeading, [$project, '提出済み', '7時間30分', "{$year}年{$day15} 9:30", ...$days], notice: "{$year}年2月の稼働報告を提出しました");
    $page->assertSee($fixedReason)
        ->assertMissing('main button:text-is("提出する")');

    // 「稼働」では、記録は見られるが、一覧にも記録の画面にも直す入口が無い
    BrowserActions::press($page, 'nav:visible :text-is("稼働")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records', '稼働', [$project, $period, '7時間30分', ...$days]);
    $page->assertSee($fixedReason)
        ->assertScript('document.querySelectorAll("main a[href$=\'/edit\'], main a[href$=\'/close\']").length', 0);
    $record = $contract->workRecords()->whereDate('work_date', "{$year}-02-14")->sole();
    BrowserActions::press($page, 'main a:text-is("9:00〜12:30")');
    assertWorkRecordJourneyScreen($page, "/engineer/work-records/{$record->id}", '稼働記録', ["{$year}年{$day14}", '9:00', '12:30', $project, $period]);
    $page->assertSee($fixedReason)
        ->assertScript('document.querySelectorAll("main .btn, main form, main a[href$=\'/edit\'], main a[href$=\'/close\']").length', 0);

    BrowserActions::press($page, 'nav:visible :text-is("ホーム")');
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', [$project, 'まだ記録がありません']);
    $page->assertScript(WORK_REPORT_JOURNEY_MONTH_TIMES, ["{$year}年2月の合計 7時間30分"])
        ->assertSee($fixedReason)
        ->assertMissing('main button:text-is("作業開始")');
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

/**
 * 開発用のデータの、固定した今日の月に始まるエンジニアの契約
 */
function seedWorkRecordJourneyContract(): Contract
{
    startWorkReportJourneyDay();
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class, DevelopmentClientSeeder::class]);

    return Contract::query()->where('contract_party_type', ContractPartyType::AgentEngineer)->whereDate('start_date', CarbonImmutable::today()->startOfMonth())->sole();
}

/** 画面の入力欄の値（日付・作業開始・作業終了。並び順） */
const WORK_RECORD_JOURNEY_INPUTS = '[...document.querySelectorAll("main input:not([type=hidden])")].map((input) => input.value)';

test('[021 U3-4] 開発用のエンジニアが狭い画面で、同じ契約に重なる区間を足そうとして拒否の文を見て、時刻を直して足し、記録を直して、稼働報告を提出する', function (bool $dark) {
    $contract = seedWorkRecordJourneyContract();
    $project = DevelopmentClientSeeder::PROJECT_TITLE;
    $year = CarbonImmutable::today()->year;
    $period = "{$year}年2月1日〜{$year}年10月31日";
    $contractName = "{$period} {$project}（".DevelopmentClientSeeder::CLIENT_NAME.'）';
    [$day14, $day15] = [workRecordJourneyDay(14), workRecordJourneyDay(15)];

    $page = loginOnWorkRecordJourney($dark);
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', [$project, 'まだ記録がありません']);
    BrowserActions::press($page, 'nav:visible :text-is("稼働")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records', '稼働');
    BrowserActions::press($page, 'main a:text-is("手動入力")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records/create', '手動入力');
    BrowserActions::enter($page, ['work_date' => "{$year}-02-14", 'start_time' => '09:00', 'end_time' => '12:00'], ['contract_id' => (string) $contract->id]);
    BrowserActions::press($page, 'main button:text-is("記録を足す")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records', '稼働', [$project, $period, '3時間0分', '9:00〜12:00、合計 3時間0分'], notice: "稼働記録を足しました（{$day14} 9:00〜12:00）");

    // 重なる区間は拒否され、入れた値が残る。誤りの文が出ても、ボタンは送らずに押せる
    BrowserActions::press($page, 'main a:text-is("手動入力")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records/create', '手動入力');
    BrowserActions::enter($page, ['work_date' => "{$year}-02-14", 'start_time' => '11:00', 'end_time' => '13:00'], ['contract_id' => (string) $contract->id]);
    BrowserActions::press($page, 'main button:text-is("記録を足す")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records/create', '手動入力', error: "同じ契約の{$day14} 9:00〜12:00 の稼働記録と時間が重なります。日付と時刻を確かめてください。");
    $page->assertScript(WORK_RECORD_JOURNEY_INPUTS, ["{$year}-02-14", '11:00', '13:00']);
    assertMainActionOnWorkRecordJourney($page, '記録を足す');

    BrowserActions::enter($page, ['start_time' => '12:00']);
    BrowserActions::press($page, 'main button:text-is("記録を足す")');
    assertWorkRecordJourneyScreen($page, '/engineer/work-records', '稼働', [$project, $period, '4時間0分', '9:00〜12:00、12:00〜13:00、合計 4時間0分'], notice: "稼働記録を足しました（{$day14} 12:00〜13:00）");
    assertMainActionOnWorkRecordJourney($page, '手動入力');

    $record = $contract->workRecords()->where('start_time', '12:00:00')->sole();
    BrowserActions::press($page, 'main a:text-is("12:00〜13:00")');
    assertWorkRecordJourneyScreen($page, "/engineer/work-records/{$record->id}", '稼働記録', ["{$year}年{$day14}", '12:00', '13:00', $project, $period]);
    assertMainActionOnWorkRecordJourney($page, '記録を直す');
    BrowserActions::press($page, 'main a:text-is("記録を直す")');
    assertWorkRecordJourneyScreen($page, "/engineer/work-records/{$record->id}/edit", '記録を直す');
    assertMainActionOnWorkRecordJourney($page, '修正を記録する');
    BrowserActions::enter($page, ['start_time' => '13:00', 'end_time' => '18:00', 'reason' => '入力の誤り']);
    BrowserActions::press($page, 'main button:text-is("修正を記録する")');
    assertWorkRecordJourneyScreen($page, "/engineer/work-records/{$record->id}", '稼働記録', [
        "{$year}年{$day14}", '13:00', '18:00', $project, $period,
        "{$year}年{$day15} 9:00", '開発用のエンジニア',
        "日付 {$year}年{$day14}、契約 {$contractName}、作業開始 12:00、作業終了 13:00",
        "日付 {$year}年{$day14}、契約 {$contractName}、作業開始 13:00、作業終了 18:00",
        '入力の誤り',
    ], notice: '稼働記録を直しました');

    BrowserActions::press($page, 'main a:text-is("稼働へ戻る")');
    $day = '9:00〜12:00、13:00〜18:00、合計 8時間0分';
    assertWorkRecordJourneyScreen($page, '/engineer/work-records', '稼働', [$project, $period, '8時間0分', $day]);
    BrowserActions::press($page, "main a:text-is(\"{$year}年2月の稼働報告\")");
    $reportPath = "/engineer/contracts/{$contract->id}/work-reports/{$year}-02";
    assertWorkRecordJourneyScreen($page, $reportPath, "{$year}年2月の稼働報告", [$project, '下書き', '8時間0分', $day]);
    assertMainActionOnWorkRecordJourney($page, '提出する');
    BrowserActions::press($page, 'main button:text-is("提出する")');
    assertWorkRecordJourneyScreen($page, $reportPath, "{$year}年2月の稼働報告", [$project, '提出済み', '8時間0分', "{$year}年{$day15} 9:00", $day], notice: "{$year}年2月の稼働報告を提出しました");
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[021 U3] 前から重なりの残る月の報告の画面では、狭い画面でも、重なる記録と「記録を直す」が下部のタブに隠れず、そこから直すと提出のボタンが出る', function (bool $dark) {
    $contract = seedWorkRecordJourneyContract();
    $project = DevelopmentClientSeeder::PROJECT_TITLE;
    $year = CarbonImmutable::today()->year;
    $day14 = workRecordJourneyDay(14);
    [, $second] = array_map(fn (array $times): WorkRecord => WorkRecord::factory()->for($contract)->createOne([
        'work_date' => "{$year}-02-14", 'start_time' => $times[0], 'end_time' => $times[1],
    ]), [['09:00:00', '12:00:00'], ['10:00:00', '13:00:00']]);
    $reportPath = "/engineer/contracts/{$contract->id}/work-reports/{$year}-02";

    $page = loginOnWorkRecordJourney($dark);
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', [$project, 'まだ記録がありません']);
    BrowserActions::press($page, 'nav:visible :text-is("稼働")');
    BrowserActions::press($page, "main a:text-is(\"{$year}年2月の稼働報告\")");
    assertWorkRecordJourneyScreen($page, $reportPath, "{$year}年2月の稼働報告", [$project, '下書き', '6時間0分', '9:00〜12:00、10:00〜13:00、合計 6時間0分']);
    $page->assertSee(SubmitWorkReport::OVERLAPPING)
        ->assertMissing('main button:text-is("提出する")')
        // どの記録かの行とリンクが、送らずに見えて押せる（下部のタブにも、ほかの要素にも隠れない）
        ->assertScript(<<<'JS'
            (() => {
                const tabs = document.querySelector('.dock').getBoundingClientRect();

                return scrollY !== 0 || tabs.height === 0 ? 'タブが無いか、送られている' : [...document.querySelectorAll('main a')].filter((a) => a.textContent.trim() === '記録を直す').map((a) => {
                    const [link, row] = [a.getBoundingClientRect(), a.closest('p').getBoundingClientRect()];
                    const hit = document.elementFromPoint(link.x + link.width / 2, link.y + link.height / 2);

                    return [a.closest('p').textContent.trim().replace(/\s+/g, ' '), row.top >= 0 && row.bottom <= tabs.top && a.contains(hit)];
                });
            })()
            JS, [["{$day14} 9:00〜12:00 記録を直す", true], ["{$day14} 10:00〜13:00 記録を直す", true]]);

    BrowserActions::press($page, "main a[href$=\"/engineer/work-records/{$second->id}/edit\"]");
    assertWorkRecordJourneyScreen($page, "/engineer/work-records/{$second->id}/edit", '記録を直す');
    BrowserActions::enter($page, ['start_time' => '12:00', 'reason' => '入力の誤り']);
    BrowserActions::press($page, 'main button:text-is("修正を記録する")');
    $page->assertPathIs("/engineer/work-records/{$second->id}");
    BrowserActions::press($page, 'main a:text-is("稼働へ戻る")');
    BrowserActions::press($page, "main a:text-is(\"{$year}年2月の稼働報告\")");
    assertWorkRecordJourneyScreen($page, $reportPath, "{$year}年2月の稼働報告", [$project, '下書き', '4時間0分', '9:00〜12:00、12:00〜13:00、合計 4時間0分']);
    assertMainActionOnWorkRecordJourney($page, '提出する');
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

// Chromium は、autocomplete="off" が無くても読み込み直しで値を戻さない（戻すのは Firefox）。属性そのものは WorkRecordOverlapTest が見る
test('[021 U3] 直す画面の書きかけの間に別の画面で直され、読み込み直すと、入力欄は今の値になる', function () {
    $contract = seedWorkRecordJourneyContract();
    $date = CarbonImmutable::today()->setDay(14);
    $record = WorkRecord::factory()->for($contract)->createOne(['work_date' => $date->toDateString()]);

    $page = loginOnWorkRecordJourney(dark: false);
    assertWorkRecordJourneyScreen($page, '/engineer', 'ホーム', [DevelopmentClientSeeder::PROJECT_TITLE, 'まだ記録がありません']);
    BrowserActions::press($page, 'nav:visible :text-is("稼働")');
    BrowserActions::press($page, 'main a:text-is("9:00〜12:00")');
    BrowserActions::press($page, 'main a:text-is("記録を直す")');
    assertWorkRecordJourneyScreen($page, "/engineer/work-records/{$record->id}/edit", '記録を直す');
    BrowserActions::enter($page, ['start_time' => '10:00']);

    app(CorrectWorkRecord::class)->handle(Engineer::query()->sole(), $record, CorrectWorkRecord::openedKey($record), new WorkRecordValues($contract->id, $date, '09:30:00', '12:00:00'), '別の画面の修正', CarbonImmutable::now());
    BrowserMemory::forget();
    $page->refresh();

    assertWorkRecordJourneyScreen($page, "/engineer/work-records/{$record->id}/edit", '記録を直す');
    $page->assertScript('performance.getEntriesByType("navigation")[0].type', 'reload')
        ->assertScript(WORK_RECORD_JOURNEY_INPUTS, [$date->toDateString(), '09:30', '12:00']);
});
