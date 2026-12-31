<?php

use App\Enums\ContractPartyType;
use App\Enums\ProjectStatus;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// エンジニア本人の契約の一覧と詳細の画面（ExecPlan 011 U8。requirements.md「5.2.3」、access-control-and-roles.md「3.3」「4」の補足「6.4」、
// project-contract-lifecycle.md「4.3」「4.4」）。Policy そのものは ClientContractPolicyTest。
// テストの名前の先頭の [U8-n] は、ExecPlan の受け入れ条件の [U8] の n 行目

uses(RefreshDatabase::class);

// 契約の開始の前に固定する。開始した契約の詳細には稼働報告へのリンクが足されるので、実際の日付のままだと、日が過ぎたときに落ちる
beforeEach(fn () => travelTo(CarbonImmutable::parse('2026-12-15 10:00')));

/** 開けるロール。RouteAccess の表から作らず直に書く */
const ENGINEER_CONTRACT_SCREEN_ROLES = [UserRole::Engineer];

/** 範囲外のロール */
const ENGINEER_CONTRACT_SCREEN_OTHER_ROLES = [UserRole::Owner, UserRole::Agent, UserRole::ClientContact];

/**
 * ログインするエンジニア（User と Engineer）
 */
function engineerContractScreenEngineer(): Engineer
{
    return Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
}

function engineerContractScreenLogin(Engineer $engineer): void
{
    actingAs($engineer->user()->sole());
}

/**
 * 表の行（本文の枠の中の表の、行ごとのセルの文字。前後の空白を除く）
 *
 * @return list<list<string>>
 */
function engineerContractScreenRows(string $html): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $rows = [];
    foreach ($xpath->query('//main//table//tbody/tr') ?: [] as $row) {
        if (! $row instanceof DOMElement) {
            continue;
        }
        $cells = [];
        foreach ($xpath->query('./td', $row) ?: [] as $cell) {
            $cells[] = trim((string) $cell->nodeValue);
        }
        $rows[] = $cells;
    }

    return $rows;
}

/**
 * 本文の枠の中のリンクの行き先（並び順）
 *
 * @return list<string>
 */
function engineerContractScreenLinks(string $html): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $links = [];
    foreach ((new DOMXPath($document))->query('//main//a') ?: [] as $link) {
        if ($link instanceof DOMElement) {
            $links[] = $link->getAttribute('href');
        }
    }

    return $links;
}

/**
 * 項目の並びの名前と値（本文の枠の中の dl の dt と dd。前後の空白を除く。並び順）
 *
 * @return list<array{string, string}>
 */
function engineerContractScreenItems(string $html): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $items = [];
    foreach ($xpath->query('//main//dt') ?: [] as $term) {
        if (! $term instanceof DOMElement) {
            continue;
        }
        $value = $xpath->query('following-sibling::dd[1]', $term);
        $items[] = [trim((string) $term->nodeValue), trim((string) ($value === false ? '' : $value->item(0)?->nodeValue))];
    }

    return $items;
}

// 足したルートと置き換えたルート（ルート名・契約を渡すか）
dataset('engineer contract routes', [
    '一覧' => ['engineer.contracts.index', false],
    '詳細' => ['engineer.contracts.show', true],
]);

test('[U8-3] 本人の契約の画面は、エンジニアだけが開け、ほかのロールは 403', function (string $name, bool $withContract, UserRole $role) {
    $engineer = engineerContractScreenEngineer();
    $contract = Contract::factory()->for($engineer)->createOne();
    // ほかのロールには、本人の契約の持ち主のユーザーでなく、そのロールのユーザーでログインする
    if ($role === UserRole::Engineer) {
        engineerContractScreenLogin($engineer);
    } else {
        actingAs(User::factory()->createOne(['role' => $role]));
    }

    get(route($name, $withContract ? $contract : []))->assertStatus(in_array($role, ENGINEER_CONTRACT_SCREEN_ROLES, true) ? 200 : 403);
})->with('engineer contract routes')->with(UserRole::cases());

test('[U8-3] 本人の契約の画面を未ログインで開くと、ログイン画面へ送られる', function (string $name, bool $withContract) {
    $contract = Contract::factory()->createOne();

    get(route($name, $withContract ? $contract : []))->assertRedirect('/login');
    get(route('engineer.contracts.show', $contract->id + 1000))->assertRedirect('/login');
})->with('engineer contract routes');

test('[U8-3] 範囲外のロールには、契約の id が有っても無くても、どの組み合わせの契約の詳細も 403（id の有無を漏らさない）', function (ContractPartyType $type, UserRole $role) {
    $contract = Contract::factory()->createOne(['contract_party_type' => $type]);
    actingAs(User::factory()->createOne(['role' => $role]));

    get(route('engineer.contracts.show', $contract))->assertForbidden();
    get(route('engineer.contracts.show', $contract->id + 1000))->assertForbidden();
})->with(ContractPartyType::cases())->with(ENGINEER_CONTRACT_SCREEN_OTHER_ROLES);

test('[U8-3] 本人の agent_client の契約と、ほかのエンジニアの契約の詳細は 404。存在しない契約も 404', function () {
    $engineer = engineerContractScreenEngineer();
    $other = engineerContractScreenEngineer();
    $project = Project::factory()->createOne();
    $ownAgentClient = Contract::factory()->for($project)->for($engineer)->createOne(['contract_party_type' => ContractPartyType::AgentClient]);
    $othersAgentEngineer = Contract::factory()->for($project)->for($other)->createOne(['contract_party_type' => ContractPartyType::AgentEngineer]);
    $othersDirect = Contract::factory()->for($project)->for($other)->createOne(['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    $othersAgentClient = Contract::factory()->for($project)->for($other)->createOne(['contract_party_type' => ContractPartyType::AgentClient]);
    // 本人の契約は開ける（拒否が、組み合わせと持ち主の判定によることを確かめる）
    $ownAgentEngineer = Contract::factory()->for($project)->for($engineer)->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2028-01-01', 'end_date' => '2028-12-31']);
    $ownDirect = Contract::factory()->for($project)->for($engineer)->createOne(['contract_party_type' => ContractPartyType::ClientEngineerDirect, 'start_date' => '2029-01-01', 'end_date' => '2029-12-31']);
    engineerContractScreenLogin($engineer);

    foreach ([$ownAgentClient, $othersAgentEngineer, $othersDirect, $othersAgentClient] as $contract) {
        get(route('engineer.contracts.show', $contract))->assertNotFound();
    }
    get(route('engineer.contracts.show', $ownAgentClient->id + 1000))->assertNotFound();
    get(route('engineer.contracts.show', $ownAgentEngineer))->assertOk();
    get(route('engineer.contracts.show', $ownDirect))->assertOk();
});

test('[U8-3] Engineer の無いエンジニアのロールのユーザーには、どの契約の詳細も 404', function (ContractPartyType $type) {
    $contract = Contract::factory()->createOne(['contract_party_type' => $type]);
    actingAs(User::factory()->engineerRoleOnly()->createOne());

    get(route('engineer.contracts.show', $contract))->assertNotFound();
})->with(ContractPartyType::cases());

test('[U8-3] 詳細は、その契約の view で判定する（Policy が拒否すると、本人の契約でも開けない）', function () {
    $engineer = engineerContractScreenEngineer();
    $denied = Contract::factory()->for($engineer)->createOne(['start_date' => '2027-01-01', 'end_date' => '2027-03-31']);
    $allowed = Contract::factory()->for($engineer)->createOne(['start_date' => '2027-04-01', 'end_date' => '2027-06-30']);
    engineerContractScreenLogin($engineer);

    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'view'
        && ($arguments[0] ?? null) instanceof Model && ($arguments[0])->is($denied) ? false : null);
    get(route('engineer.contracts.show', $denied))->assertForbidden();
    get(route('engineer.contracts.show', $allowed))->assertOk();
});

test('[U8-1] 一覧に、本人の agent_engineer と client_engineer_direct の契約だけが開始日の順に出て、本人の agent_client とほかのエンジニアの契約は出ない', function () {
    $engineer = engineerContractScreenEngineer();
    $other = engineerContractScreenEngineer();
    $firstProject = Project::factory()->for(Client::factory()->state(['name' => '一の会社 <b>株式</b>']))->createOne(['title' => '一の案件 <b>"開発"</b>']);
    $secondProject = Project::factory()->for(Client::factory()->state(['name' => '二の会社']))->createOne(['title' => '二の案件']);
    // 開始日の逆の順に作る（id の順と開始日の順を逆にする）
    $direct = Contract::factory()->for($secondProject)->for($engineer)->createOne(['contract_party_type' => ContractPartyType::ClientEngineerDirect, 'start_date' => '2027-07-01', 'end_date' => '2027-09-30']);
    $agentEngineer = Contract::factory()->for($firstProject)->for($engineer)->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-03-31']);
    // 出ない契約: 本人の agent_client、ほかのエンジニアの3つの組み合わせ（目印の件名の案件）
    $hiddenProject = Project::factory()->for(Client::factory()->state(['name' => '出ない会社']))->createOne(['title' => '出ない案件']);
    $ownAgentClient = Contract::factory()->for($firstProject)->for($engineer)->createOne(['contract_party_type' => ContractPartyType::AgentClient, 'start_date' => '2027-01-01', 'end_date' => '2027-03-31']);
    $hidden = [$ownAgentClient];
    foreach (ContractPartyType::cases() as $type) {
        $hidden[] = Contract::factory()->for($hiddenProject)->for($other)->createOne(['contract_party_type' => $type]);
    }
    engineerContractScreenLogin($engineer);

    $html = (string) get(route('engineer.contracts.index'))->assertOk()->assertSee('<title>契約</title>', false)->getContent();

    PageHeading::assertOne($html, '契約');
    expect(engineerContractScreenRows($html))->toBe([
        ['2027年1月1日〜2027年3月31日', '一の案件 <b>"開発"</b>', '一の会社 <b>株式</b>', ContractPartyType::AgentEngineer->label()],
        ['2027年7月1日〜2027年9月30日', '二の案件', '二の会社', ContractPartyType::ClientEngineerDirect->label()],
    ])
        ->and($html)->not->toContain('<b>')
        ->and($html)->not->toContain('出ない案件')
        ->and($html)->not->toContain('出ない会社')
        ->and($html)->not->toContain(ContractPartyType::AgentClient->label())
        ->and(engineerContractScreenLinks($html))->toBe([
            route('engineer.contracts.show', $agentEngineer),
            route('engineer.contracts.show', $direct),
        ]);
    foreach ($hidden as $contract) {
        expect($html)->not->toContain(route('engineer.contracts.show', $contract));
    }
});

test('[U8-1] 契約が無いエンジニアと、Engineer の無いエンジニアのロールのユーザーには、一覧に空状態の文が出て、表は無い', function (bool $hasEngineer) {
    // ほかのエンジニアの契約と、持ち主の無い組み合わせの契約があっても出ない
    foreach (ContractPartyType::cases() as $type) {
        Contract::factory()->createOne(['contract_party_type' => $type]);
    }
    if ($hasEngineer) {
        engineerContractScreenLogin(engineerContractScreenEngineer());
    } else {
        actingAs(User::factory()->engineerRoleOnly()->createOne());
    }

    get(route('engineer.contracts.index'))->assertOk()
        ->assertSee('契約はまだありません。')
        ->assertDontSee('<table', false);
})->with([
    '契約が無いエンジニア' => [true],
    'Engineer の無いユーザー' => [false],
]);

test('[U8-1] agent_client の契約だけのエンジニアの一覧は、空状態の文が出る', function () {
    $engineer = engineerContractScreenEngineer();
    Contract::factory()->for($engineer)->createOne(['contract_party_type' => ContractPartyType::AgentClient]);
    engineerContractScreenLogin($engineer);

    get(route('engineer.contracts.index'))->assertOk()
        ->assertSee('契約はまだありません。')
        ->assertDontSee('<table', false);
});

test('[U8-2] 本人の契約の詳細に、条件・次回更新日・続きを始められる日と、案件名・クライアント名・概要・必要スキル・勤務地・稼働率が出る', function (ContractPartyType $type) {
    $engineer = engineerContractScreenEngineer();
    $project = Project::factory()->for(Client::factory()->state(['name' => '会社 <b>"株式"</b>']))->createOne([
        'title' => '案件 <b>"開発"</b>',
        'description' => "1行目の概要 & <b>強調</b>\n2行目の概要",
        'skills' => "PHP\nLaravel",
        'location' => '東京都 <b>千代田区</b>',
        'utilization_rate' => 80,
    ]);
    $contract = Contract::factory()->for($project)->for($engineer)->createOne([
        'contract_party_type' => $type,
        'start_date' => '2027-01-01',
        'end_date' => '2027-03-15',
        'rate' => 600000,
        'settlement_min' => 140,
        'settlement_max' => 180,
        'payment_terms_days' => 30,
    ]);
    engineerContractScreenLogin($engineer);

    $html = (string) get(route('engineer.contracts.show', $contract))->assertOk()->getContent();

    PageHeading::assertOne($html, '案件 <b>"開発"</b>の契約');
    expect($html)->toContain('<title>'.e('案件 <b>"開発"</b>の契約').'</title>')
        ->and($html)->not->toContain('<b>')
        ->and($html)->toContain(e("1行目の概要 & <b>強調</b>\n2行目の概要"))
        ->and(engineerContractScreenItems($html))->toBe([
            ['当事者の組み合わせ', $type->label()],
            ['期間', '2027年1月1日〜2027年3月15日'],
            ['単価（月額・税抜）', '600,000円'],
            ['精算幅', '140〜180時間'],
            ['支払いサイト', '30日（月末締め）'],
            ['次回更新日', '2027年3月16日'],
            ['続きを始められる日', '2027年4月1日'],
            ['案件名', '案件 <b>"開発"</b>'],
            ['クライアント', '会社 <b>"株式"</b>'],
            ['概要', "1行目の概要 & <b>強調</b>\n2行目の概要"],
            ['必要スキル', "PHP\nLaravel"],
            ['勤務地', '東京都 <b>千代田区</b>'],
            ['稼働率', '80%'],
        ])
        // 条件の変更・途中終了・修正と、エージェント向けの画面へのリンクは無い
        ->and(engineerContractScreenLinks($html))->toBe([route('engineer.contracts.index')]);
})->with([
    'agent_engineer' => [ContractPartyType::AgentEngineer],
    'client_engineer_direct' => [ContractPartyType::ClientEngineerDirect],
]);

test('[U8-2] 案件の任意の欄が空なら「未登録」と出る', function () {
    $engineer = engineerContractScreenEngineer();
    $project = Project::factory()->createOne(['description' => null, 'skills' => null, 'location' => null, 'utilization_rate' => null]);
    $contract = Contract::factory()->for($project)->for($engineer)->createOne();
    engineerContractScreenLogin($engineer);

    get(route('engineer.contracts.show', $contract))->assertOk()
        ->assertSeeInOrder(['概要', '未登録', '必要スキル', '未登録', '勤務地', '未登録', '稼働率', '未登録']);
});

test('[U8-2] 詳細に、案件の単価レンジ・状態と、クライアントの住所・社内用メモは出ない', function (ProjectStatus $state) {
    $engineer = engineerContractScreenEngineer();
    $client = Client::factory()->createOne(['name' => '出す会社', 'address' => '目印の住所 秘密町1-2-3', 'notes' => '目印の社内用メモ 値引きの交渉中']);
    $project = Project::factory()->for($client)->createOne(['title' => '出す案件', 'rate_min' => 7654321, 'rate_max' => 8765432, 'status' => $state]);
    $contract = Contract::factory()->for($project)->for($engineer)->createOne(['rate' => 500000]);
    engineerContractScreenLogin($engineer);

    $html = (string) get(route('engineer.contracts.show', $contract))->assertOk()
        ->assertSee('出す案件')->assertSee('出す会社')->assertSee('500,000円')
        ->getContent();

    expect($html)->not->toContain('7,654,321')
        ->and($html)->not->toContain('7654321')
        ->and($html)->not->toContain('8,765,432')
        ->and($html)->not->toContain('8765432')
        ->and($html)->not->toContain('単価レンジ')
        ->and($html)->not->toContain('状態')
        ->and($html)->not->toContain($state->label())
        ->and($html)->not->toContain('目印の住所')
        ->and($html)->not->toContain('秘密町')
        ->and($html)->not->toContain('住所')
        ->and($html)->not->toContain('目印の社内用メモ')
        ->and($html)->not->toContain('社内用メモ');
})->with(ProjectStatus::cases());

test('[U8-2] 続きの契約のリンクは engineer.contracts.show を指し、同じ組み合わせの続きだけを出す（agent_client の契約は出ない）', function () {
    $engineer = engineerContractScreenEngineer();
    $project = Project::factory()->createOne();
    $contract = Contract::factory()->for($project)->for($engineer)->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-03-31']);
    // agent_client の後ろの契約は、続きの契約にしない
    $agentClient = Contract::factory()->for($project)->for($engineer)->createOne(['contract_party_type' => ContractPartyType::AgentClient, 'start_date' => '2027-04-01', 'end_date' => '2027-04-30']);
    engineerContractScreenLogin($engineer);

    get(route('engineer.contracts.show', $contract))->assertOk()
        ->assertDontSee('続きの契約')
        ->assertDontSee(route('engineer.contracts.show', $agentClient), false);

    $following = Contract::factory()->for($project)->for($engineer)->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-05-01', 'end_date' => '2027-06-30']);

    $html = (string) get(route('engineer.contracts.show', $contract))->assertOk()
        ->assertSeeInOrder(['続きの契約', '2027年5月1日開始の契約'])
        ->getContent();
    expect(engineerContractScreenLinks($html))->toBe([
        route('engineer.contracts.show', $following),
        route('engineer.contracts.index'),
    ])
        ->and($html)->not->toContain('/agent/');
    // リンクの行き先も本人が開ける
    get(route('engineer.contracts.show', $following))->assertOk();
});

test('[U8-2] 一覧と詳細は、複数の契約があっても関連の読み込みと取り出していない列で例外にならず、users・projects・clients・contracts を全列で読まない', function () {
    // 関連を一度に読み込まないと 2件以上の一覧で遅延読み込みの例外、出す列を取り出していないと列の例外になる（厳格な Eloquent の設定）
    $engineer = engineerContractScreenEngineer();
    $contracts = [];
    foreach (['2027-01-01', '2027-04-01', '2027-07-01'] as $index => $start) {
        $contracts[] = Contract::factory()->for(Project::factory()->for(Client::factory()))->for($engineer)->createOne([
            'contract_party_type' => $index === 1 ? ContractPartyType::ClientEngineerDirect : ContractPartyType::AgentEngineer,
            'start_date' => $start,
            'end_date' => CarbonImmutable::parse($start)->addMonths(3)->subDay()->toDateString(),
        ]);
    }
    // 同じ案件の続きの契約（詳細の続きの契約の問い合わせも確かめる）
    Contract::factory()->for($contracts[0]->project()->sole())->for($engineer)->createOne(['start_date' => '2028-01-01', 'end_date' => '2028-03-31']);
    engineerContractScreenLogin($engineer);

    NarrowSelect::assertNarrow(fn () => get(route('engineer.contracts.index'))->assertOk(), ['contracts', 'projects', 'clients']);
    NarrowSelect::assertNarrow(fn () => get(route('engineer.contracts.show', $contracts[0]))->assertOk()->assertSee('続きの契約'), ['contracts', 'projects', 'clients']);
});
