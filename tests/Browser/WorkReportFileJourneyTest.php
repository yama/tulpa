<?php

use App\Actions\AddWorkRecord;
use App\Enums\ContractPartyType;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\Models\WorkReportFile;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Database\Seeders\DevelopmentClientSeeder;
use Database\Seeders\DevelopmentEngineerSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\BrowserUploads;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\seed;
use function Pest\Laravel\travelTo;

// 開発用のエンジニア・エージェント・クライアント担当者が、それぞれ別のブラウザの狭い画面で、現場指定のファイルの稼働報告を提出し、取り出して差し戻し、
// 差し替えて出し直し、確認する（ExecPlan 022 U5。work-record-and-report-design.md「7」）。2つ目は、空白の無い長いファイルの名前。
// 3つ目と4つ目は、クライアント担当者がファイルを取り出して差し戻す流れと、長い名前の3つの画面（ExecPlan 025 U4）。
// 規則の細かい場合分けは tests/Feature の WorkReportFile*Test.php。時刻を固定してから開発用のデータを入れる（契約の期間が、固定した今日から決まる）。
// 画面を開く前に BrowserMemory::forget() で前の通信のログイン状態を捨てる。ファイルの送信は BrowserUploads が受け取る

uses(RefreshDatabase::class);

/** 画面に出ている項目の名前と値の組（値の続く空白は1つにする）。並び順 */
const FILE_JOURNEY_ITEMS = '[...document.querySelectorAll("main dt")].map((dt) => [dt.textContent.trim(), dt.nextElementSibling.textContent.trim().replace(/\\s+/g, " ")])';

/** 値が、どれも自分の枠（カード）からはみ出していないか */
const FILE_JOURNEY_VALUES_FIT = '[...document.querySelectorAll("main dd")].every((dd) => dd.scrollWidth <= dd.clientWidth && dd.getBoundingClientRect().right <= dd.closest(".card").getBoundingClientRect().right)';

/** 入力欄に入っている合計（時間と分） */
const FILE_JOURNEY_TOTAL = '["hours", "minutes"].map((name) => document.querySelector(`[name=${name}]`).value)';

/**
 * 着いた画面を、見出し・パス・通知と誤りで確かめ（どれも満たすまで待つ）、横にはみ出さず、JavaScript のエラーが無く、読みやすいことを見る。
 * $items は項目の名前と値の組（渡したときだけ見る）
 *
 * @param  list<array{string, string}>|null  $items
 */
function assertFileJourneyScreen(PendingAwaitablePage $page, string $path, string $heading, ?array $items = null, ?string $notice = null): void
{
    $page->assertScript('[...document.querySelectorAll("h1")].map((h1) => h1.textContent.trim()).join()', $heading)
        ->assertPathIs($path)
        // 着いた後に見る（先に見ると、通知の無い前の画面で満たされる）
        ->assertScript('[...document.querySelectorAll("main [role='.Notice::ROLE.'], main [role=alert]")].map((e) => e.textContent.trim())', $notice === null ? [] : [$notice]);
    if ($items !== null) {
        $page->assertScript(FILE_JOURNEY_ITEMS, $items);
    }
    // CSS の読み込みの前や、取得に失敗した画面を見て、コントラストとはみ出しの検査が空振りしないようにする
    $page->assertScript('document.readyState', 'complete')
        ->assertScript('getComputedStyle(document.documentElement).getPropertyValue("--color-base-100").trim() !== ""')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth')
        ->assertScript(FILE_JOURNEY_VALUES_FIT);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

/**
 * ボタンが1つだけあり、下部のタブ（クライアント担当者には無い）にも、ほかの要素にも隠れずに押せることを、座標で確かめる。
 * $scrolls は、入力欄が縦に長く、送った先にボタンがある画面と、上に主な操作のある画面の下の操作（送ったところで見る）
 */
function assertFileJourneyAction(PendingAwaitablePage $page, string $label, bool $scrolls = false): void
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
 * 名前が $name のリンク（上から $index 番目）を開くと、開かずに保存する応答で、中身が $content と同じになる。リンクを押しても、画面は移らない
 */
function assertFileJourneyDownload(PendingAwaitablePage $page, string $name, string $content, int $index = 0): void
{
    $quoted = json_encode($name, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    BrowserMemory::forget();
    $page->assertScript(<<<JS
        (async () => {
            const link = [...document.querySelectorAll('main a')].filter((element) => element.textContent.trim() === {$quoted})[{$index}];
            const response = await fetch(link.href);
            const bytes = new Uint8Array(await response.arrayBuffer());

            return [response.status, response.headers.get('Content-Disposition').split(';')[0], btoa(String.fromCharCode(...bytes))];
        })()
        JS, [200, 'attachment', base64_encode($content)]);
}

/**
 * ログインしたままの画面から $url を読むと $status で、ファイルとして渡されず、本文に $hidden（ファイルの名前）が出ない
 */
function assertFileJourneyRefused(PendingAwaitablePage $page, string $url, int $status, string $hidden): void
{
    [$url, $hidden] = array_map(fn (string $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), [$url, $hidden]);
    BrowserMemory::forget();
    $page->assertScript(<<<JS
        (async () => {
            const response = await fetch({$url});

            return [response.status, response.headers.get('Content-Disposition'), (await response.text()).includes({$hidden})];
        })()
        JS, [$status, null, false]);
}

/**
 * 提出の画面で、クライアント担当者に渡ることと、間違えたときの戻し方を伝える文が、ファイルを選ぶ欄より上に出ている
 */
function assertFileJourneyWarning(PendingAwaitablePage $page): void
{
    $page->assertScript(<<<'JS'
        (() => {
            const field = document.querySelector('input[type=file]').getBoundingClientRect();
            const texts = [
                '提出すると、クライアント担当者が、現場指定のファイルを取り出せるようになります。ファイルの中身と名前が、そのまま渡ります。',
                'ファイルを間違えたときは、エージェントに差戻しを頼むと、クライアント担当者は取り出せなくなります。取り出された後のものは戻せません。',
            ];

            return texts.map((text) => [...document.querySelectorAll('main p')].filter((p) => p.textContent.trim() === text)
                .filter((p) => p.getBoundingClientRect().height > 0 && p.getBoundingClientRect().bottom <= field.top).length);
        })()
        JS, [1, 1]);
}

/**
 * ファイルの名前が $count か所に出ていて、どの文字も、省略や切り取りで隠れずに見える（似た名前を見分けられる）
 */
function assertFileJourneyNameShown(PendingAwaitablePage $page, string $name, int $count): void
{
    $quoted = json_encode($name, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $page->assertScript(<<<JS
        (() => {
            const links = [...document.querySelectorAll('main dd a')].filter((link) => link.textContent.trim() === {$quoted});

            return links.map((link) => {
                link.scrollIntoView({ block: 'center', behavior: 'instant' });
                const text = link.firstChild;
                const start = text.data.indexOf({$quoted});

                return [...Array({$quoted}.length).keys()].filter((index) => {
                    const range = document.createRange();
                    range.setStart(text, start + index);
                    range.setEnd(text, start + index + 1);
                    const rect = range.getBoundingClientRect();

                    return ! link.contains(document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2));
                }).length;
            });
        })()
        JS, array_fill(0, $count, 0));
}

/**
 * 新しいブラウザの狭い画面からログインする
 */
function loginOnFileJourney(string $email, bool $dark = false): PendingAwaitablePage
{
    BrowserMemory::forget();
    $page = $dark ? visit('/login')->inDarkMode() : visit('/login')->inLightMode();
    $page->resize(390, 844);
    BrowserActions::enter($page, ['email' => $email, 'password' => DevelopmentUserSeeder::PASSWORD]);
    BrowserActions::press($page, 'ログイン');

    return $page;
}

/**
 * 来年の2月15日（日本時間）の9時0分に固定して開発用のデータを入れ、14日の9時0分〜12時0分の記録を足す。今月に始まる、エンジニアの契約を返す。
 * 来年にするのは、今より前の日だと、ログインのクッキーの期限が過去になり、ブラウザが捨てるため
 */
function startFileJourney(): Contract
{
    Storage::fake(WorkReportFile::DISK);
    BrowserUploads::accept();
    travelTo(CarbonImmutable::create(CarbonImmutable::now('Asia/Tokyo')->year + 1, 2, 15, 9, 0, 0, 'Asia/Tokyo'));
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class, DevelopmentClientSeeder::class]);
    $contract = Contract::query()->where('contract_party_type', ContractPartyType::AgentEngineer)->whereDate('start_date', CarbonImmutable::today()->startOfMonth())->sole();
    app(AddWorkRecord::class)->handle(Engineer::query()->sole(), $contract->id, CarbonImmutable::yesterday(), '09:00', '12:00', CarbonImmutable::now());

    return $contract;
}

test('[U5] 狭い画面で、エンジニアがファイルと合計で提出し、エージェントが取り出して差し戻し、エンジニアがホームで気づいて差し替え、クライアント担当者が確認すると、エージェントの画面に確認済みと2つのファイルが出る', function (bool $dark) {
    $contract = startFileJourney();
    [$project, $client] = [DevelopmentClientSeeder::PROJECT_TITLE, DevelopmentClientSeeder::CLIENT_NAME];
    [$engineerName, $agentName, $contactName] = ['開発用のエンジニア', '開発用のエージェント', '開発用のクライアント担当者'];
    $year = CarbonImmutable::today()->year;
    $period = "{$year}年2月1日〜{$year}年10月31日";
    $month = "{$year}年2月";
    $heading = "{$month}の稼働報告";
    $formHeading = "{$month}の稼働報告をファイルで提出";
    $day = fn (int $day): string => CarbonImmutable::today()->setDay($day)->format('n月j日').'（'.['日', '月', '火', '水', '木', '金', '土'][CarbonImmutable::today()->setDay($day)->dayOfWeek].'）';
    $at = fn (string $time): string => "{$year}年{$day(15)} {$time}";
    $record = [$day(14), '9:00〜12:00 合計 3時間0分'];
    $contractPath = "/engineer/contracts/{$contract->id}";
    $engineerPath = "{$contractPath}/work-reports/{$year}-02";
    $formPath = "{$contractPath}/work-report-files/{$year}-02";
    $agentPath = "/agent/contracts/{$contract->id}/work-reports/{$year}-02";
    [$pdf, $xlsx] = [WorkReportUploads::pdf(), WorkReportUploads::xlsx()];
    [$pdfName, $xlsxName] = ['2月の稼働報告.pdf', '2月の稼働報告 修正.xlsx'];

    // エンジニアが、契約の詳細から月を選び、PDF と合計で提出する
    $engineer = loginOnFileJourney(DevelopmentEngineerSeeder::ENGINEER_EMAIL, $dark);
    assertFileJourneyScreen($engineer, '/engineer', 'ホーム');
    BrowserActions::press($engineer, 'nav:visible :text-is("契約")');
    assertFileJourneyScreen($engineer, '/engineer/contracts', '契約');
    BrowserActions::press($engineer, "main a:text-is(\"{$period}\")");
    assertFileJourneyScreen($engineer, $contractPath, "{$project}の契約");
    BrowserActions::press($engineer, 'main a:text-is("現場指定のファイルで稼働報告を提出する")');
    assertFileJourneyScreen($engineer, "{$contractPath}/work-report-files", '現場指定のファイルで提出する月');
    BrowserActions::press($engineer, "main a:text-is(\"{$month}\")");
    assertFileJourneyScreen($engineer, $formPath, $formHeading, [['案件', "{$project}（{$client}）"], ['稼働記録の合計', '3時間0分']]);
    assertFileJourneyAction($engineer, '提出する', scrolls: true);
    BrowserUploads::choose($engineer, 'file', $pdfName, $pdf);
    BrowserActions::enter($engineer, ['hours' => '160', 'minutes' => '30']);
    BrowserActions::press($engineer, 'main button:text-is("提出する")');
    assertFileJourneyScreen($engineer, $engineerPath, $heading, [
        ['案件', $project], ['クライアント', $client], ['状態', '提出済み'], ['報告の合計', '160時間30分'], ['現場指定のファイル', $pdfName],
        ['稼働記録の合計', '3時間0分'], ['提出日時', $at('9:00')], $record,
    ], notice: "{$month}の稼働報告を提出しました");
    assertFileJourneyDownload($engineer, $pdfName, $pdf);

    // エージェントが、ダッシュボードから開き、ファイルを取り出して差し戻す
    travelTo(CarbonImmutable::today()->setTime(9, 20));
    $agent = loginOnFileJourney('agent@tulpa.test', $dark);
    assertFileJourneyScreen($agent, '/agent', 'ダッシュボード');
    BrowserActions::press($agent, "main a:text-is(\"{$month}\")");
    $summary = fn (string $label, string $total, string $name, string $submitted): array => [
        ['案件', $project], ['クライアント', $client], ['エンジニア', $engineerName], ['状態', $label], ['報告の合計', $total], ['現場指定のファイル', $name],
        ['稼働記録の合計', '3時間0分'], ['提出日時', $submitted], $record,
    ];
    $event = fn (string $label, string $time, string $name, string $total): array => [['操作', $label], ['日時', $at($time)], ['行った人', $name], ['合計', $total]];
    $firstSubmission = [...$event('提出', '9:00', $engineerName, '160時間30分'), ['現場指定のファイル', $pdfName]];
    assertFileJourneyScreen($agent, $agentPath, $heading, [...$summary('提出済み', '160時間30分', $pdfName, $at('9:00')), ...$firstSubmission]);
    assertFileJourneyDownload($agent, $pdfName, $pdf);
    // リンクを押しても、保存するだけで画面は移らない
    BrowserActions::press($agent, "main a:text-is(\"{$pdfName}\") >> nth=0");
    assertFileJourneyScreen($agent, $agentPath, $heading);
    assertFileJourneyAction($agent, '確認する');
    assertFileJourneyAction($agent, '差し戻す', scrolls: true);
    BrowserActions::enter($agent, ['comment' => '合計とファイルを確かめてください']);
    BrowserActions::press($agent, 'main button:text-is("差し戻す")');
    assertFileJourneyScreen($agent, $agentPath, $heading, notice: "{$month}の稼働報告を差し戻しました");

    // エンジニアがホームで気づき、.xlsx に差し替えて出し直す
    travelTo(CarbonImmutable::today()->setTime(9, 40));
    BrowserActions::press($engineer, 'nav:visible :text-is("ホーム")');
    assertFileJourneyScreen($engineer, '/engineer', 'ホーム');
    $engineer->assertSee('差し戻された稼働報告');
    BrowserActions::press($engineer, "main a:text-is(\"{$heading}\")");
    assertFileJourneyScreen($engineer, $engineerPath, $heading, [
        ['案件', $project], ['クライアント', $client], ['状態', '差戻し'], ['報告の合計', '160時間30分'], ['現場指定のファイル', $pdfName], ['稼働記録の合計', '3時間0分'],
        ['提出日時', $at('9:00')], ['差戻し日時', $at('9:20')], ['差戻しのコメント', '合計とファイルを確かめてください'], $record,
    ]);
    assertFileJourneyAction($engineer, '提出する', scrolls: true);
    BrowserActions::press($engineer, 'main a:text-is("ファイルの差し替えか、報告の合計だけを直して提出する")');
    assertFileJourneyScreen($engineer, $formPath, $formHeading, [['案件', "{$project}（{$client}）"], ['稼働記録の合計', '3時間0分'], ['前の提出のファイル', $pdfName]]);
    $engineer->assertScript(FILE_JOURNEY_TOTAL, ['160', '30']);
    assertFileJourneyAction($engineer, '提出する', scrolls: true);
    BrowserUploads::choose($engineer, 'file', $xlsxName, $xlsx);
    BrowserActions::enter($engineer, ['hours' => '158', 'minutes' => '0']);
    BrowserActions::press($engineer, 'main button:text-is("提出する")');
    assertFileJourneyScreen($engineer, $engineerPath, $heading, [
        ['案件', $project], ['クライアント', $client], ['状態', '提出済み'], ['報告の合計', '158時間0分'], ['現場指定のファイル', $xlsxName],
        ['稼働記録の合計', '3時間0分'], ['提出日時', $at('9:40')], $record,
    ], notice: "{$month}の稼働報告を提出しました");
    assertFileJourneyDownload($engineer, $xlsxName, $xlsx);

    // クライアント担当者が確認する。今のファイルの名前が出て（ExecPlan 025 U1）、稼働記録の合計は出ない
    travelTo(CarbonImmutable::today()->setTime(10, 0));
    $contact = loginOnFileJourney(DevelopmentClientSeeder::CLIENT_CONTACT_EMAIL, $dark);
    assertFileJourneyScreen($contact, '/client', '稼働報告');
    BrowserActions::press($contact, "main a:text-is(\"{$month}\")");
    $clientPath = '/client/work-reports/'.WorkReport::query()->sole()->id;
    $clientItems = fn (string $label): array => [
        ['案件', $project], ['エンジニア', $engineerName], ['対象月', $month], ['状態', $label], ['月の合計', '158時間0分'],
        ['現場指定のファイル', "{$xlsxName} 月の合計を確かめるためのファイルです。確定するのは、この画面の月の合計です。"], ['提出日時', $at('9:40')],
    ];
    assertFileJourneyScreen($contact, $clientPath, $heading, $clientItems('確認待ち'));
    $contact->assertDontSee($pdfName);
    assertFileJourneyAction($contact, '確認する');
    BrowserActions::press($contact, 'main button:text-is("確認する")');
    assertFileJourneyScreen($contact, $clientPath, $heading, $clientItems('確認済み'), notice: "{$month}の稼働報告を確認しました");
    $contact->assertDontSee($pdfName);

    // エージェントが、確認済みと、提出ごとの2つのファイルを見る
    BrowserActions::press($agent, 'main a:text-is("契約へ戻る")');
    assertFileJourneyScreen($agent, "/agent/contracts/{$contract->id}", "{$project}の契約（{$engineerName}）");
    BrowserActions::press($agent, "main a:text-is(\"{$month}\")");
    assertFileJourneyScreen($agent, $agentPath, $heading, [
        ...$summary('確認済み', '158時間0分', $xlsxName, $at('9:40')),
        ...$event('確認', '10:00', $contactName, '158時間0分'),
        ...$event('提出', '9:40', $engineerName, '158時間0分'), ['現場指定のファイル', $xlsxName],
        ...$event('差戻し', '9:20', $agentName, '160時間30分'), ['コメント', '合計とファイルを確かめてください'],
        ...$firstSubmission,
    ]);
    assertFileJourneyDownload($agent, $xlsxName, $xlsx, 1);
    assertFileJourneyDownload($agent, $pdfName, $pdf);
    assertFileJourneyAction($agent, '差し戻す', scrolls: true);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[U5] ファイルの名前に空白の無い長い文字が入っても、エンジニアとエージェントの狭い画面が横にはみ出さない', function () {
    $contract = startFileJourney();
    $year = CarbonImmutable::today()->year;
    $name = str_repeat('a', 246).'.pdf';
    $path = "/engineer/contracts/{$contract->id}/work-reports/{$year}-02";
    $engineer = loginOnFileJourney(DevelopmentEngineerSeeder::ENGINEER_EMAIL);
    assertFileJourneyScreen($engineer, '/engineer', 'ホーム');
    BrowserMemory::forget();
    $engineer->navigate("/engineer/contracts/{$contract->id}/work-report-files/{$year}-02");
    assertFileJourneyScreen($engineer, "/engineer/contracts/{$contract->id}/work-report-files/{$year}-02", "{$year}年2月の稼働報告をファイルで提出");

    assertFileJourneyAction($engineer, '提出する', scrolls: true);

    // 誤りで戻った画面では、合計が残り、ファイルを選び直すことが出る
    BrowserUploads::choose($engineer, 'file', $name, '<!DOCTYPE html><html></html>');
    BrowserActions::enter($engineer, ['hours' => '40', 'minutes' => '15']);
    BrowserActions::press($engineer, 'main button:text-is("提出する")');
    $engineer->assertSee('選んだファイルは残っていません。もう一度選んでください。')
        ->assertScript(FILE_JOURNEY_TOTAL, ['40', '15'])
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($engineer);
    Readability::assertClean($engineer);
    assertFileJourneyAction($engineer, '提出する', scrolls: true);

    BrowserUploads::choose($engineer, 'file', $name, WorkReportUploads::pdf());
    BrowserActions::press($engineer, 'main button:text-is("提出する")');
    assertFileJourneyScreen($engineer, $path, "{$year}年2月の稼働報告", notice: "{$year}年2月の稼働報告を提出しました");
    $engineer->assertSee($name);

    $agent = loginOnFileJourney('agent@tulpa.test');
    assertFileJourneyScreen($agent, '/agent', 'ダッシュボード');
    BrowserActions::press($agent, "main a:text-is(\"{$year}年2月\")");
    assertFileJourneyScreen($agent, "/agent/contracts/{$contract->id}/work-reports/{$year}-02", "{$year}年2月の稼働報告");
    $agent->assertSee($name);
});

test('[025 U4] 狭い画面で、エンジニアが提出したファイルを、クライアント担当者が取り出して差し戻すと取り出せなくなり、エンジニアが差し替えると、新しいファイルを取り出して確認でき、エージェントの画面に確認済みが出る', function (bool $dark) {
    $contract = startFileJourney();
    [$project, $client] = [DevelopmentClientSeeder::PROJECT_TITLE, DevelopmentClientSeeder::CLIENT_NAME];
    [$engineerName, $contactName] = ['開発用のエンジニア', '開発用のクライアント担当者'];
    $year = CarbonImmutable::today()->year;
    $month = "{$year}年2月";
    $heading = "{$month}の稼働報告";
    $formHeading = "{$month}の稼働報告をファイルで提出";
    $day = fn (int $day): string => CarbonImmutable::today()->setDay($day)->format('n月j日').'（'.['日', '月', '火', '水', '木', '金', '土'][CarbonImmutable::today()->setDay($day)->dayOfWeek].'）';
    $at = fn (string $time): string => "{$year}年{$day(15)} {$time}";
    $record = [$day(14), '9:00〜12:00 合計 3時間0分'];
    $contractPath = "/engineer/contracts/{$contract->id}";
    $engineerPath = "{$contractPath}/work-reports/{$year}-02";
    $formPath = "{$contractPath}/work-report-files/{$year}-02";
    $agentPath = "/agent/contracts/{$contract->id}/work-reports/{$year}-02";
    [$pdf, $xlsx] = [WorkReportUploads::pdf(), WorkReportUploads::xlsx()];
    [$pdfName, $xlsxName] = ['2月の稼働報告.pdf', '2月の稼働報告 修正.xlsx'];
    $comment = '合計とファイルの月が合っているか確かめてください';
    $available = 'クライアント担当者は、この現場指定のファイルを取り出せます。差戻しになると、取り出せなくなります。';

    // エンジニアが、伝える文を見て、PDF と合計で提出する
    $engineer = loginOnFileJourney(DevelopmentEngineerSeeder::ENGINEER_EMAIL, $dark);
    assertFileJourneyScreen($engineer, '/engineer', 'ホーム');
    BrowserActions::press($engineer, 'nav:visible :text-is("契約")');
    assertFileJourneyScreen($engineer, '/engineer/contracts', '契約');
    BrowserActions::press($engineer, "main a:text-is(\"{$year}年2月1日〜{$year}年10月31日\")");
    assertFileJourneyScreen($engineer, $contractPath, "{$project}の契約");
    BrowserActions::press($engineer, 'main a:text-is("現場指定のファイルで稼働報告を提出する")');
    assertFileJourneyScreen($engineer, "{$contractPath}/work-report-files", '現場指定のファイルで提出する月');
    BrowserActions::press($engineer, "main a:text-is(\"{$month}\")");
    assertFileJourneyScreen($engineer, $formPath, $formHeading);
    assertFileJourneyWarning($engineer);
    assertFileJourneyAction($engineer, '提出する', scrolls: true);
    BrowserUploads::choose($engineer, 'file', $pdfName, $pdf);
    BrowserActions::enter($engineer, ['hours' => '160', 'minutes' => '30']);
    BrowserActions::press($engineer, 'main button:text-is("提出する")');
    assertFileJourneyScreen($engineer, $engineerPath, $heading, [
        ['案件', $project], ['クライアント', $client], ['状態', '提出済み'], ['報告の合計', '160時間30分'], ['現場指定のファイル', $pdfName],
        ['稼働記録の合計', '3時間0分'], ['提出日時', $at('9:00')], $record,
    ], notice: "{$month}の稼働報告を提出しました");
    $engineer->assertSee($available);

    // クライアント担当者が、一覧から開き、ファイルを取り出して差し戻す
    travelTo(CarbonImmutable::today()->setTime(9, 20));
    $contact = loginOnFileJourney(DevelopmentClientSeeder::CLIENT_CONTACT_EMAIL, $dark);
    assertFileJourneyScreen($contact, '/client', '稼働報告');
    BrowserActions::press($contact, "main a:text-is(\"{$month}\")");
    $clientPath = '/client/work-reports/'.WorkReport::query()->sole()->id;
    $downloadPath = "{$clientPath}/file";
    $clientItems = fn (string $label, string $total, string $file, string $submitted): array => [
        ['案件', $project], ['エンジニア', $engineerName], ['対象月', $month], ['状態', $label], ['月の合計', $total],
        ['現場指定のファイル', $file], ['提出日時', $submitted],
    ];
    $fileItem = fn (string $name): string => "{$name} 月の合計を確かめるためのファイルです。確定するのは、この画面の月の合計です。";
    assertFileJourneyScreen($contact, $clientPath, $heading, $clientItems('確認待ち', '160時間30分', $fileItem($pdfName), $at('9:00')));
    $contact->assertScript('[...document.querySelectorAll("main dd a")].map((link) => new URL(link.href).pathname)', [$downloadPath]);
    assertFileJourneyDownload($contact, $pdfName, $pdf);
    // リンクを押しても、保存するだけで画面は移らない
    BrowserActions::press($contact, "main a:text-is(\"{$pdfName}\")");
    assertFileJourneyScreen($contact, $clientPath, $heading);
    assertFileJourneyAction($contact, '確認する');
    assertFileJourneyAction($contact, '差し戻す', scrolls: true);
    BrowserActions::enter($contact, ['comment' => $comment]);
    BrowserActions::press($contact, 'main button:text-is("差し戻す")');

    // 担当者の画面からファイルのリンクも名前も消え、控えておいた URL を開いても取り出せない
    $returnedItems = [...$clientItems('差戻し', '160時間30分', '稼働報告が出し直されるまで、取り出せません。', $at('9:00')), [$at('9:20'), $comment]];
    assertFileJourneyScreen($contact, $clientPath, $heading, $returnedItems, notice: "{$month}の稼働報告を差し戻しました");
    $contact->assertDontSee($pdfName)
        ->assertMissing('main dd a')
        ->assertMissing("a[href*=\"{$downloadPath}\"]");
    assertFileJourneyRefused($contact, $downloadPath, 404, $pdfName);
    BrowserMemory::forget();
    $contact->navigate($downloadPath);
    assertFileJourneyScreen($contact, $downloadPath, 'ページが見つかりません');

    // エンジニアがホームで気づき、伝える文を見て .xlsx に差し替える
    travelTo(CarbonImmutable::today()->setTime(9, 40));
    BrowserActions::press($engineer, 'nav:visible :text-is("ホーム")');
    assertFileJourneyScreen($engineer, '/engineer', 'ホーム');
    $engineer->assertSee('差し戻された稼働報告');
    BrowserActions::press($engineer, "main a:text-is(\"{$heading}\")");
    assertFileJourneyScreen($engineer, $engineerPath, $heading, [
        ['案件', $project], ['クライアント', $client], ['状態', '差戻し'], ['報告の合計', '160時間30分'], ['現場指定のファイル', $pdfName], ['稼働記録の合計', '3時間0分'],
        ['提出日時', $at('9:00')], ['差戻し日時', $at('9:20')], ['差戻しのコメント', $comment], $record,
    ]);
    $engineer->assertSee('差戻しの間、クライアント担当者は、この現場指定のファイルを取り出せません。');
    assertFileJourneyAction($engineer, '提出する', scrolls: true);
    BrowserActions::press($engineer, 'main a:text-is("ファイルの差し替えか、報告の合計だけを直して提出する")');
    assertFileJourneyScreen($engineer, $formPath, $formHeading, [['案件', "{$project}（{$client}）"], ['稼働記録の合計', '3時間0分'], ['前の提出のファイル', $pdfName]]);
    assertFileJourneyWarning($engineer);
    assertFileJourneyAction($engineer, '提出する', scrolls: true);
    BrowserUploads::choose($engineer, 'file', $xlsxName, $xlsx);
    BrowserActions::enter($engineer, ['hours' => '158', 'minutes' => '0']);
    BrowserActions::press($engineer, 'main button:text-is("提出する")');
    assertFileJourneyScreen($engineer, $engineerPath, $heading, [
        ['案件', $project], ['クライアント', $client], ['状態', '提出済み'], ['報告の合計', '158時間0分'], ['現場指定のファイル', $xlsxName],
        ['稼働記録の合計', '3時間0分'], ['提出日時', $at('9:40')], $record,
    ], notice: "{$month}の稼働報告を提出しました");
    $engineer->assertSee($available);

    // クライアント担当者が、新しいファイルを取り出して確認する。前のファイルは、どの URL からも取り出せない
    travelTo(CarbonImmutable::today()->setTime(10, 0));
    BrowserActions::press($contact, 'main a:text-is("最初の画面へ戻る")');
    assertFileJourneyScreen($contact, '/client', '稼働報告');
    BrowserActions::press($contact, "main a:text-is(\"{$month}\")");
    $resubmittedItems = fn (string $label): array => [...$clientItems($label, '158時間0分', $fileItem($xlsxName), $at('9:40')), [$at('9:20'), $comment]];
    assertFileJourneyScreen($contact, $clientPath, $heading, $resubmittedItems('確認待ち'));
    $contact->assertDontSee($pdfName)
        ->assertScript('[...document.querySelectorAll("main dd a")].map((link) => new URL(link.href).pathname)', [$downloadPath]);
    assertFileJourneyDownload($contact, $xlsxName, $xlsx);
    $previous = WorkReportEvent::query()->whereNotNull('work_report_file_id')->orderBy('id')->firstOrFail()->work_report_file_id;
    assertFileJourneyRefused($contact, "{$downloadPath}/{$previous}", 404, $pdfName);
    assertFileJourneyRefused($contact, "{$agentPath}/files/{$previous}", 403, $pdfName);
    assertFileJourneyAction($contact, '確認する');
    assertFileJourneyAction($contact, '差し戻す', scrolls: true);
    BrowserActions::press($contact, 'main button:text-is("確認する")');
    assertFileJourneyScreen($contact, $clientPath, $heading, $resubmittedItems('確認済み'), notice: "{$month}の稼働報告を確認しました");
    $contact->assertDontSee($pdfName);
    assertFileJourneyDownload($contact, $xlsxName, $xlsx);

    // エージェントが、契約の月の一覧から、確認済みと、担当者が取り出せるファイルと取り出せないファイルを見る
    $agent = loginOnFileJourney('agent@tulpa.test', $dark);
    assertFileJourneyScreen($agent, '/agent', 'ダッシュボード');
    BrowserActions::press($agent, 'nav:visible :text-is("クライアント")');
    assertFileJourneyScreen($agent, '/agent/clients', 'クライアント');
    BrowserActions::press($agent, "main a:text-is(\"{$client}\")");
    assertFileJourneyScreen($agent, "/agent/clients/{$contract->project()->sole()->client_id}", $client);
    BrowserActions::press($agent, "main a:text-is(\"{$year}年2月1日〜{$year}年10月31日\")");
    assertFileJourneyScreen($agent, "/agent/contracts/{$contract->id}", "{$project}の契約（{$engineerName}）");
    BrowserActions::press($agent, "main a:text-is(\"{$month}\")");
    $event = fn (string $label, string $time, string $name, string $total): array => [['操作', $label], ['日時', $at($time)], ['行った人', $name], ['合計', $total]];
    assertFileJourneyScreen($agent, $agentPath, $heading, [
        ['案件', $project], ['クライアント', $client], ['エンジニア', $engineerName], ['状態', '確認済み'], ['報告の合計', '158時間0分'], ['現場指定のファイル', $xlsxName],
        ['稼働記録の合計', '3時間0分'], ['提出日時', $at('9:40')], $record,
        ...$event('確認', '10:00', $contactName, '158時間0分'),
        ...$event('提出', '9:40', $engineerName, '158時間0分'), ['現場指定のファイル', $xlsxName],
        ...$event('差戻し', '9:20', $contactName, '160時間30分'), ['コメント', $comment],
        ...$event('提出', '9:00', $engineerName, '160時間30分'), ['現場指定のファイル', $pdfName],
    ]);
    $agent->assertSee($available)
        ->assertScript('[...document.querySelectorAll("main .card")].filter((card) => card.textContent.includes("このファイルは、クライアント担当者は取り出せません。")).map((card) => card.querySelector("dd a").textContent.trim())', [$pdfName]);
    assertFileJourneyDownload($agent, $xlsxName, $xlsx);
    assertFileJourneyDownload($agent, $pdfName, $pdf);
    assertFileJourneyAction($agent, '差し戻す', scrolls: true);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[025 U4] ファイルの名前に空白の無い長い文字が入っても、クライアント担当者・エンジニア・エージェントの狭い画面が横にはみ出さず、名前が最後まで見える', function (string $name) {
    $contract = startFileJourney();
    $year = CarbonImmutable::today()->year;
    $month = "{$year}年2月";
    $heading = "{$month}の稼働報告";
    $engineerPath = "/engineer/contracts/{$contract->id}/work-reports/{$year}-02";
    $formPath = "/engineer/contracts/{$contract->id}/work-report-files/{$year}-02";
    $pdf = WorkReportUploads::pdf();

    $engineer = loginOnFileJourney(DevelopmentEngineerSeeder::ENGINEER_EMAIL);
    assertFileJourneyScreen($engineer, '/engineer', 'ホーム');
    BrowserMemory::forget();
    $engineer->navigate($formPath);
    assertFileJourneyScreen($engineer, $formPath, "{$month}の稼働報告をファイルで提出");
    BrowserUploads::choose($engineer, 'file', $name, $pdf);
    BrowserActions::enter($engineer, ['hours' => '40', 'minutes' => '15']);
    BrowserActions::press($engineer, 'main button:text-is("提出する")');
    assertFileJourneyScreen($engineer, $engineerPath, $heading, notice: "{$month}の稼働報告を提出しました");
    assertFileJourneyNameShown($engineer, $name, 1);

    $contact = loginOnFileJourney(DevelopmentClientSeeder::CLIENT_CONTACT_EMAIL);
    assertFileJourneyScreen($contact, '/client', '稼働報告');
    BrowserActions::press($contact, "main a:text-is(\"{$month}\")");
    $clientPath = '/client/work-reports/'.WorkReport::query()->sole()->id;
    assertFileJourneyScreen($contact, $clientPath, $heading);
    assertFileJourneyNameShown($contact, $name, 1);
    assertFileJourneyDownload($contact, $name, $pdf);
    assertFileJourneyAction($contact, '確認する', scrolls: true);
    BrowserActions::enter($contact, ['comment' => 'ファイルの名前を短くしてください']);
    BrowserActions::press($contact, 'main button:text-is("差し戻す")');
    assertFileJourneyScreen($contact, $clientPath, $heading, notice: "{$month}の稼働報告を差し戻しました");
    $contact->assertDontSee($name);

    // エージェントの画面には、今の提出と履歴の2か所に出る
    $agent = loginOnFileJourney('agent@tulpa.test');
    assertFileJourneyScreen($agent, '/agent', 'ダッシュボード');
    BrowserMemory::forget();
    $agent->navigate("/agent/contracts/{$contract->id}/work-reports/{$year}-02");
    assertFileJourneyScreen($agent, "/agent/contracts/{$contract->id}/work-reports/{$year}-02", $heading);
    assertFileJourneyNameShown($agent, $name, 2);

    // エンジニアの、差し戻された月の画面と、前の提出のファイルが出る提出の画面
    BrowserMemory::forget();
    $engineer->navigate($engineerPath);
    assertFileJourneyScreen($engineer, $engineerPath, $heading);
    assertFileJourneyNameShown($engineer, $name, 1);
    BrowserActions::press($engineer, 'main a:text-is("ファイルの差し替えか、報告の合計だけを直して提出する")');
    assertFileJourneyScreen($engineer, $formPath, "{$month}の稼働報告をファイルで提出");
    assertFileJourneyNameShown($engineer, $name, 1);
})->with([
    '半角の英数字' => [str_repeat('Report2027', 24).'.pdf'],
    '日本語' => [str_repeat('稼働報告書', 48).'.pdf'],
]);
