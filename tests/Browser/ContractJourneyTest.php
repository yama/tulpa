<?php

use App\Enums\ContractPartyType;
use App\Enums\ProjectStatus;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Project;
use Carbon\CarbonImmutable;
use Database\Seeders\DevelopmentEngineerSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserMemory;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\seed;
use function Pest\Laravel\travelTo;

// エージェントの登録からエンジニアの閲覧までを、本物のブラウザで通す（ExecPlan 011 U9。requirements.md「4.2.2」「4.2.3」「5.2.3」、
// access-control-and-roles.md「4」の補足「6.4」）。エージェントは広い画面でクライアント → 案件 → 開発用のエンジニアの
// agent_engineer と agent_client の契約を登録し、エンジニアは別のブラウザ（クッキーを分けた別の画面）の狭い画面で、
// 自分の契約の一覧に agent_engineer の契約だけが出て、詳細に単価と次回更新日が出て、agent_client の契約の URL を直に開くと 404 になることを見る。
// ユーザーとエンジニアは DevelopmentUserSeeder と DevelopmentEngineerSeeder。契約を作る DevelopmentClientSeeder は入れない（一覧の行を
// この流れで作った契約だけにする）。画面を開く前に BrowserMemory::forget() で前の通信のログイン状態をメモリから捨てる（押すときは followOnContractJourney()）。
// 待ちは固定の秒数でなく、見出し・パス・要素の検査（Pest が満たすまで待つ）で取る。画面を移った後は、移った先にしか無い見出しを先に見る
// （前の画面の文字で通らないように）

uses(RefreshDatabase::class);

/** 開発用のエンジニアの、契約の登録の選択欄の表記（ContractDisplay::engineerOptions の「氏名（メールアドレス）」） */
const CONTRACT_JOURNEY_ENGINEER_OPTION = '開発用のエンジニア（'.DevelopmentEngineerSeeder::ENGINEER_EMAIL.'）';

/** 本文の表の行ごとのセルの文字 */
const CONTRACT_JOURNEY_ROWS = '[...document.querySelectorAll("main tbody tr")].map((tr) => [...tr.cells].map((cell) => cell.textContent.trim()))';

/**
 * 詳細の画面の項目（dt）の値（すぐ後の dd）を返す式。項目が無ければ null
 */
function contractJourneyValue(string $term): string
{
    $quoted = json_encode($term, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    return "[...document.querySelectorAll('main dt')].find((dt) => dt.textContent.trim() === {$quoted})?.nextElementSibling.textContent.trim() ?? null";
}

/**
 * 着いた画面を、h1 とパスで確かめ（どちらも満たすまで待つ）、横にはみ出さず、JavaScript のエラーが無く、読みやすいことを見る。
 * h1 を先に見る（パスの * は前の画面にも当たりうるが、見出しは移る前後で必ず違う）
 */
function assertContractJourneyScreen(PendingAwaitablePage $page, string $path, string $heading): void
{
    $page->assertScript('[...document.querySelectorAll("h1")].map((h1) => h1.textContent.trim()).join()', $heading)
        ->assertPathIs($path)
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

/**
 * リンクかボタンを押す。先に前の通信のログイン状態をメモリから捨てる。押す前に、見えていることを確かめる
 * （Pest の click は、当たる要素が無いと失敗せずに待ち続けるので、検査（満たさなければ数秒で落ちる）で先に見る）
 */
function followOnContractJourney(PendingAwaitablePage $page, string $target): void
{
    $page->assertVisible($target);
    BrowserMemory::forget();
    $page->click($target);
}

/**
 * 入力欄に入れ（$fills）、選択欄で選ぶ（$selects。値か表記）。どちらも欄の名前（name）が鍵。入れる前に、その名前の欄が見えていることを
 * 確かめる（fill・select も、当たる欄が無いと失敗せずに待ち続けるので）
 *
 * @param  array<string, string>  $fills
 * @param  array<string, string>  $selects
 */
function enterOnContractJourney(PendingAwaitablePage $page, array $fills, array $selects = []): void
{
    foreach ([...$fills, ...$selects] as $name => $value) {
        $page->assertVisible("[name=\"{$name}\"]");
    }
    foreach ($fills as $name => $value) {
        $page->fill($name, $value);
    }
    foreach ($selects as $name => $value) {
        $page->select($name, $value);
    }
}

/**
 * ログイン画面からログインする
 */
function loginOnContractJourney(PendingAwaitablePage $page, string $email): void
{
    assertContractJourneyScreen($page, '/login', config()->string('app.name'));
    enterOnContractJourney($page, ['email' => $email, 'password' => DevelopmentUserSeeder::PASSWORD]);
    followOnContractJourney($page, 'ログイン');
}

test('[U9-1] エージェントがクライアント → 案件 → agent_engineer と agent_client の契約を登録し、エンジニアの一覧と詳細には agent_engineer の契約だけが出て、agent_client の契約の URL は 404', function () {
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class]);

    // 今日（日本時間）を、来年の1月15日に固定する。年は問わない。今より前の日にすると、ログインのクッキーの期限が過去になり、ブラウザが捨てる
    $year = CarbonImmutable::now('Asia/Tokyo')->year + 1;
    travelTo(CarbonImmutable::create($year, 1, 15, 10, 0, 0, 'Asia/Tokyo'));
    $period = "{$year}年2月1日〜{$year}年4月30日";

    // エージェント（広い画面・明るい表示）
    BrowserMemory::forget();
    $agent = visit('/login')->inLightMode();
    $agent->resize(1280, 800);
    loginOnContractJourney($agent, 'agent@tulpa.test');
    assertContractJourneyScreen($agent, '/agent', 'ダッシュボード');

    followOnContractJourney($agent, 'nav:visible :text-is("クライアント")');
    assertContractJourneyScreen($agent, '/agent/clients', 'クライアント');
    $agent->assertSee('クライアントはまだ登録されていません。');

    followOnContractJourney($agent, 'クライアントを登録する');
    assertContractJourneyScreen($agent, '/agent/clients/create', 'クライアントの登録');
    enterOnContractJourney($agent, ['name' => '株式会社通し', 'address' => '東京都千代田区通し1-1', 'notes' => '社内だけの通しのメモ']);
    followOnContractJourney($agent, '登録する');
    assertContractJourneyScreen($agent, '/agent/clients/*', '株式会社通し');
    $agent->assertPathIs('/agent/clients/'.Client::query()->sole(['id'])->id)
        ->assertSee('クライアントを登録しました。');

    followOnContractJourney($agent, '案件を登録する');
    assertContractJourneyScreen($agent, '/agent/clients/*/projects/create', '株式会社通しの案件の登録');
    enterOnContractJourney($agent, [
        'title' => '通しの基幹システム',
        'description' => '通しの案件の概要',
        'skills' => 'PHP、Laravel',
        'rate_min' => '500000',
        'rate_max' => '900000',
        'location' => '東京都（リモート併用）',
        'utilization_rate' => '100',
    ], ['status' => ProjectStatus::BeforeStart->value]);
    followOnContractJourney($agent, '登録する');
    assertContractJourneyScreen($agent, '/agent/projects/*', '通しの基幹システム');
    $projectPath = '/agent/projects/'.Project::query()->sole(['id'])->id;
    $agent->assertPathIs($projectPath)
        ->assertSee('案件を登録しました。');

    // 同じ案件・エンジニア・期間で、組み合わせだけ違う2つの契約を登録する（重なりの規則は組み合わせごと。project-contract-lifecycle.md「4.3」）
    $registered = [];
    foreach ([
        ContractPartyType::AgentEngineer->value => ['rate' => '600000', 'settlement_min' => '140', 'settlement_max' => '180', 'payment_terms_days' => '30'],
        ContractPartyType::AgentClient->value => ['rate' => '800000', 'settlement_min' => '', 'settlement_max' => '', 'payment_terms_days' => '45'],
    ] as $partyType => $terms) {
        followOnContractJourney($agent, '契約を登録する');
        assertContractJourneyScreen($agent, "{$projectPath}/contracts/create", '通しの基幹システムの契約の登録');
        enterOnContractJourney(
            $agent,
            ['start_date' => "{$year}-02-01", 'end_date' => "{$year}-04-30", ...$terms],
            ['engineer_id' => CONTRACT_JOURNEY_ENGINEER_OPTION, 'contract_party_type' => $partyType],
        );
        followOnContractJourney($agent, '登録する');
        assertContractJourneyScreen($agent, '/agent/contracts/*', '通しの基幹システムの契約（開発用のエンジニア）');
        $agent->assertSee('契約を登録しました。')
            ->assertScript(contractJourneyValue('当事者の組み合わせ'), ContractPartyType::from($partyType)->label())
            ->assertScript(contractJourneyValue('単価（月額・税抜）'), number_format((int) $terms['rate']).'円');

        $contract = Contract::query()->where('contract_party_type', $partyType)->sole(['id']);
        $agent->assertPathIs("/agent/contracts/{$contract->id}");
        $registered[$partyType] = $contract->id;

        followOnContractJourney($agent, '案件の詳細へ戻る');
        assertContractJourneyScreen($agent, $projectPath, '通しの基幹システム');
    }
    // 案件の詳細の契約の表に、2つとも出る（列は 期間・エンジニア・当事者の組み合わせ）
    $agent->assertScript(CONTRACT_JOURNEY_ROWS, [
        [$period, '開発用のエンジニア', ContractPartyType::AgentEngineer->label()],
        [$period, '開発用のエンジニア', ContractPartyType::AgentClient->label()],
    ]);

    // エンジニア（別のブラウザの狭い画面・暗い表示）。クッキーは分かれるが、サーバのメモリにはエージェントのログインが残るので捨てる
    BrowserMemory::forget();
    $engineer = visit('/login')->inDarkMode();
    $engineer->resize(390, 844);
    loginOnContractJourney($engineer, DevelopmentEngineerSeeder::ENGINEER_EMAIL);
    assertContractJourneyScreen($engineer, '/engineer', 'ホーム');

    followOnContractJourney($engineer, 'nav:visible :text-is("契約")');
    assertContractJourneyScreen($engineer, '/engineer/contracts', '契約');
    // 行は agent_engineer の契約の1つだけ（列は 期間・案件・クライアント・当事者の組み合わせ）
    $engineer->assertScript(CONTRACT_JOURNEY_ROWS, [[$period, '通しの基幹システム', '株式会社通し', ContractPartyType::AgentEngineer->label()]])
        ->assertDontSee(ContractPartyType::AgentClient->label())
        ->assertScript("document.querySelectorAll('a[href$=\"/engineer/contracts/{$registered[ContractPartyType::AgentClient->value]}\"]').length", 0);

    followOnContractJourney($engineer, $period);
    assertContractJourneyScreen($engineer, "/engineer/contracts/{$registered[ContractPartyType::AgentEngineer->value]}", '通しの基幹システムの契約');
    $engineer->assertScript(contractJourneyValue('単価（月額・税抜）'), '600,000円')
        ->assertScript(contractJourneyValue('次回更新日'), "{$year}年5月1日")
        ->assertScript(contractJourneyValue('期間'), $period)
        ->assertScript(contractJourneyValue('概要'), '通しの案件の概要')
        ->assertDontSee('800,000円')
        ->assertDontSee('社内だけの通しのメモ')
        ->assertDontSee('東京都千代田区通し1-1');

    BrowserMemory::forget();
    $engineer->navigate("/engineer/contracts/{$registered[ContractPartyType::AgentClient->value]}");
    $engineer->assertPathIs("/engineer/contracts/{$registered[ContractPartyType::AgentClient->value]}")
        ->assertScript('performance.getEntriesByType("navigation")[0].responseStatus', 404)
        ->assertDontSee('通しの基幹システム')
        ->assertDontSee('800,000円');
    PageSmoke::assertClean($engineer);
    Readability::assertClean($engineer);
});
