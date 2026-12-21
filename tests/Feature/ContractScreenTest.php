<?php

use App\Actions\RegisterContract;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Http\Requests\ContractRequest;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\PageHeading;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

// 契約の登録と詳細の画面（ExecPlan 011 U4。requirements.md「4.2.2」、project-contract-lifecycle.md「4.3」「4.4」「7」、
// access-control-and-roles.md「3.1」「3.2」「6.4」）。契約の規則そのものは ContractActionsTest、Policy は ClientContractPolicyTest、
// 欄に結び付かない誤りの部品は ComponentTest

uses(RefreshDatabase::class);

/** 開けるロール。RouteAccess の表から作らず直に書く */
const CONTRACT_SCREEN_ROLES = [UserRole::Owner, UserRole::Agent];

/** 範囲外のロール */
const CONTRACT_SCREEN_OTHER_ROLES = [UserRole::Engineer, UserRole::ClientContact];

/** 比べる列 */
const CONTRACT_SCREEN_COLUMNS = [
    'id', 'project_id', 'engineer_id', 'contract_party_type', 'start_date', 'end_date',
    'rate', 'settlement_min', 'settlement_max', 'payment_terms_days',
];

function contractScreenEditor(UserRole $role = UserRole::Agent): User
{
    return User::factory()->createOne(['role' => $role]);
}

/**
 * 登録の本文（1月1日〜3月31日・単価600000円・精算幅140〜180時間・支払いサイト30日の agent_engineer）
 *
 * @return array<string, string|int|null>
 */
function contractScreenInput(Engineer $engineer): array
{
    return [
        'engineer_id' => (string) $engineer->id,
        'contract_party_type' => 'agent_engineer',
        'start_date' => '2027-01-01',
        'end_date' => '2027-03-31',
        'rate' => '600000',
        'settlement_min' => '140',
        'settlement_max' => '180',
        'payment_terms_days' => '30',
    ];
}

/**
 * 契約の行（比べる列だけ。日付は文字列）
 *
 * @return list<array<string, mixed>>
 */
function contractScreenRows(): array
{
    return array_values(Contract::query()->orderBy('id')->get(CONTRACT_SCREEN_COLUMNS)
        ->map(fn (Contract $contract): array => [
            ...$contract->only(CONTRACT_SCREEN_COLUMNS),
            'start_date' => $contract->start_date->toDateString(),
            'end_date' => $contract->end_date->toDateString(),
        ])
        ->all());
}

/**
 * ルートへ要求を送る（get・post）。get は本文を送らない
 *
 * @param  array<string, mixed>  $data
 * @return TestResponse<Response>
 */
function contractScreenRequest(string $method, string $url, array $data = []): TestResponse
{
    return match ($method) {
        'get' => get($url),
        'post' => post($url, $data),
        default => throw new LogicException("知らないメソッド: {$method}"),
    };
}

/**
 * XPath に当たる最初の要素（無ければ null）
 */
function contractScreenFirstNode(DOMXPath $xpath, string $expression, ?DOMNode $context = null): ?DOMElement
{
    $nodes = $xpath->query($expression, $context);
    $node = $nodes === false ? null : $nodes->item(0);

    return $node instanceof DOMElement ? $node : null;
}

/**
 * 登録のフォームの欄の値（入力欄の value と、選択欄の選んだ値。欄の並びは contractScreenInput と同じ）
 *
 * @return array<string, string>
 */
function contractScreenFieldValues(string $html): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $values = [];
    foreach ($xpath->query('//form//select | //form//input[@type!="hidden"]') ?: [] as $field) {
        if (! $field instanceof DOMElement) {
            continue;
        }
        if ($field->tagName === 'select') {
            $selected = contractScreenFirstNode($xpath, './/option[@selected]', $field);
            $values[$field->getAttribute('name')] = $selected instanceof DOMElement ? $selected->getAttribute('value') : '';
        } else {
            $values[$field->getAttribute('name')] = $field->getAttribute('value');
        }
    }

    return $values;
}

/**
 * 操作を呼ぶと例外にする（入力の検査で止まり、操作を呼ばないことを確かめる）
 */
function forbidRegisterContract(): void
{
    app()->bind(RegisterContract::class, fn () => throw new LogicException('操作を呼んだ'));
}

/**
 * ルートに渡す値（案件のルートは案件、契約のルートは契約）
 */
function contractScreenTarget(string $target, Contract $contract): Model
{
    return $target === 'project' ? $contract->project()->sole() : $contract;
}

/**
 * ルートに渡すものの id
 */
function contractScreenTargetId(string $target, Contract $contract): int
{
    return $target === 'project' ? $contract->project_id : $contract->id;
}

// 足したルートすべて（メソッド・ルート名・ルートに渡すもの）
dataset('contract routes', [
    '登録の画面' => ['get', 'agent.clients.contracts.create', 'project'],
    '登録' => ['post', 'agent.clients.contracts.store', 'project'],
    '詳細' => ['get', 'agent.clients.contracts.show', 'contract'],
]);

test('契約の画面は、オーナーとエージェントだけが開け、ほかのロールは 403', function (string $method, string $name, string $target, UserRole $role) {
    // 既存の契約（2028年）と重ならない期間で登録する
    $contract = Contract::factory()->createOne(['start_date' => '2028-01-01', 'end_date' => '2028-12-31']);
    $before = contractScreenRows();
    actingAs(contractScreenEditor($role));

    $response = contractScreenRequest($method, route($name, contractScreenTarget($target, $contract)), contractScreenInput($contract->engineer()->sole()));

    if (! in_array($role, CONTRACT_SCREEN_ROLES, true)) {
        $response->assertForbidden();
        expect(contractScreenRows())->toBe($before);
    } elseif ($method === 'get') {
        $response->assertOk();
    } else {
        // 登録は、登録した契約の詳細へ移る（ログイン画面へ送られたのではない）
        $saved = Contract::query()->whereKeyNot($contract->id)->sole();
        $response->assertRedirect(route('agent.clients.contracts.show', $saved));
        expect($response->headers->get('Location'))->not->toContain('/login');
    }
})->with('contract routes')->with(UserRole::cases());

test('Policy が拒否すると、オーナーとエージェントでも、どの契約の画面も 403 で、行は増えず変わらない', function (string $method, string $name, string $target, UserRole $role) {
    // ルートのロールの制限とは別に、コントローラーと ContractRequest が Policy を通していることを確かめる
    $contract = Contract::factory()->createOne(['start_date' => '2028-01-01', 'end_date' => '2028-12-31']);
    $before = contractScreenRows();
    Gate::before(fn (): bool => false);
    actingAs(contractScreenEditor($role));

    contractScreenRequest($method, route($name, contractScreenTarget($target, $contract)), contractScreenInput($contract->engineer()->sole()))
        ->assertForbidden();

    expect(contractScreenRows())->toBe($before);
})->with('contract routes')->with(CONTRACT_SCREEN_ROLES);

test('登録は Contract の create、詳細はその契約の view で判定する', function () {
    $contract = Contract::factory()->createOne(['start_date' => '2028-01-01', 'end_date' => '2028-12-31']);
    $other = Contract::factory()->createOne();
    actingAs(contractScreenEditor());

    // その契約の view だけを拒否する: ほかの契約の詳細と登録は通る
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'view' && ($arguments[0] ?? null) instanceof Contract && $arguments[0]->is($contract) ? false : null);
    get(route('agent.clients.contracts.show', $contract))->assertForbidden();
    get(route('agent.clients.contracts.show', $other))->assertOk();
    get(route('agent.clients.contracts.create', $contract->project_id))->assertOk();
});

test('登録は create を拒否すると 403 で、行は増えず、詳細は開ける', function () {
    $contract = Contract::factory()->createOne(['start_date' => '2028-01-01', 'end_date' => '2028-12-31']);
    $before = contractScreenRows();
    actingAs(contractScreenEditor());

    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'create' ? false : null);
    get(route('agent.clients.contracts.create', $contract->project_id))->assertForbidden();
    post(route('agent.clients.contracts.store', $contract->project_id), contractScreenInput($contract->engineer()->sole()))->assertForbidden();

    expect(contractScreenRows())->toBe($before);
    get(route('agent.clients.contracts.show', $contract))->assertOk();
});

test('契約の画面を未ログインで開くと、ログイン画面へ送られ、行は増えず変わらない', function (string $method, string $name, string $target) {
    $contract = Contract::factory()->createOne(['start_date' => '2028-01-01', 'end_date' => '2028-12-31']);
    $before = contractScreenRows();

    contractScreenRequest($method, route($name, contractScreenTarget($target, $contract)), contractScreenInput($contract->engineer()->sole()))
        ->assertRedirect('/login');

    expect(contractScreenRows())->toBe($before);
})->with('contract routes');

test('範囲外のロールには、案件・契約の id が有っても無くても 403 で、行は増えず変わらない（id の有無を漏らさない）', function (string $method, string $name, string $target, UserRole $role) {
    // ロールの制限が、ルートのモデルの結び付けより先にかかる（bootstrap/app.php のミドルウェアの優先順。access-control-and-roles.md「6.4」）
    $contract = Contract::factory()->createOne(['start_date' => '2028-01-01', 'end_date' => '2028-12-31']);
    $input = contractScreenInput($contract->engineer()->sole());
    $before = contractScreenRows();
    actingAs(contractScreenEditor($role));

    contractScreenRequest($method, route($name, contractScreenTarget($target, $contract)), $input)->assertForbidden();
    contractScreenRequest($method, route($name, contractScreenTargetId($target, $contract) + 1000), $input)->assertForbidden();

    expect(contractScreenRows())->toBe($before);
})->with('contract routes')->with(CONTRACT_SCREEN_OTHER_ROLES);

test('存在しない案件・契約の画面は、オーナーとエージェントには 404 で、行は増えず変わらない', function (string $method, string $name, string $target, UserRole $role) {
    $contract = Contract::factory()->createOne(['start_date' => '2028-01-01', 'end_date' => '2028-12-31']);
    $before = contractScreenRows();
    actingAs(contractScreenEditor($role));

    contractScreenRequest($method, route($name, contractScreenTargetId($target, $contract) + 1000), contractScreenInput($contract->engineer()->sole()))
        ->assertNotFound();

    expect(contractScreenRows())->toBe($before);
})->with('contract routes')->with(CONTRACT_SCREEN_ROLES);

test('存在しない案件・契約の画面を未ログインで開くと、ログイン画面へ送られる', function (string $method, string $name, string $target) {
    $contract = Contract::factory()->createOne();

    contractScreenRequest($method, route($name, contractScreenTargetId($target, $contract) + 1000), contractScreenInput($contract->engineer()->sole()))
        ->assertRedirect('/login');
})->with('contract routes');

test('案件の詳細から登録すると、その案件に結ばれ、詳細へ移って通知表示と全項目と2つの日が出て、案件とクライアントの詳細の一覧に出る', function (UserRole $role) {
    $client = Client::factory()->createOne(['name' => '株式会社<b>テスト</b>']);
    $project = Project::factory()->for($client)->createOne(['title' => '基幹<b>"システム" & 刷新</b>']);
    $otherProject = Project::factory()->createOne();
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '山田 <b>太郎</b>']))->createOne();
    actingAs(contractScreenEditor($role));

    // 案件の詳細に登録へのリンクがある
    get(route('agent.clients.projects.show', $project))->assertOk()
        ->assertSee('href="'.route('agent.clients.contracts.create', $project).'"', false)
        ->assertSee('契約はまだ登録されていません。');

    // 本文の project_id（別の案件）は使わない
    $response = post(route('agent.clients.contracts.store', $project), [...contractScreenInput($engineer), 'project_id' => $otherProject->id]);

    $contract = Contract::query()->sole();
    $response->assertRedirect(route('agent.clients.contracts.show', $contract));
    expect(contractScreenRows())->toBe([[
        'id' => $contract->id,
        'project_id' => $project->id,
        'engineer_id' => $engineer->id,
        'contract_party_type' => ContractPartyType::AgentEngineer,
        'start_date' => '2027-01-01',
        'end_date' => '2027-03-31',
        'rate' => 600000,
        'settlement_min' => 140,
        'settlement_max' => 180,
        'payment_terms_days' => 30,
    ]]);

    $show = get(route('agent.clients.contracts.show', $contract))->assertOk()
        ->assertSee('<p role="status" class="alert alert-success">契約を登録しました。</p>', false)
        ->assertSeeInOrder([
            '案件', e($project->title),
            'クライアント', e($client->name),
            'エンジニア', e('山田 <b>太郎</b>'),
            '当事者の組み合わせ', 'エージェント-エンジニア間の契約条件',
            '期間', '2027年1月1日〜2027年3月31日',
            '単価（月額・税抜）', '600,000円',
            '精算幅', '140〜180時間',
            '支払いサイト', '30日（月末締め）',
            '次回更新日', '2027年4月1日',
            '続きを始められる日', '2027年4月1日',
        ], false)
        ->assertSee('href="'.route('agent.clients.projects.show', $project).'"', false)
        ->assertSee('href="'.route('agent.clients.show', $client).'"', false)
        ->assertDontSee('続きの契約');
    PageHeading::assertOne((string) $show->getContent(), $project->title.'の契約（山田 <b>太郎</b>）');
    expect((string) $show->getContent())->not->toContain('<b>');

    // 通知は1回だけ
    get(route('agent.clients.contracts.show', $contract))->assertOk()->assertDontSee('role="status"', false);

    $row = '#<td><a href="'.preg_quote(route('agent.clients.contracts.show', $contract), '#').'" class="link">2027年1月1日〜2027年3月31日</a>\s*</td>\s*';
    expect((string) get(route('agent.clients.projects.show', $project))->assertOk()->getContent())
        ->toMatch($row.'<td>'.preg_quote(e('山田 <b>太郎</b>'), '#').'</td>\s*<td>エージェント-エンジニア間の契約条件</td>#');
    expect((string) get(route('agent.clients.show', $client))->assertOk()->getContent())
        ->toMatch($row.'<td>'.preg_quote(e($project->title), '#').'</td>\s*<td>'.preg_quote(e('山田 <b>太郎</b>'), '#').'</td>\s*<td>エージェント-エンジニア間の契約条件</td>#');

    // ほかの案件・クライアントの一覧には出ない
    get(route('agent.clients.projects.show', $otherProject))->assertOk()
        ->assertDontSee(route('agent.clients.contracts.show', $contract), false)
        ->assertSee('契約はまだ登録されていません。');
    get(route('agent.clients.show', $otherProject->client_id))->assertOk()
        ->assertDontSee(route('agent.clients.contracts.show', $contract), false)
        ->assertSee('契約はまだ登録されていません。');
})->with(CONTRACT_SCREEN_ROLES);

test('当事者の組み合わせは3つとも同じ画面で登録でき、表記は設計メモの意味の列', function (ContractPartyType $type, string $label) {
    $project = Project::factory()->createOne();
    $engineer = Engineer::factory()->createOne();
    actingAs(contractScreenEditor());

    post(route('agent.clients.contracts.store', $project), [...contractScreenInput($engineer), 'contract_party_type' => $type->value])
        ->assertSessionHasNoErrors();

    $contract = Contract::query()->sole();
    expect($contract->contract_party_type)->toBe($type)
        ->and($type->label())->toBe($label);
    get(route('agent.clients.contracts.show', $contract))->assertOk()->assertSeeInOrder(['当事者の組み合わせ', $label]);
})->with([
    'agent_client' => [ContractPartyType::AgentClient, 'エージェント-クライアント間の契約条件'],
    'agent_engineer' => [ContractPartyType::AgentEngineer, 'エージェント-エンジニア間の契約条件'],
    'client_engineer_direct' => [ContractPartyType::ClientEngineerDirect, 'クライアント-エンジニア間の直接契約条件'],
]);

test('月の途中で終わる契約は、次回更新日が翌日、続きを始められる日が翌月1日。同じ組み合わせの後ろの契約があると、その開始日とリンクが出る', function () {
    $project = Project::factory()->createOne();
    $engineer = Engineer::factory()->createOne();
    $contract = Contract::factory()->for($project)->for($engineer)->createOne(['start_date' => '2027-01-01', 'end_date' => '2027-03-15']);
    actingAs(contractScreenEditor());

    get(route('agent.clients.contracts.show', $contract))->assertOk()
        ->assertSeeInOrder(['次回更新日', '2027年3月16日', '続きを始められる日', '2027年4月1日'])
        ->assertDontSee('続きの契約');

    // 組み合わせの違う契約・ほかのエンジニア・ほかの案件の契約と、前の契約は、続きの契約にしない
    Contract::factory()->for($project)->for($engineer)->createOne(['contract_party_type' => ContractPartyType::AgentClient, 'start_date' => '2027-04-01', 'end_date' => '2027-04-30']);
    Contract::factory()->for($project)->createOne(['start_date' => '2027-04-01', 'end_date' => '2027-04-30']);
    Contract::factory()->for($engineer)->createOne(['start_date' => '2027-04-01', 'end_date' => '2027-04-30']);
    Contract::factory()->for($project)->for($engineer)->createOne(['start_date' => '2026-10-01', 'end_date' => '2026-12-31']);
    get(route('agent.clients.contracts.show', $contract))->assertOk()->assertDontSee('続きの契約');

    // 後ろの契約が2つあれば、最初の1つ
    $later = Contract::factory()->for($project)->for($engineer)->createOne(['start_date' => '2027-08-01', 'end_date' => '2027-12-31']);
    $following = Contract::factory()->for($project)->for($engineer)->createOne(['start_date' => '2027-05-01', 'end_date' => '2027-06-30']);

    get(route('agent.clients.contracts.show', $contract))->assertOk()
        ->assertSeeInOrder([
            '次回更新日', '2027年3月16日',
            '続きを始められる日', '2027年4月1日',
            '続きの契約', '<a href="'.route('agent.clients.contracts.show', $following).'" class="link">2027年5月1日開始の契約</a>',
        ], false)
        ->assertDontSee(route('agent.clients.contracts.show', $later), false);
});

test('次回更新日と続きを始められる日は、終了日の翌日と、終了日の翌月の1日', function (string $end, string $renewal, string $following) {
    $contract = Contract::factory()->makeOne(['start_date' => '2027-01-01', 'end_date' => $end]);

    expect($contract->nextRenewalDate()->toDateString())->toBe($renewal)
        ->and($contract->earliestFollowingStartDate()->toDateString())->toBe($following)
        // 計算で終了日を書き換えない
        ->and($contract->end_date->toDateString())->toBe($end);
})->with([
    '月末' => ['2027-03-31', '2027-04-01', '2027-04-01'],
    '月の途中' => ['2027-03-15', '2027-03-16', '2027-04-01'],
    '月の1日' => ['2027-03-01', '2027-03-02', '2027-04-01'],
    '月末の前日' => ['2027-03-30', '2027-03-31', '2027-04-01'],
    '1月31日（翌月が短い）' => ['2027-01-31', '2027-02-01', '2027-02-01'],
    '1月30日（翌月が短い）' => ['2027-01-30', '2027-01-31', '2027-02-01'],
    'うるう年の2月28日' => ['2028-02-28', '2028-02-29', '2028-03-01'],
    'うるう年の2月29日' => ['2028-02-29', '2028-03-01', '2028-03-01'],
    '年末' => ['2027-12-31', '2028-01-01', '2028-01-01'],
    '12月15日' => ['2027-12-15', '2027-12-16', '2028-01-01'],
]);

test('精算幅の無い契約は「なし（固定の月額）」、支払いサイト0日は月末払いと出る', function () {
    $contract = Contract::factory()->createOne(['settlement_min' => null, 'settlement_max' => null, 'payment_terms_days' => 0]);
    actingAs(contractScreenEditor());

    get(route('agent.clients.contracts.show', $contract))->assertOk()
        ->assertSeeInOrder(['精算幅', 'なし（固定の月額）', '支払いサイト', '0日（月末締め・月末払い）']);
});

test('規則に反した登録は、操作の例外の文が出て、入力が残り、契約の行の数が変わらない', function (array $input, string $message) {
    /** @var array<string, string> $input */
    $project = Project::factory()->createOne();
    $engineer = Engineer::factory()->createOne();
    // 1月1日〜3月15日の契約がある
    Contract::factory()->for($project)->for($engineer)->createOne(['start_date' => '2027-01-01', 'end_date' => '2027-03-15']);
    $before = contractScreenRows();
    actingAs(contractScreenEditor());

    $response = from(route('agent.clients.contracts.create', $project))->followingRedirects()
        ->post(route('agent.clients.contracts.store', $project), [...contractScreenInput($engineer), ...$input]);

    $response->assertOk()
        ->assertSee('<p id="error-'.ContractRequest::RULE_ERROR.'" role="alert" class="alert alert-error">'.e($message).'</p>', false);
    expect(contractScreenFieldValues((string) $response->getContent()))->toBe([...contractScreenInput($engineer), ...$input])
        ->and(contractScreenRows())->toBe($before);
})->with([
    '同じ組み合わせの3月20日開始（同じ月に掛かる）' => [
        ['start_date' => '2027-03-20', 'end_date' => '2027-06-30'],
        '同じ案件・エンジニア・当事者の組み合わせの別の契約と、同じ月に掛かります。1つの月に掛けられる契約は、組み合わせごとに1つです。',
    ],
    '期間が重なる' => [
        ['start_date' => '2027-03-01', 'end_date' => '2027-06-30'],
        '同じ案件・エンジニア・当事者の組み合わせで、期間の重なる契約があります。',
    ],
    '単価0円' => [['start_date' => '2027-05-01', 'end_date' => '2027-06-30', 'rate' => '0'], '単価は1円以上にしてください。'],
    '単価が負' => [['start_date' => '2027-05-01', 'end_date' => '2027-06-30', 'rate' => '-1'], '単価は1円以上にしてください。'],
    '終了日が開始日より前' => [['start_date' => '2027-06-30', 'end_date' => '2027-05-01'], '終了日が開始日より前です。終了日は開始日以降の日にしてください。'],
    '精算幅の片方だけ' => [['start_date' => '2027-05-01', 'end_date' => '2027-06-30', 'settlement_max' => ''], '精算幅は、下限と上限の両方を入れるか、両方とも空にしてください。'],
    '精算幅の下限が上限より大きい' => [['start_date' => '2027-05-01', 'end_date' => '2027-06-30', 'settlement_min' => '181'], '精算幅の下限は上限以下にしてください。'],
    '精算幅が負' => [['start_date' => '2027-05-01', 'end_date' => '2027-06-30', 'settlement_min' => '-1'], '精算幅は0時間以上にしてください。'],
    '支払いサイトが負' => [['start_date' => '2027-05-01', 'end_date' => '2027-06-30', 'payment_terms_days' => '-1'], '支払いサイトは0日以上にしてください。'],
]);

test('同じ組み合わせの3月15日終了の契約の後でも、4月1日からは登録できる', function () {
    $project = Project::factory()->createOne();
    $engineer = Engineer::factory()->createOne();
    Contract::factory()->for($project)->for($engineer)->createOne(['start_date' => '2027-01-01', 'end_date' => '2027-03-15']);
    actingAs(contractScreenEditor());

    post(route('agent.clients.contracts.store', $project), [...contractScreenInput($engineer), 'start_date' => '2027-04-01', 'end_date' => '2027-06-30'])
        ->assertSessionHasNoErrors();

    expect(Contract::query()->count())->toBe(2);
});

// 誤りの入力（欄・値・誤りの文）。型と列の上限は入力の検査で止め、操作を呼ばない
dataset('invalid contract input', [
    '単価が 4294967296' => ['rate', '4294967296', '単価は 4294967295 以下で入力してください。'],
    '単価が数でない' => ['rate', 'abc', '単価は整数で入力してください。'],
    '単価が小数' => ['rate', '600000.5', '単価は整数で入力してください。'],
    '単価が空' => ['rate', '', '単価を入力してください。'],
    '精算幅の下限が 65536' => ['settlement_min', '65536', '精算幅の下限は 65535 以下で入力してください。'],
    '精算幅の上限が 65536' => ['settlement_max', '65536', '精算幅の上限は 65535 以下で入力してください。'],
    '精算幅の下限が数でない' => ['settlement_min', '百四十', '精算幅の下限は整数で入力してください。'],
    '精算幅の上限が数でない' => ['settlement_max', 'abc', '精算幅の上限は整数で入力してください。'],
    '支払いサイトが 65536' => ['payment_terms_days', '65536', '支払いサイトは 65535 以下で入力してください。'],
    '支払いサイトが数でない' => ['payment_terms_days', 'abc', '支払いサイトは整数で入力してください。'],
    '支払いサイトが空' => ['payment_terms_days', '', '支払いサイトを入力してください。'],
    '開始日が空' => ['start_date', '', '開始日を入力してください。'],
    '開始日が日付でない' => ['start_date', 'abc', '開始日は日付（例: 2027-04-01）で入力してください。'],
    '開始日が無い日（2月30日）' => ['start_date', '2027-02-30', '開始日は日付（例: 2027-04-01）で入力してください。'],
    '終了日が別の形' => ['end_date', '2027/03/31', '終了日は日付（例: 2027-04-01）で入力してください。'],
    '終了日が5桁の年' => ['end_date', '10000-01-01', '終了日は日付（例: 2027-04-01）で入力してください。'],
    'エンジニアが空' => ['engineer_id', '', 'エンジニアを選んでください。'],
    'エンジニアが存在しない' => ['engineer_id', '999999', 'エンジニアは選択肢から選んでください。'],
    'エンジニアが数でない' => ['engineer_id', 'abc', 'エンジニアは整数で入力してください。'],
    '当事者の組み合わせが空' => ['contract_party_type', '', '当事者の組み合わせを選んでください。'],
    '当事者の組み合わせが3つ以外' => ['contract_party_type', 'other', '当事者の組み合わせは選択肢から選んでください。'],
]);

test('誤りの入力で登録すると、日本語の誤りの文が欄に付き、操作を呼ばず、行は増えない', function (string $field, string $value, string $message) {
    $project = Project::factory()->createOne();
    $engineer = Engineer::factory()->createOne();
    actingAs(contractScreenEditor());
    forbidRegisterContract();

    $response = from(route('agent.clients.contracts.create', $project))->followingRedirects()
        ->post(route('agent.clients.contracts.store', $project), [...contractScreenInput($engineer), $field => $value]);

    $response->assertOk()->assertSee($message);
    expect((string) $response->getContent())->toContain('aria-invalid="true" aria-describedby="error-'.$field.'"')
        ->and(Contract::query()->count())->toBe(0);
})->with('invalid contract input');

test('精算幅の欄のキーを本文から省くと、誤りの文が出て、操作を呼ばず、行は増えない', function (string $field, string $message) {
    $project = Project::factory()->createOne();
    $engineer = Engineer::factory()->createOne();
    $input = contractScreenInput($engineer);
    unset($input[$field]);
    actingAs(contractScreenEditor());
    forbidRegisterContract();

    from(route('agent.clients.contracts.create', $project))->followingRedirects()
        ->post(route('agent.clients.contracts.store', $project), $input)
        ->assertOk()->assertSee($message);

    expect(Contract::query()->count())->toBe(0);
})->with([
    '精算幅の下限' => ['settlement_min', '精算幅の下限の欄がありません。'],
    '精算幅の上限' => ['settlement_max', '精算幅の上限の欄がありません。'],
]);

test('境界の値は登録できる', function (array $input, array $saved) {
    /** @var array<string, string> $input */
    /** @var array<string, mixed> $saved */
    $project = Project::factory()->createOne();
    $engineer = Engineer::factory()->createOne();
    actingAs(contractScreenEditor());

    post(route('agent.clients.contracts.store', $project), [...contractScreenInput($engineer), ...$input])
        ->assertSessionHasNoErrors()->assertRedirect();

    expect(Contract::query()->sole()->only(array_keys($saved)))->toBe($saved);
})->with([
    '単価 4294967295' => [['rate' => '4294967295'], ['rate' => 4294967295]],
    '単価1円' => [['rate' => '1'], ['rate' => 1]],
    '支払いサイト 65535' => [['payment_terms_days' => '65535'], ['payment_terms_days' => 65535]],
    '支払いサイト0日' => [['payment_terms_days' => '0'], ['payment_terms_days' => 0]],
    '精算幅 65535' => [['settlement_min' => '65535', 'settlement_max' => '65535'], ['settlement_min' => 65535, 'settlement_max' => 65535]],
    '精算幅0時間' => [['settlement_min' => '0', 'settlement_max' => '0'], ['settlement_min' => 0, 'settlement_max' => 0]],
    '精算幅の無い固定の月額' => [['settlement_min' => '', 'settlement_max' => ''], ['settlement_min' => null, 'settlement_max' => null]],
    '1日だけの期間' => [['start_date' => '2027-05-15', 'end_date' => '2027-05-15'], ['rate' => 600000]],
]);

test('エンジニアが1人もいないと、登録の画面にその旨が出て form が無い。送っても誤りの文が出て、契約は増えない', function () {
    $project = Project::factory()->createOne();
    actingAs(contractScreenEditor());
    forbidRegisterContract();

    $html = (string) get(route('agent.clients.contracts.create', $project))->assertOk()
        ->assertSee('契約を登録できるエンジニアがいません。')
        ->getContent();
    expect($html)->not->toContain('action="'.route('agent.clients.contracts.store', $project).'"')
        ->and(substr_count($html, '<form'))->toBe(1); // ログアウトのフォームだけ

    // 存在しないエンジニアの id を送る・エンジニアを空で送る
    foreach (['999' => 'エンジニアは選択肢から選んでください。', '' => 'エンジニアを選んでください。'] as $id => $message) {
        $input = [...contractScreenInput(Engineer::factory()->makeOne(['id' => 1])), 'engineer_id' => (string) $id];
        from(route('agent.clients.contracts.create', $project))->followingRedirects()
            ->post(route('agent.clients.contracts.store', $project), $input)
            ->assertOk()
            ->assertSee('契約を登録できるエンジニアがいません。')
            ->assertSee('<p id="error-engineer_id" role="alert" class="alert alert-error">'.$message.'</p>', false);
    }

    expect(Contract::query()->count())->toBe(0);
});

test('登録の画面は、全エンジニアを氏名とメールアドレスで選べ、エンジニアも組み合わせも選んでいない', function () {
    $project = Project::factory()->for(Client::factory()->state(['name' => '株式会社選択']))->createOne(['title' => '選択の案件']);
    $first = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '佐藤 一郎', 'email' => 'ichiro@example.com']))->createOne();
    $second = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '<b>鈴木</b>', 'email' => 'suzuki@example.com']))->createOne();
    actingAs(contractScreenEditor());

    $response = get(route('agent.clients.contracts.create', $project))->assertOk()
        ->assertSee('クライアント: 株式会社選択')
        ->assertSeeInOrder([
            '<option value="" selected>選んでください</option>',
            '<option value="'.$first->id.'" >佐藤 一郎（ichiro@example.com）</option>',
            '<option value="'.$second->id.'" >'.e('<b>鈴木</b>').'（suzuki@example.com）</option>',
            '<option value="" selected>選んでください</option>',
            '<option value="agent_client" >エージェント-クライアント間の契約条件</option>',
            '<option value="agent_engineer" >エージェント-エンジニア間の契約条件</option>',
            '<option value="client_engineer_direct" >クライアント-エンジニア間の直接契約条件</option>',
        ], false)
        ->assertSee('href="'.route('agent.clients.projects.show', $project).'"', false);
    PageHeading::assertOne((string) $response->getContent(), '選択の案件の契約の登録');
    expect((string) $response->getContent())->not->toContain('<b>');
});

test('登録の画面の入力欄の上限は、ContractRequest の定数と同じ', function () {
    $project = Project::factory()->createOne();
    Engineer::factory()->createOne();
    actingAs(contractScreenEditor());

    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get(route('agent.clients.contracts.create', $project))->assertOk()->getContent(), LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $max = [];
    foreach (['rate', 'settlement_min', 'settlement_max', 'payment_terms_days'] as $field) {
        $input = contractScreenFirstNode($xpath, '//input[@name="'.$field.'"]');
        $max[$field] = $input instanceof DOMElement ? $input->getAttribute('max') : null;
    }
    $types = [];
    foreach (['start_date', 'end_date'] as $field) {
        $input = contractScreenFirstNode($xpath, '//input[@name="'.$field.'"]');
        $types[$field] = $input instanceof DOMElement ? $input->getAttribute('type') : null;
    }

    expect($max)->toBe([
        'rate' => (string) ContractRequest::RATE_MAX,
        'settlement_min' => (string) ContractRequest::SMALL_MAX,
        'settlement_max' => (string) ContractRequest::SMALL_MAX,
        'payment_terms_days' => (string) ContractRequest::SMALL_MAX,
    ])->and($types)->toBe(['start_date' => 'date', 'end_date' => 'date']);
});

test('登録の画面は、CSRF のトークンを付けて、その案件の登録のルートへ POST で送るフォームを出す', function () {
    $project = Project::factory()->createOne();
    Engineer::factory()->createOne();
    actingAs(contractScreenEditor());
    $action = route('agent.clients.contracts.store', $project);

    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get(route('agent.clients.contracts.create', $project))->assertOk()->getContent(), LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $forms = $xpath->query('//form[@method="POST"][@action="'.$action.'"]');
    expect($forms === false ? 0 : $forms->length)->toBe(1);
    $inputs = [];
    foreach ($xpath->query('//form[@action="'.$action.'"]//input[@type="hidden"]') ?: [] as $input) {
        if ($input instanceof DOMElement) {
            $inputs[$input->getAttribute('name')] = $input->getAttribute('value');
        }
    }

    // project_id を隠し入力で送らない（ルートで決まる）
    expect($inputs)->toBe(['_token' => session()->token()]);
});

test('登録で、本文の id・日時は使わない', function () {
    $project = Project::factory()->createOne();
    $engineer = Engineer::factory()->createOne();
    $other = Contract::factory()->createOne(['start_date' => '2028-01-01', 'end_date' => '2028-12-31', 'rate' => 500000]);
    $otherBefore = contractScreenRows();
    actingAs(contractScreenEditor());

    post(route('agent.clients.contracts.store', $project), [...contractScreenInput($engineer), 'id' => $other->id, 'created_at' => '2000-01-01 00:00:00'])
        ->assertRedirect();

    $created = Contract::query()->whereKeyNot($other->id)->sole();
    expect($created->created_at?->year)->not->toBe(2000)
        ->and($created->project_id)->toBe($project->id)
        ->and(array_values(array_filter(contractScreenRows(), fn (array $row): bool => $row['id'] === $other->id)))->toBe($otherBefore);
});

test('ContractRequest を、案件だけを結び付けるルートの外で使うと、登録の判定に落とさず例外にする', function (string $uri) {
    Route::post($uri, fn (ContractRequest $request): string => 'ok')->middleware(['web', 'auth']);
    actingAs(contractScreenEditor());
    $contract = Contract::factory()->createOne();

    $response = post(str_replace(['{project}', '{contract}'], [(string) $contract->project_id, (string) $contract->id], $uri), contractScreenInput($contract->engineer()->sole()));

    $response->assertInternalServerError();
    expect($response->exception)->toBeInstanceOf(LogicException::class)
        ->and($response->exception?->getMessage())->toBe('ContractRequest を、案件だけを結び付けるルートの外で使っている');
})->with([
    '{project} が文字列のまま' => ['/contract-request-probe/{project}'],
    '{project} と {contract} が文字列のまま' => ['/contract-request-probe/{project}/{contract}'],
    'どちらも無い' => ['/contract-request-probe-none'],
]);

test('案件とクライアントの詳細の契約の一覧は、エンジニアの違う複数の契約を開始日の順に出し、関連の読み込みで例外にならない', function (UserRole $role) {
    // 関連を一度に読み込まないと、2件以上の一覧で遅延読み込みの例外になる（厳格な Eloquent の設定。U4 の独立レビューの推奨）
    $client = Client::factory()->createOne();
    $project = Project::factory()->for($client)->createOne(['title' => '並びの案件']);
    $names = ['3人目 七月', '2人目 四月', '1人目 一月'];
    $periods = [['2027-07-01', '2027-09-30'], ['2027-04-01', '2027-06-30'], ['2027-01-01', '2027-03-31']];
    // 開始日の逆の順に作る（id の順と開始日の順を逆にする）
    foreach ($names as $index => $name) {
        $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => $name]))->createOne();
        Contract::factory()->for($project)->for($engineer)->createOne(['start_date' => $periods[$index][0], 'end_date' => $periods[$index][1]]);
    }
    actingAs(contractScreenEditor($role));

    $expected = [
        '2027年1月1日〜2027年3月31日', '1人目 一月',
        '2027年4月1日〜2027年6月30日', '2人目 四月',
        '2027年7月1日〜2027年9月30日', '3人目 七月',
    ];
    get(route('agent.clients.projects.show', $project))->assertOk()->assertSeeInOrder($expected);
    get(route('agent.clients.show', $client))->assertOk()->assertSeeInOrder([
        '2027年1月1日〜2027年3月31日', '並びの案件', '1人目 一月',
        '2027年4月1日〜2027年6月30日', '並びの案件', '2人目 四月',
        '2027年7月1日〜2027年9月30日', '並びの案件', '3人目 七月',
    ]);
})->with(CONTRACT_SCREEN_ROLES);
