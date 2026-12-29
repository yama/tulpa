<?php

use App\Actions\AddWorkRecord;
use App\Actions\SubmitWorkReport;
use App\Enums\ContractPartyType;
use App\Enums\FirstContactMethod;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\WorkReport;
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

// 開発用のエンジニア・クライアント担当者・エージェントが、それぞれ別のブラウザの狭い画面で、稼働報告を提出し、差し戻し、直して再提出し、確認する
// （ExecPlan 017 U5。work-record-and-report-design.md「5.4」「5.5」）。2つ目は、空白の無い長い案件名と差戻しのコメント。
// 規則の細かい場合分けは tests/Feature の稼働報告のテスト。時刻を固定してから開発用のデータを入れる（契約の期間が、固定した今日から決まる）。
// 画面を開く前に BrowserMemory::forget() で前の通信のログイン状態を捨てる

uses(RefreshDatabase::class);

/** 画面に出ている項目の名前と値の組（値の続く空白は1つにする）。並び順 */
const REVIEW_JOURNEY_ITEMS = '[...document.querySelectorAll("main dt")].map((dt) => [dt.textContent.trim(), dt.nextElementSibling.textContent.trim().replace(/\\s+/g, " ")])';

/** 画面に出ている表の行（どの表も続けて並べる） */
const REVIEW_JOURNEY_ROWS = '[...document.querySelectorAll("main tbody tr")].map((tr) => [...tr.cells].map((cell) => cell.textContent.trim()))';

/** 値が、どれも自分の枠（カード）からはみ出していないか */
const REVIEW_JOURNEY_VALUES_FIT = '[...document.querySelectorAll("main dd")].every((dd) => dd.scrollWidth <= dd.clientWidth && dd.getBoundingClientRect().right <= dd.closest(".card").getBoundingClientRect().right)';

/** 入口の表（送れば全部見られる）の、案件名と合計が1行に収まっているか（1、2文字ずつの縦長に折れていないか） */
const REVIEW_JOURNEY_CELLS_ON_ONE_LINE = '(() => {'
    .'const texts = ["'.DevelopmentClientSeeder::PROJECT_TITLE.'", "3時間0分", "4時間0分"];'
    .'const cells = [...document.querySelectorAll("main tbody td")].filter((cell) => texts.includes(cell.textContent.trim()));'
    .'return cells.length === 2 && cells.every((cell) => { const range = document.createRange(); range.selectNodeContents(cell); return new Set([...range.getClientRects()].map((rect) => rect.top)).size === 1; });'
    .'})()';

/**
 * 着いた画面を、見出し・パス・通知で確かめ（どれも満たすまで待つ）、誤りが出ず、横にはみ出さず、JavaScript のエラーが無く、読みやすいことを見る。
 * $items は項目の名前と値の組、$rows は表の行（渡したときだけ見る）
 *
 * @param  list<array{string, string}>|null  $items
 * @param  list<list<string>>|null  $rows
 */
function assertReviewJourneyScreen(PendingAwaitablePage $page, string $path, string $heading, ?array $items = null, ?array $rows = null, ?string $notice = null): void
{
    $page->assertScript('[...document.querySelectorAll("h1")].map((h1) => h1.textContent.trim()).join()', $heading)
        ->assertPathIs($path)
        // 着いた後に見る（先に見ると、通知の無い前の画面で満たされる）
        ->assertScript('[...document.querySelectorAll("main [role='.Notice::ROLE.'], main [role=alert]")].map((e) => e.textContent.trim())', $notice === null ? [] : [$notice]);
    if ($items !== null) {
        $page->assertScript(REVIEW_JOURNEY_ITEMS, $items);
    }
    if ($rows !== null) {
        $page->assertScript(REVIEW_JOURNEY_ROWS, $rows);
    }
    // CSS の読み込みの前や、取得に失敗した画面を見て、コントラストとはみ出しの検査が空振りしないようにする
    $page->assertScript('document.readyState', 'complete')
        ->assertScript('getComputedStyle(document.documentElement).getPropertyValue("--color-base-100").trim() !== ""')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth')
        ->assertScript(REVIEW_JOURNEY_VALUES_FIT);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

/**
 * ボタンかリンクのボタンが1つだけあり、画面の中で、下部のタブ（クライアント担当者には無い）にも、ほかの要素にも隠れずに押せることを、
 * 座標で確かめる。$scrolls は、上に主な操作のある画面の、下にある操作（送ったところで見る）
 */
function assertReviewJourneyAction(PendingAwaitablePage $page, string $label, bool $scrolls = false): void
{
    $quoted = json_encode($label, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $scroll = $scrolls ? "actions[0]?.scrollIntoView({ block: 'center', behavior: 'instant' })" : 'scrollTo(0, 0)';
    $page->assertScript(<<<JS
        (() => {
            const actions = [...document.querySelectorAll('main .btn')].filter((element) => element.textContent.trim() === {$quoted});
            {$scroll};
            const action = actions[0]?.getBoundingClientRect();
            const bottom = document.querySelector('.dock')?.getBoundingClientRect().top ?? innerHeight;

            return actions.length === 1 && action.height > 0 && action.top >= 0 && action.bottom <= bottom
                && actions[0].contains(document.elementFromPoint(action.left + action.width / 2, action.top + action.height / 2));
        })()
        JS);
}

/**
 * 新しいブラウザの狭い画面からログインする
 */
function loginOnReviewJourney(string $email, bool $dark = false): PendingAwaitablePage
{
    BrowserMemory::forget();
    $page = $dark ? visit('/login')->inDarkMode() : visit('/login')->inLightMode();
    $page->resize(390, 844);
    BrowserActions::enter($page, ['email' => $email, 'password' => DevelopmentUserSeeder::PASSWORD]);
    BrowserActions::press($page, 'ログイン');

    return $page;
}

/**
 * 固定した今日と同じ月の $day 日の表記（例: 2月14日（日））
 */
function reviewJourneyDay(int $day): string
{
    $date = CarbonImmutable::today()->setDay($day);

    return $date->format('n月j日').'（'.['日', '月', '火', '水', '木', '金', '土'][$date->dayOfWeek].'）';
}

/**
 * 来年の2月15日（日本時間）の9時0分に固定して開発用のデータを入れ、14日の9時0分〜12時0分の記録を足す。今月に始まる、エンジニアの契約を返す。
 * 来年にするのは、今より前の日だと、ログインのクッキーの期限が過去になり、ブラウザが捨てるため
 */
function startReviewJourney(): Contract
{
    travelTo(CarbonImmutable::create(CarbonImmutable::now('Asia/Tokyo')->year + 1, 2, 15, 9, 0, 0, 'Asia/Tokyo'));
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class, DevelopmentClientSeeder::class]);
    // 開発用の見込みエンジニアは初回連絡を済ませておき、エージェントの入口に稼働報告だけが出る形にする（ExecPlan 028 U3）
    EngineerLead::query()->update(['first_contacted_at' => CarbonImmutable::now(), 'first_contact_method' => FirstContactMethod::Email]);
    $contract = Contract::query()->where('contract_party_type', ContractPartyType::AgentEngineer)->whereDate('start_date', CarbonImmutable::today()->startOfMonth())->sole();
    app(AddWorkRecord::class)->handle(Engineer::query()->sole(), $contract->id, CarbonImmutable::yesterday(), '09:00', '12:00', CarbonImmutable::now());

    return $contract;
}

/**
 * 固定した日のまま、時刻を $time に進める。1つのテストの中で進めるのは、セッションの期限（120分）より短くする
 */
function advanceReviewJourneyTo(string $time): void
{
    travelTo(CarbonImmutable::today()->setTimeFromTimeString($time));
}

test('[U5] 狭い画面で、エンジニアが提出し、クライアント担当者が差し戻し、エンジニアがホームで気づいて直して再提出し、クライアント担当者が確認すると、エージェントの画面に確認済みと履歴が出る', function (bool $dark) {
    $contract = startReviewJourney();
    $record = $contract->workRecords()->sole();
    [$project, $client] = [DevelopmentClientSeeder::PROJECT_TITLE, DevelopmentClientSeeder::CLIENT_NAME];
    $clientId = Client::query()->sole()->id;
    [$engineerName, $contactName] = ['開発用のエンジニア', '開発用のクライアント担当者'];
    $year = CarbonImmutable::today()->year;
    $period = "{$year}年2月1日〜{$year}年10月31日";
    $month = "{$year}年2月";
    $heading = "{$month}の稼働報告";
    $at = fn (string $time): string => "{$year}年".reviewJourneyDay(15)." {$time}";
    $comment = "14日の終わりの時刻が、\n合っているか確かめてください";
    $shownComment = '14日の終わりの時刻が、 合っているか確かめてください';
    $engineerPath = "/engineer/contracts/{$contract->id}/work-reports/{$year}-02";

    // エンジニアが提出する。差戻しはまだ無い
    $engineer = loginOnReviewJourney(DevelopmentEngineerSeeder::ENGINEER_EMAIL, $dark);
    assertReviewJourneyScreen($engineer, '/engineer', 'ホーム');
    $engineer->assertDontSee('差し戻された稼働報告');
    BrowserActions::press($engineer, 'nav:visible :text-is("契約")');
    assertReviewJourneyScreen($engineer, '/engineer/contracts', '契約');
    BrowserActions::press($engineer, "main a:text-is(\"{$period}\")");
    assertReviewJourneyScreen($engineer, "/engineer/contracts/{$contract->id}", "{$project}の契約", rows: [[$month, '下書き', '3時間0分']]);
    BrowserActions::press($engineer, "main a:text-is(\"{$month}\")");
    assertReviewJourneyScreen($engineer, $engineerPath, $heading);
    assertReviewJourneyAction($engineer, '提出する');
    BrowserActions::press($engineer, 'main button:text-is("提出する")');
    $day = [reviewJourneyDay(14), '9:00〜12:00 合計 3時間0分'];
    assertReviewJourneyScreen($engineer, $engineerPath, $heading, [
        ['案件', $project], ['クライアント', $client], ['状態', '提出済み'], ['月の合計', '3時間0分'], ['提出日時', $at('9:00')], $day,
    ], notice: "{$month}の稼働報告を提出しました");
    $report = WorkReport::query()->sole();
    $clientPath = "/client/work-reports/{$report->id}";

    // クライアント担当者が差し戻す
    advanceReviewJourneyTo('09:20:00');
    $contact = loginOnReviewJourney(DevelopmentClientSeeder::CLIENT_CONTACT_EMAIL, $dark);
    assertReviewJourneyScreen($contact, '/client', '稼働報告', rows: [[$month, $project, $engineerName, '確認待ち', '3時間0分', $at('9:00')]]);
    $contact->assertSee('差戻し・確認済みの稼働報告はありません。')
        ->assertScript(REVIEW_JOURNEY_CELLS_ON_ONE_LINE);
    BrowserActions::press($contact, "main a:text-is(\"{$month}\")");
    $summary = fn (string $label, string $total, string $submitted): array => [
        ['案件', $project], ['エンジニア', $engineerName], ['対象月', $month], ['状態', $label], ['月の合計', $total], ['提出日時', $submitted],
    ];
    assertReviewJourneyScreen($contact, $clientPath, $heading, $summary('確認待ち', '3時間0分', $at('9:00')));
    assertReviewJourneyAction($contact, '確認する');
    assertReviewJourneyAction($contact, '差し戻す', scrolls: true);
    BrowserActions::enter($contact, ['comment' => $comment]);
    BrowserActions::press($contact, 'main button:text-is("差し戻す")');
    assertReviewJourneyScreen($contact, $clientPath, $heading, [...$summary('差戻し', '3時間0分', $at('9:00')), [$at('9:20'), $shownComment]], notice: "{$month}の稼働報告を差し戻しました");
    $contact->assertMissing('main .btn');

    // エンジニアがホームで気づき、記録を直して再提出する
    advanceReviewJourneyTo('09:40:00');
    BrowserActions::press($engineer, 'nav:visible :text-is("ホーム")');
    assertReviewJourneyScreen($engineer, '/engineer', 'ホーム');
    $engineer->assertSee('差し戻された稼働報告');
    BrowserActions::press($engineer, "main a:text-is(\"{$heading}\")");
    $returned = fn (string $total): array => [
        ['案件', $project], ['クライアント', $client], ['状態', '差戻し'], ['月の合計', $total], ['提出日時', $at('9:00')],
        ['差戻し日時', $at('9:20')], ['差戻しのコメント', $shownComment],
    ];
    assertReviewJourneyScreen($engineer, $engineerPath, $heading, [...$returned('3時間0分'), $day]);
    $engineer->assertDontSee($contactName);
    assertReviewJourneyAction($engineer, '提出する');
    BrowserActions::press($engineer, 'main a:text-is("9:00〜12:00")');
    assertReviewJourneyScreen($engineer, "/engineer/work-records/{$record->id}", '稼働記録');
    assertReviewJourneyAction($engineer, '記録を直す');
    BrowserActions::press($engineer, 'main a:text-is("記録を直す")');
    assertReviewJourneyScreen($engineer, "/engineer/work-records/{$record->id}/edit", '記録を直す');
    assertReviewJourneyAction($engineer, '修正を記録する');
    BrowserActions::enter($engineer, ['end_time' => '13:00', 'reason' => '入力の誤り']);
    BrowserActions::press($engineer, 'main button:text-is("修正を記録する")');
    assertReviewJourneyScreen($engineer, "/engineer/work-records/{$record->id}", '稼働記録', notice: '稼働記録を直しました');
    BrowserActions::press($engineer, 'nav:visible :text-is("ホーム")');
    assertReviewJourneyScreen($engineer, '/engineer', 'ホーム');
    BrowserActions::press($engineer, "main a:text-is(\"{$heading}\")");
    $day = [reviewJourneyDay(14), '9:00〜13:00 合計 4時間0分'];
    assertReviewJourneyScreen($engineer, $engineerPath, $heading, [...$returned('4時間0分'), $day]);
    BrowserActions::press($engineer, 'main button:text-is("提出する")');
    assertReviewJourneyScreen($engineer, $engineerPath, $heading, [
        ['案件', $project], ['クライアント', $client], ['状態', '提出済み'], ['月の合計', '4時間0分'], ['提出日時', $at('9:40')], $day,
    ], notice: "{$month}の稼働報告を提出しました");
    BrowserActions::press($engineer, 'nav:visible :text-is("ホーム")');
    assertReviewJourneyScreen($engineer, '/engineer', 'ホーム');
    $engineer->assertDontSee('差し戻された稼働報告');

    // エージェントのダッシュボードに、確認待ちとして出る
    $agent = loginOnReviewJourney('agent@tulpa.test', $dark);
    assertReviewJourneyScreen($agent, '/agent', 'ダッシュボード', rows: [[$month, $project, $client, $engineerName, '4時間0分', $at('9:40')]]);
    $agent->assertScript(REVIEW_JOURNEY_CELLS_ON_ONE_LINE);
    BrowserActions::press($agent, "main a:text-is(\"{$month}\")");
    $agentPath = "/agent/contracts/{$contract->id}/work-reports/{$year}-02";
    assertReviewJourneyScreen($agent, $agentPath, $heading);
    assertReviewJourneyAction($agent, '確認する');
    assertReviewJourneyAction($agent, '差し戻す', scrolls: true);

    // クライアント担当者が確認する
    advanceReviewJourneyTo('10:00:00');
    BrowserActions::press($contact, 'main a:text-is("稼働報告の一覧へ戻る")');
    assertReviewJourneyScreen($contact, '/client', '稼働報告', rows: [[$month, $project, $engineerName, '確認待ち', '4時間0分', $at('9:40')]]);
    BrowserActions::press($contact, "main a:text-is(\"{$month}\")");
    assertReviewJourneyScreen($contact, $clientPath, $heading, [...$summary('確認待ち', '4時間0分', $at('9:40')), [$at('9:20'), $shownComment]]);
    assertReviewJourneyAction($contact, '確認する');
    BrowserActions::press($contact, 'main button:text-is("確認する")');
    assertReviewJourneyScreen($contact, $clientPath, $heading, [...$summary('確認済み', '4時間0分', $at('9:40')), [$at('9:20'), $shownComment]], notice: "{$month}の稼働報告を確認しました");
    $contact->assertMissing('main .btn');

    // エージェントのダッシュボードから消え、契約の月の一覧から、確認済みと履歴を見る
    BrowserActions::press($agent, 'nav:visible :text-is("ダッシュボード")');
    assertReviewJourneyScreen($agent, '/agent', 'ダッシュボード', rows: []);
    $agent->assertSee('今日は対応不要です');
    BrowserActions::press($agent, 'nav:visible :text-is("クライアント")');
    assertReviewJourneyScreen($agent, '/agent/clients', 'クライアント');
    BrowserActions::press($agent, "main a:text-is(\"{$client}\")");
    assertReviewJourneyScreen($agent, "/agent/clients/{$clientId}", $client);
    BrowserActions::press($agent, "main a:text-is(\"{$period}\")");
    assertReviewJourneyScreen($agent, "/agent/contracts/{$contract->id}", "{$project}の契約（{$engineerName}）", rows: [[$month, '確認済み', '4時間0分']]);
    BrowserActions::press($agent, "main a:text-is(\"{$month}\")");
    $event = fn (string $label, string $time, string $name, string $total): array => [['操作', $label], ['日時', $at($time)], ['行った人', $name], ['合計', $total]];
    assertReviewJourneyScreen($agent, $agentPath, $heading, [
        ['案件', $project], ['クライアント', $client], ['エンジニア', $engineerName], ['状態', '確認済み'], ['月の合計', '4時間0分'], ['提出日時', $at('9:40')], $day,
        ...$event('確認', '10:00', $contactName, '4時間0分'),
        ...$event('提出', '9:40', $engineerName, '4時間0分'),
        ...$event('差戻し', '9:20', $contactName, '3時間0分'), ['コメント', $shownComment],
        ...$event('提出', '9:00', $engineerName, '3時間0分'),
    ]);
    $agent->assertMissing('main button:text-is("確認する")');
    assertReviewJourneyAction($agent, '差し戻す', scrolls: true);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[U5] 案件名と差戻しのコメントに空白の無い長い文が入っても、クライアント担当者・エンジニア・エージェントの狭い画面が横にはみ出さない', function () {
    $contract = startReviewJourney();
    $year = CarbonImmutable::today()->year;
    $month = "{$year}年2月";
    $heading = "{$month}の稼働報告";
    $project = $contract->project()->sole();
    $project->title = str_repeat('長い案件名', 40);
    $project->save();
    [$owner, $target] = [Engineer::query()->sole(), CarbonImmutable::today()->startOfMonth()];
    $report = app(SubmitWorkReport::class)->handle($owner, $contract->id, $target, SubmitWorkReport::openedKey(SubmitWorkReport::records($contract->id, $target)), CarbonImmutable::now());
    $comment = 'https://example.com/'.str_repeat('a', 300);
    $comments = '[...document.querySelectorAll("main dd")].map((dd) => dd.textContent.trim()).filter((text) => text.startsWith("https://"))';

    // 入口の表の列も、長い案件名の幅まで広がらない
    $cellsFit = '(() => { const cells = [...document.querySelectorAll("main tbody td")];'
        .' return cells.length > 0 && cells.every((cell) => cell.getBoundingClientRect().width <= 240 && cell.scrollWidth <= cell.clientWidth); })()';

    // エージェントの入口に表が出るのは、確認待ちの間だけ
    $agent = loginOnReviewJourney('agent@tulpa.test');
    assertReviewJourneyScreen($agent, '/agent', 'ダッシュボード');
    $agent->assertScript($cellsFit);

    $contact = loginOnReviewJourney(DevelopmentClientSeeder::CLIENT_CONTACT_EMAIL);
    assertReviewJourneyScreen($contact, '/client', '稼働報告');
    $contact->assertScript($cellsFit);
    BrowserActions::press($contact, "main a:text-is(\"{$month}\")");
    assertReviewJourneyScreen($contact, "/client/work-reports/{$report->id}", $heading);
    BrowserActions::enter($contact, ['comment' => $comment]);
    BrowserActions::press($contact, 'main button:text-is("差し戻す")');
    assertReviewJourneyScreen($contact, "/client/work-reports/{$report->id}", $heading, notice: "{$month}の稼働報告を差し戻しました");
    $contact->assertScript($comments, [$comment]);

    $engineer = loginOnReviewJourney(DevelopmentEngineerSeeder::ENGINEER_EMAIL);
    assertReviewJourneyScreen($engineer, '/engineer', 'ホーム');
    BrowserActions::press($engineer, "main a:text-is(\"{$heading}\")");
    assertReviewJourneyScreen($engineer, "/engineer/contracts/{$contract->id}/work-reports/{$year}-02", $heading);
    $engineer->assertScript($comments, [$comment]);
    assertReviewJourneyAction($engineer, '提出する', scrolls: true);

    BrowserMemory::forget();
    $agent->navigate("/agent/contracts/{$contract->id}/work-reports/{$year}-02");
    assertReviewJourneyScreen($agent, "/agent/contracts/{$contract->id}/work-reports/{$year}-02", $heading);
    $agent->assertScript($comments, [$comment]);
});
