<?php

use App\Actions\SubmitWorkReport;
use App\Enums\ContractPartyType;
use App\Enums\WorkReportStatus;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Project;
use App\Models\SkillSheet;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserClock;
use Tests\Support\BrowserMemory;
use Tests\Support\DashboardStates;
use Tests\Support\NarrowJourney;
use Tests\Support\RegistrationForm;

// 4つのロールが、幅 375px の画面で、ログインから、入口を通って主な画面まで進む（ExecPlan 039 U6。ui-and-screen-design.md「3」）。
// 着くたびに NarrowJourney::assertScreen() が、見出し・パス・横のはみ出し・JavaScript の誤り・読みやすさを見て、押すたびに
// NarrowJourney::assertAction() が、下部のタブに隠れないことを見る。どれも明るい表示と暗い表示で通す。
// 「今」は 2027-02-12 10:00（DashboardStates::NOW）。規則の細かい場合分けは tests/Feature

uses(RefreshDatabase::class);

const ENTRANCE_WIDTH = 375;

beforeEach(function () {
    RegistrationForm::config();
    BrowserClock::freeze(DashboardStates::NOW);
});

function entranceScreen(PendingAwaitablePage $page, string $path, string $heading): void
{
    NarrowJourney::assertScreen($page, $path, $heading, ENTRANCE_WIDTH);
}

/**
 * ログイン画面から入る。$entry は着く入口のパスと見出し
 *
 * @param  array{string, string}  $entry
 */
function entranceLogin(User $user, array $entry, bool $dark): PendingAwaitablePage
{
    $page = NarrowJourney::open('/login', $dark, ENTRANCE_WIDTH);
    entranceScreen($page, '/login', 'Tulpa');
    BrowserActions::enter($page, ['email' => $user->email, 'password' => 'password']);
    NarrowJourney::press($page, 'ログイン', tabs: false);
    entranceScreen($page, ...$entry);
    $page->assertScript('getComputedStyle(document.documentElement).colorScheme', $dark ? 'dark' : 'light');

    return $page;
}

/** 本文のリンクを押す */
function entranceFollow(PendingAwaitablePage $page, string $label, bool $tabs = true): void
{
    NarrowJourney::press($page, $label, $tabs, 'a');
}

/** 下部のタブの項目を押す */
function entranceTab(PendingAwaitablePage $page, string $label): void
{
    BrowserActions::press($page, "nav.dock :text-is(\"{$label}\")");
}

/** 花子の、2027年1月から4月までの契約（株式会社見本の案件A） */
function entranceContract(Client $client): Contract
{
    return Contract::factory()
        ->for(Project::factory()->for($client)->state(['title' => '案件A']))
        ->for(Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '花子'])))
        ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-04-30']);
}

dataset('entrance-schemes', ['明るい表示' => [false], '暗い表示' => [true]]);

test('[039 U6-1] エージェントは、まとめから初回連絡が未実施の登録者へ移って詳細を開き、戻って確認待ちの報告を開き、下部のタブで一覧へ進める', function (bool $dark) {
    DashboardStates::reports(1);
    DashboardStates::leads(1);
    $lead = EngineerLead::query()->sole();
    $report = WorkReport::query()->sole();

    $page = entranceLogin(User::factory()->agent()->createOne(['name' => '佐藤']), ['/agent', 'ダッシュボード'], $dark);
    entranceFollow($page, '初回連絡が未実施の登録者 1人');
    $page->assertScript('location.hash', '#first-contacts')
        ->assertScript('(({ top, bottom }) => top >= 0 && bottom <= document.querySelector(".dock").getBoundingClientRect().top)(document.querySelector("#first-contacts h2").getBoundingClientRect())');
    entranceFollow($page, '鈴木 次郎');
    entranceScreen($page, "/agent/engineer-leads/{$lead->id}", '鈴木 次郎');

    BrowserMemory::forget();
    $page->back();
    entranceScreen($page, '/agent', 'ダッシュボード');
    entranceFollow($page, '2027年1月');
    entranceScreen($page, "/agent/contracts/{$report->contract_id}/work-reports/2027-01", '2027年1月の稼働報告');
    NarrowJourney::assertAction($page, 'main button', '確認する', tabs: true);

    entranceTab($page, 'クライアント');
    entranceScreen($page, '/agent/clients', 'クライアント');
    $page->assertSee('株式会社見本');
    entranceTab($page, 'エンジニア');
    entranceScreen($page, '/agent/engineers', 'エンジニア');
    $page->assertSee('鈴木 次郎');
})->with('entrance-schemes');

test('[039 U6-2] 何も無い環境のオーナーは、「はじめに」からクライアントを登録し、案件の登録の画面まで進める。氏名が40文字でも、上の帯の「エージェント」を押せる', function (bool $dark) {
    $name = str_repeat('高橋', 20);
    $page = entranceLogin(User::factory()->owner()->createOne(['name' => $name]), ['/agent', 'ダッシュボード'], $dark);
    $page->assertSee('今日は対応不要です')->assertSee('はじめに');
    entranceFollow($page, 'クライアントを登録する');
    entranceScreen($page, '/agent/clients/create', 'クライアントの登録');
    BrowserActions::enter($page, ['name' => '株式会社見本']);
    NarrowJourney::press($page, '登録する', tabs: true);
    $page->assertSee('クライアントを登録しました。');
    $client = Client::query()->sole();
    entranceScreen($page, "/agent/clients/{$client->id}", '株式会社見本');
    entranceFollow($page, '案件を登録する');
    entranceScreen($page, "/agent/clients/{$client->id}/projects/create", '株式会社見本の案件の登録');
    NarrowJourney::assertAction($page, 'main button', '登録する', tabs: true);

    entranceTab($page, 'ダッシュボード');
    entranceScreen($page, '/agent', 'ダッシュボード');
    $page->assertSee('今日は対応不要です')->assertDontSee('はじめに');
    // 氏名は帯の中で切れ、リンクとログアウトは画面の中に残る
    $page->assertScript('document.querySelector("header p:nth-of-type(2)").textContent.trim()', $name);
    NarrowJourney::assertAction($page, 'header button', 'ログアウト', tabs: true);
    NarrowJourney::assertAction($page, 'header a', 'エージェント', tabs: true);
    BrowserActions::press($page, 'header a:text-is("エージェント")');
    entranceScreen($page, '/owner/agents', 'エージェント');
})->with('entrance-schemes');

test('[039 U6-3] 契約のあるエンジニアは、送らずに見える「作業開始」を押して記録し、ホームから契約の詳細へ進める', function (bool $dark) {
    $contract = entranceContract(Client::factory()->createOne(['name' => '株式会社見本']));

    $page = entranceLogin($contract->engineer()->sole()->user()->sole(), ['/engineer', 'ホーム'], $dark);
    $page->assertScript('(({ top, bottom }) => scrollY === 0 && top >= 0 && bottom <= document.querySelector(".dock").getBoundingClientRect().top)([...document.querySelectorAll("main button")].find((button) => button.textContent.trim() === "作業開始").getBoundingClientRect())');
    NarrowJourney::press($page, '作業開始', tabs: true);
    $page->assertSee('作業開始を記録しました（10:00）');
    entranceScreen($page, '/engineer', 'ホーム');
    expect(WorkRecord::query()->sole()->only(['contract_id', 'start_time', 'end_time']))->toBe(['contract_id' => $contract->id, 'start_time' => '10:00:00', 'end_time' => null]);
    NarrowJourney::assertAction($page, 'main button', '作業終了', tabs: true);

    entranceFollow($page, '案件A');
    entranceScreen($page, "/engineer/contracts/{$contract->id}", '案件Aの契約');
    $page->assertSee('支払いサイト');
})->with('entrance-schemes');

test('[039 U6-3] 契約の無いエンジニアは、ホームから下部のタブで「プロフィール」へ進み、スキルシートを登録できる', function (bool $dark) {
    $user = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '花子']))->createOne()->user()->sole();

    $page = entranceLogin($user, ['/engineer', 'ホーム'], $dark);
    $page->assertSee('稼働中の契約がありません。')->assertSee('契約の期間に入ると、ここで作業開始と作業終了を記録できます。');
    entranceTab($page, 'プロフィール');
    entranceScreen($page, '/engineer/profile', 'プロフィール');
    entranceFollow($page, 'スキルシートを登録する');
    entranceScreen($page, '/engineer/profile/skill-sheet/create', 'スキルシートの登録');
    BrowserActions::enter($page, ['skills' => 'PHP 8年、Laravel 5年']);
    NarrowJourney::press($page, '登録する', tabs: true);
    $page->assertSee('スキルシートを登録しました。');
    entranceScreen($page, '/engineer/profile', 'プロフィール');
    expect(SkillSheet::query()->sole()->skills)->toBe('PHP 8年、Laravel 5年');
})->with('entrance-schemes');

test('[039 U6-4] クライアント担当者は、報告が無い間は何が並ぶかの枠を見て、提出された後に開き直すと、詳細を開いて確認できる', function (bool $dark) {
    $client = Client::factory()->createOne(['name' => '株式会社見本']);
    $contract = entranceContract($client);
    $user = User::factory()->clientContact()->createOne(['name' => '田中']);
    ClientContact::factory()->for($client)->for($user)->createOne(['name' => '田中']);

    $page = entranceLogin($user, ['/client', '稼働報告'], $dark);
    $page->assertSee('稼働報告はまだありません。エンジニアが月の稼働報告を提出すると、ここに並びます。');

    // 花子が1月分を提出する
    WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-15', 'start_time' => '09:00:00', 'end_time' => '17:00:00']);
    $january = CarbonImmutable::parse('2027-01-01');
    $report = app(SubmitWorkReport::class)->handle(
        $contract->engineer()->sole(), $contract->id, $january,
        SubmitWorkReport::openedKey(SubmitWorkReport::records($contract->id, $january)), CarbonImmutable::now(),
    );

    BrowserMemory::forget();
    $page->navigate('/client');
    entranceScreen($page, '/client', '稼働報告');
    $page->assertDontSee('稼働報告はまだありません。');
    entranceFollow($page, '2027年1月', tabs: false);
    entranceScreen($page, "/client/work-reports/{$report->id}", '2027年1月の稼働報告');
    NarrowJourney::press($page, '確認する', tabs: false);
    $page->assertDontSee('差し戻す');
    entranceScreen($page, "/client/work-reports/{$report->id}", '2027年1月の稼働報告');
    expect($report->refresh()->status)->toBe(WorkReportStatus::Confirmed);
})->with('entrance-schemes');

// 本当の日付が固定した日を過ぎても、上の通しが落ちないこと（BrowserClock）
test('とうに過ぎた日に固定しても、ログインが続く', function () {
    BrowserClock::freeze('2020-02-12 10:00');
    $page = entranceLogin(User::factory()->agent()->createOne(), ['/agent', 'ダッシュボード'], false);
    entranceTab($page, 'クライアント');
    entranceScreen($page, '/agent/clients', 'クライアント');
});
