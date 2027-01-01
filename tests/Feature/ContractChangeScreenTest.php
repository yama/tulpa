<?php

use App\Actions\ChangeContractTerms;
use App\Actions\EndContractEarly;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Http\Requests\ContractEarlyEndRequest;
use App\Http\Requests\ContractRequest;
use App\Http\Requests\ContractTermsRequest;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\View\Notice;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OpenedRows;
use Tests\Support\PageHeading;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\put;

// 契約の条件の変更と途中終了の画面（ExecPlan 011 U5。project-contract-lifecycle.md「4.3」「6.4」、
// access-control-and-roles.md「3.1」「3.2」「6.4」）。契約の規則そのものは ContractActionsTest、Policy は ClientContractPolicyTest

uses(RefreshDatabase::class);

/** 開けるロール。RouteAccess の表から作らず直に書く */
const CONTRACT_CHANGE_ROLES = [UserRole::Owner, UserRole::Agent];

/** 範囲外のロール */
const CONTRACT_CHANGE_OTHER_ROLES = [UserRole::Engineer, UserRole::ClientContact];

/** 比べる列 */
const CONTRACT_CHANGE_COLUMNS = [
    'id', 'project_id', 'engineer_id', 'contract_party_type', 'start_date', 'end_date',
    'rate', 'settlement_min', 'settlement_max', 'payment_terms_days',
];

/** 条件の変更の本文（4月1日から、終了日12月31日・単価650000円・精算幅150〜190時間・支払いサイト45日） */
const CONTRACT_TERMS_INPUT = [
    'start_date' => '2027-04-01',
    'end_date' => '2027-12-31',
    'rate' => '650000',
    'settlement_min' => '150',
    'settlement_max' => '190',
    'payment_terms_days' => '45',
];

/** 途中終了の本文（9月15日） */
const CONTRACT_EARLY_END_INPUT = ['end_date' => '2027-09-15'];

function contractChangeEditor(UserRole $role = UserRole::Agent): User
{
    return User::factory()->createOne(['role' => $role]);
}

/**
 * 1月1日〜12月31日・単価500000円・精算幅140〜180時間・支払いサイト30日の agent_engineer の契約
 *
 * @param  array<string, mixed>  $attributes
 */
function contractChangeYearContract(array $attributes = []): Contract
{
    return Contract::factory()->createOne([
        'contract_party_type' => ContractPartyType::AgentEngineer,
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
        'rate' => 500000,
        'settlement_min' => 140,
        'settlement_max' => 180,
        'payment_terms_days' => 30,
        ...$attributes,
    ]);
}

/**
 * 契約の行（比べる列だけ。日付は文字列）
 *
 * @return list<array<string, mixed>>
 */
function contractChangeRows(): array
{
    return array_values(Contract::query()->orderBy('id')->get(CONTRACT_CHANGE_COLUMNS)
        ->map(fn (Contract $contract): array => [
            ...$contract->only(CONTRACT_CHANGE_COLUMNS),
            'start_date' => $contract->start_date->toDateString(),
            'end_date' => $contract->end_date->toDateString(),
        ])
        ->all());
}

/**
 * ルートへ要求を送る（get・put）。get は本文を送らない
 *
 * @param  array<string, mixed>  $data
 * @return TestResponse<Response>
 */
function contractChangeRequest(string $method, string $url, array $data = []): TestResponse
{
    return match ($method) {
        'get' => get($url),
        'put' => put($url, $data),
        default => throw new LogicException("知らないメソッド: {$method}"),
    };
}

/**
 * ルートに送る本文（条件の変更か途中終了か）
 *
 * @return array<string, string>
 */
function contractChangeInput(string $name): array
{
    return str_contains($name, '.terms.') ? CONTRACT_TERMS_INPUT : CONTRACT_EARLY_END_INPUT;
}

/**
 * 画面の HTML の XPath
 */
function contractChangeXPath(string $html): DOMXPath
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);

    return new DOMXPath($document);
}

/**
 * フォームの中の入力欄の属性（隠し入力を除く。欄の名前 => 属性の値）
 *
 * @return array<string, string>
 */
function contractChangeFieldAttributes(string $html, string $attribute): array
{
    $values = [];
    foreach (contractChangeXPath($html)->query('//form//input[@type!="hidden"]') ?: [] as $field) {
        if ($field instanceof DOMElement) {
            $values[$field->getAttribute('name')] = $field->getAttribute($attribute);
        }
    }

    return $values;
}

/**
 * 送り先が $action の POST のフォームの数と、その中の隠し入力（名前 => 値）
 *
 * @return array{int, array<string, string>}
 */
function contractChangeForm(string $html, string $action): array
{
    $xpath = contractChangeXPath($html);
    $forms = $xpath->query('//form[@method="POST"][@action="'.$action.'"]');
    $inputs = [];
    foreach ($xpath->query('//form[@action="'.$action.'"]//input[@type="hidden"]') ?: [] as $input) {
        if ($input instanceof DOMElement) {
            $inputs[$input->getAttribute('name')] = $input->getAttribute('value');
        }
    }

    return [$forms === false ? 0 : $forms->length, $inputs];
}

/**
 * 2つの操作を呼ぶと例外にする（入力の検査で止まり、操作を呼ばないことを確かめる）
 */
function forbidContractChangeActions(): void
{
    app()->bind(ChangeContractTerms::class, fn () => throw new LogicException('操作を呼んだ'));
    app()->bind(EndContractEarly::class, fn () => throw new LogicException('操作を呼んだ'));
}

/**
 * 欄に結び付かない誤り（操作の例外の文）の表示
 */
function contractChangeRuleError(string $message): string
{
    return '<p id="error-'.ContractRequest::RULE_ERROR.'" role="alert" class="alert alert-error">'.e($message).'</p>';
}

// 足したルートすべて（メソッド・ルート名）
dataset('contract change routes', [
    '条件の変更の画面' => ['get', 'agent.clients.contracts.terms.edit'],
    '条件の変更' => ['put', 'agent.clients.contracts.terms.update'],
    '途中終了の画面' => ['get', 'agent.clients.contracts.early-end.edit'],
    '途中終了' => ['put', 'agent.clients.contracts.early-end.update'],
]);

test('条件の変更と途中終了の画面は、オーナーとエージェントだけが開け、ほかのロールは 403', function (string $method, string $name, UserRole $role) {
    $contract = contractChangeYearContract();
    $before = contractChangeRows();
    actingAs(contractChangeEditor($role));

    $response = contractChangeRequest($method, route($name, $contract), [...contractChangeInput($name), ...OpenedRows::field($contract)]);

    if (! in_array($role, CONTRACT_CHANGE_ROLES, true)) {
        $response->assertForbidden();
        expect(contractChangeRows())->toBe($before);
    } elseif ($method === 'get') {
        $response->assertOk();
    } else {
        // 変えた契約の詳細へ移る（ログイン画面へ送られたのではない）。条件の変更は新しい条件の契約
        $saved = str_contains($name, '.terms.') ? Contract::query()->whereKeyNot($contract->id)->sole() : $contract;
        $response->assertRedirect(route('agent.clients.contracts.show', $saved));
        expect($response->headers->get('Location'))->not->toContain('/login')
            ->and(contractChangeRows())->not->toBe($before);
    }
})->with('contract change routes')->with(UserRole::cases());

test('Policy が拒否すると、オーナーとエージェントでも、どの画面も 403 で、行は増えず変わらない', function (string $method, string $name, UserRole $role) {
    // ルートのロールの制限とは別に、コントローラーとフォームのリクエストが Policy を通していることを確かめる
    $contract = contractChangeYearContract();
    $before = contractChangeRows();
    Gate::before(fn (): bool => false);
    actingAs(contractChangeEditor($role));

    contractChangeRequest($method, route($name, $contract), contractChangeInput($name))->assertForbidden();

    expect(contractChangeRows())->toBe($before);
})->with('contract change routes')->with(CONTRACT_CHANGE_ROLES);

test('条件の変更と途中終了は、その契約の update で判定する', function (string $method, string $name) {
    $contract = contractChangeYearContract();
    $other = contractChangeYearContract();
    $before = contractChangeRows();
    actingAs(contractChangeEditor());

    // その契約の update だけを拒否する: 同じ画面のほかの契約と、その契約の詳細は通る
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof Contract && $arguments[0]->is($contract) ? false : null);
    contractChangeRequest($method, route($name, $contract), contractChangeInput($name))->assertForbidden();
    expect(contractChangeRows())->toBe($before);
    get(route('agent.clients.contracts.show', $contract))->assertOk();

    $response = contractChangeRequest($method, route($name, $other), [...contractChangeInput($name), ...OpenedRows::field($other)]);
    $method === 'get' ? $response->assertOk() : $response->assertRedirect();
})->with('contract change routes');

test('条件の変更と途中終了の画面を未ログインで開くと、ログイン画面へ送られ、行は増えず変わらない', function (string $method, string $name) {
    $contract = contractChangeYearContract();
    $before = contractChangeRows();

    contractChangeRequest($method, route($name, $contract), contractChangeInput($name))->assertRedirect('/login');

    expect(contractChangeRows())->toBe($before);
})->with('contract change routes');

test('範囲外のロールには、契約の id が有っても無くても 403 で、行は増えず変わらない（id の有無を漏らさない）', function (string $method, string $name, UserRole $role) {
    $contract = contractChangeYearContract();
    $before = contractChangeRows();
    actingAs(contractChangeEditor($role));

    contractChangeRequest($method, route($name, $contract), contractChangeInput($name))->assertForbidden();
    contractChangeRequest($method, route($name, $contract->id + 1000), contractChangeInput($name))->assertForbidden();

    expect(contractChangeRows())->toBe($before);
})->with('contract change routes')->with(CONTRACT_CHANGE_OTHER_ROLES);

test('存在しない契約の画面は、オーナーとエージェントには 404 で、行は増えず変わらない', function (string $method, string $name, UserRole $role) {
    $contract = contractChangeYearContract();
    $before = contractChangeRows();
    actingAs(contractChangeEditor($role));

    contractChangeRequest($method, route($name, $contract->id + 1000), contractChangeInput($name))->assertNotFound();

    expect(contractChangeRows())->toBe($before);
})->with('contract change routes')->with(CONTRACT_CHANGE_ROLES);

test('存在しない契約の画面を未ログインで開くと、ログイン画面へ送られる', function (string $method, string $name) {
    $contract = contractChangeYearContract();

    contractChangeRequest($method, route($name, $contract->id + 1000), contractChangeInput($name))->assertRedirect('/login');
})->with('contract change routes');

test('契約の詳細から、条件の変更と途中終了の画面へ移れ、画面に今の期間と条件が出る', function () {
    $client = Client::factory()->createOne(['name' => '株式会社<b>変更</b>']);
    $project = Project::factory()->for($client)->createOne(['title' => '基幹<b>"システム" & 刷新</b>']);
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '山田 <b>太郎</b>']))->createOne();
    $contract = contractChangeYearContract(['project_id' => $project->id, 'engineer_id' => $engineer->id]);
    actingAs(contractChangeEditor());

    get(route('agent.clients.contracts.show', $contract))->assertOk()
        ->assertSee('<a href="'.route('agent.clients.contracts.terms.edit', $contract).'" class="link">条件を変更する</a>', false)
        ->assertSee('<a href="'.route('agent.clients.contracts.early-end.edit', $contract).'" class="link">途中終了する</a>', false);

    $heading = $project->title.'の契約（山田 <b>太郎</b>）';
    foreach (['agent.clients.contracts.terms.edit' => 'の条件の変更', 'agent.clients.contracts.early-end.edit' => 'の途中終了'] as $name => $suffix) {
        $response = get(route($name, $contract))->assertOk()
            ->assertSeeInOrder([
                '当事者の組み合わせ', 'エージェント-エンジニア間の契約条件',
                '期間', '2027年1月1日〜2027年12月31日',
                '単価（月額・税抜）', '500,000円',
                '精算幅', '140〜180時間',
                '支払いサイト', '30日（月末締め）',
            ])
            ->assertSee('href="'.route('agent.clients.contracts.show', $contract).'"', false);
        PageHeading::assertOne((string) $response->getContent(), $heading.$suffix);
        expect((string) $response->getContent())->not->toContain('<b>');
    }
});

test('条件の変更の画面は、CSRF のトークンと PUT の指定を付けてその契約へ送り、条件の値と終了日の欄に今の値、開始日の欄は空', function () {
    $contract = contractChangeYearContract();
    actingAs(contractChangeEditor());
    $html = (string) get(route('agent.clients.contracts.terms.edit', $contract))->assertOk()->getContent();

    // 案件・エンジニア・当事者の組み合わせを隠し入力で送らない（今の契約と同じ）
    expect(contractChangeForm($html, route('agent.clients.contracts.terms.update', $contract)))
        ->toBe([1, ['_token' => session()->token(), '_method' => 'PUT', ...OpenedRows::field($contract)]])
        ->and(contractChangeFieldAttributes($html, 'value'))->toBe([
            'start_date' => '',
            'end_date' => '2027-12-31',
            'rate' => '500000',
            'settlement_min' => '140',
            'settlement_max' => '180',
            'payment_terms_days' => '30',
        ])
        ->and(contractChangeFieldAttributes($html, 'type'))->toBe([
            'start_date' => 'date',
            'end_date' => 'date',
            'rate' => 'number',
            'settlement_min' => 'number',
            'settlement_max' => 'number',
            'payment_terms_days' => 'number',
        ])
        ->and(contractChangeFieldAttributes($html, 'max'))->toBe([
            'start_date' => '',
            'end_date' => '',
            'rate' => (string) ContractRequest::RATE_MAX,
            'settlement_min' => (string) ContractRequest::SMALL_MAX,
            'settlement_max' => (string) ContractRequest::SMALL_MAX,
            'payment_terms_days' => (string) ContractRequest::SMALL_MAX,
        ]);
});

test('途中終了の画面は、CSRF のトークンと PUT の指定を付けてその契約へ送り、欄は空の日付の1つだけ', function () {
    $contract = contractChangeYearContract();
    actingAs(contractChangeEditor());
    $html = (string) get(route('agent.clients.contracts.early-end.edit', $contract))->assertOk()->getContent();

    expect(contractChangeForm($html, route('agent.clients.contracts.early-end.update', $contract)))
        ->toBe([1, ['_token' => session()->token(), '_method' => 'PUT', ...OpenedRows::field($contract)]])
        ->and(contractChangeFieldAttributes($html, 'value'))->toBe(['end_date' => ''])
        ->and(contractChangeFieldAttributes($html, 'type'))->toBe(['end_date' => 'date']);
});

test('1月1日〜12月31日の契約を4月1日から新しい条件に変えると、新しい契約の詳細へ移り、旧契約は3月31日終了で前の条件のまま', function (string $end, string $endLabel, UserRole $role) {
    $client = Client::factory()->createOne();
    $project = Project::factory()->for($client)->createOne();
    $contract = contractChangeYearContract(['project_id' => $project->id]);
    $otherProject = Project::factory()->createOne();
    $otherEngineer = Engineer::factory()->createOne();
    actingAs(contractChangeEditor($role));

    // 本文の案件・エンジニア・組み合わせ・id は使わない
    $response = put(route('agent.clients.contracts.terms.update', $contract), [
        ...OpenedRows::field($contract),
        ...CONTRACT_TERMS_INPUT,
        'end_date' => $end,
        'project_id' => $otherProject->id,
        'engineer_id' => $otherEngineer->id,
        'contract_party_type' => 'agent_client',
        'id' => $contract->id,
    ]);

    $next = Contract::query()->whereKeyNot($contract->id)->sole();
    $response->assertRedirect(route('agent.clients.contracts.show', $next));
    expect(contractChangeRows())->toBe([
        [
            'id' => $contract->id,
            'project_id' => $project->id,
            'engineer_id' => $contract->engineer_id,
            'contract_party_type' => ContractPartyType::AgentEngineer,
            'start_date' => '2027-01-01',
            'end_date' => '2027-03-31',
            'rate' => 500000,
            'settlement_min' => 140,
            'settlement_max' => 180,
            'payment_terms_days' => 30,
        ],
        [
            'id' => $next->id,
            'project_id' => $project->id,
            'engineer_id' => $contract->engineer_id,
            'contract_party_type' => ContractPartyType::AgentEngineer,
            'start_date' => '2027-04-01',
            'end_date' => $end,
            'rate' => 650000,
            'settlement_min' => 150,
            'settlement_max' => 190,
            'payment_terms_days' => 45,
        ],
    ]);

    get(route('agent.clients.contracts.show', $next))->assertOk()
        ->assertSee('<p role="'.Notice::ROLE.'" class="alert alert-success">条件を変更しました。2027年4月1日からの新しい条件の契約です。</p>', false)
        ->assertSeeInOrder([
            '期間', '2027年4月1日〜'.$endLabel,
            '単価（月額・税抜）', '650,000円',
            '精算幅', '150〜190時間',
            '支払いサイト', '45日（月末締め）',
        ]);

    // 旧契約の詳細: 3月31日で終わり、前の条件のまま。続きの契約に新しい条件の契約が出る
    get(route('agent.clients.contracts.show', $contract))->assertOk()
        ->assertSeeInOrder([
            '期間', '2027年1月1日〜2027年3月31日',
            '単価（月額・税抜）', '500,000円',
            '精算幅', '140〜180時間',
            '支払いサイト', '30日（月末締め）',
            '次回更新日', '2027年4月1日',
            '続きを始められる日', '2027年4月1日',
            '続きの契約', '<a href="'.route('agent.clients.contracts.show', $next).'" class="link">2027年4月1日開始の契約</a>',
        ], false);
})->with([
    '終了日は同じ12月31日' => ['2027-12-31', '2027年12月31日'],
    '翌年3月31日へ延長' => ['2028-03-31', '2028年3月31日'],
    '9月30日へ短縮' => ['2027-09-30', '2027年9月30日'],
])->with(CONTRACT_CHANGE_ROLES);

test('規則に反した条件の変更は、操作の例外の文が出て、入力が残り、どの契約も変わらない', function (array $input, string $message) {
    /** @var array<string, string> $input */
    $contract = contractChangeYearContract();
    // 同じ組み合わせの翌年2月からの契約（新しい終了日を翌年1月まで延ばすと、同じ月に掛かる）
    contractChangeYearContract(['project_id' => $contract->project_id, 'engineer_id' => $contract->engineer_id, 'start_date' => '2028-02-15', 'end_date' => '2028-06-30']);
    $before = contractChangeRows();
    actingAs(contractChangeEditor());

    $response = from(route('agent.clients.contracts.terms.edit', $contract))->followingRedirects()
        ->put(route('agent.clients.contracts.terms.update', $contract), [...OpenedRows::field($contract), ...CONTRACT_TERMS_INPUT, ...$input]);

    $response->assertOk()->assertSee(contractChangeRuleError($message), false);
    expect(contractChangeFieldAttributes((string) $response->getContent(), 'value'))->toBe([...CONTRACT_TERMS_INPUT, ...$input])
        ->and(contractChangeRows())->toBe($before);
})->with([
    '4月15日から' => [['start_date' => '2027-04-15'], '条件を変える日（新しい条件の開始日）は、毎月1日にしてください。'],
    '今の開始日と同じ1月1日から' => [['start_date' => '2027-01-01'], '新しい条件の開始日は、今の契約の開始日の翌日から終了日までの日にしてください。'],
    '今の終了日より後の1月1日から' => [['start_date' => '2028-01-01', 'end_date' => '2028-01-31'], '新しい条件の開始日は、今の契約の開始日の翌日から終了日までの日にしてください。'],
    '新しい終了日が開始日より前' => [['end_date' => '2027-03-31'], '終了日が開始日より前です。終了日は開始日以降の日にしてください。'],
    '単価0円' => [['rate' => '0'], '単価は1円以上にしてください。'],
    '精算幅の片方だけ' => [['settlement_max' => ''], '精算幅は、下限と上限の両方を入れるか、両方とも空にしてください。'],
    '同じ組み合わせの後ろの契約と同じ月に掛かる' => [
        ['end_date' => '2028-02-10'],
        '同じ案件・エンジニア・当事者の組み合わせの別の契約と、同じ月に掛かります。1つの月に掛けられる契約は、組み合わせごとに1つです。',
    ],
]);

test('途中終了を9月15日にすると、終了日だけが変わり、次回更新日9月16日・続きを始められる日10月1日が出る', function (UserRole $role) {
    $contract = contractChangeYearContract();
    $other = contractChangeYearContract();
    $before = contractChangeRows();
    actingAs(contractChangeEditor($role));

    // 本文の id・開始日は使わない
    put(route('agent.clients.contracts.early-end.update', $contract), [...OpenedRows::field($contract), ...CONTRACT_EARLY_END_INPUT, 'id' => $other->id, 'start_date' => '2027-02-01'])
        ->assertRedirect(route('agent.clients.contracts.show', $contract));

    $expected = $before;
    $expected[0]['end_date'] = '2027-09-15';
    expect(contractChangeRows())->toBe($expected);

    get(route('agent.clients.contracts.show', $contract))->assertOk()
        ->assertSee('<p role="'.Notice::ROLE.'" class="alert alert-success">終了日を2027年9月15日に前倒ししました。</p>', false)
        ->assertSeeInOrder([
            '期間', '2027年1月1日〜2027年9月15日',
            '単価（月額・税抜）', '500,000円',
            '次回更新日', '2027年9月16日',
            '続きを始められる日', '2027年10月1日',
        ]);
})->with(CONTRACT_CHANGE_ROLES);

test('途中終了の日は、開始日と同じ日にもできる', function () {
    $contract = contractChangeYearContract();
    actingAs(contractChangeEditor());

    put(route('agent.clients.contracts.early-end.update', $contract), [...OpenedRows::field($contract), 'end_date' => '2027-01-01'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('agent.clients.contracts.show', $contract));

    expect(Contract::query()->sole()->end_date->toDateString())->toBe('2027-01-01');
});

test('今の終了日以降か開始日より前の途中終了は、操作の例外の文が出て、入力が残り、変わらない', function (string $end, string $message) {
    $contract = contractChangeYearContract();
    $before = contractChangeRows();
    actingAs(contractChangeEditor());

    $response = from(route('agent.clients.contracts.early-end.edit', $contract))->followingRedirects()
        ->put(route('agent.clients.contracts.early-end.update', $contract), [...OpenedRows::field($contract), 'end_date' => $end]);

    $response->assertOk()->assertSee(contractChangeRuleError($message), false);
    expect(contractChangeFieldAttributes((string) $response->getContent(), 'value'))->toBe(['end_date' => $end])
        ->and(contractChangeRows())->toBe($before);
})->with([
    '今の終了日と同じ' => ['2027-12-31', '途中終了の日は、今の終了日より前の日にしてください。'],
    '今の終了日より後' => ['2028-01-15', '途中終了の日は、今の終了日より前の日にしてください。'],
    '開始日より前' => ['2026-12-31', '終了日が開始日より前です。終了日は開始日以降の日にしてください。'],
]);

test('誤りの入力で条件を変えると、日本語の誤りの文が欄に付き、操作を呼ばず、行は変わらない', function (string $field, string $value, string $message) {
    $contract = contractChangeYearContract();
    $before = contractChangeRows();
    actingAs(contractChangeEditor());
    forbidContractChangeActions();

    $response = from(route('agent.clients.contracts.terms.edit', $contract))->followingRedirects()
        ->put(route('agent.clients.contracts.terms.update', $contract), [...OpenedRows::field($contract), ...CONTRACT_TERMS_INPUT, $field => $value]);

    $response->assertOk()->assertSee($message);
    expect((string) $response->getContent())->toContain('aria-invalid="true" aria-describedby="error-'.$field.'"')
        ->and(contractChangeRows())->toBe($before);
})->with([
    '単価が 4294967296' => ['rate', '4294967296', '単価は 4294967295 以下で入力してください。'],
    '単価が数でない' => ['rate', 'abc', '単価は整数で入力してください。'],
    '単価が空' => ['rate', '', '単価を入力してください。'],
    '精算幅の下限が 65536' => ['settlement_min', '65536', '精算幅の下限は 65535 以下で入力してください。'],
    '精算幅の上限が数でない' => ['settlement_max', 'abc', '精算幅の上限は整数で入力してください。'],
    '支払いサイトが 65536' => ['payment_terms_days', '65536', '支払いサイトは 65535 以下で入力してください。'],
    '支払いサイトが空' => ['payment_terms_days', '', '支払いサイトを入力してください。'],
    '開始日が空' => ['start_date', '', '新しい条件の開始日を入力してください。'],
    '開始日が日付でない' => ['start_date', 'abc', '新しい条件の開始日は日付（例: 2027-04-01）で入力してください。'],
    '終了日が別の形' => ['end_date', '2027/12/31', '新しい終了日は日付（例: 2027-04-01）で入力してください。'],
]);

test('精算幅の欄のキーを本文から省いて条件を変えると、誤りの文が出て、操作を呼ばず、行は変わらない', function (string $field, string $message) {
    $contract = contractChangeYearContract();
    $before = contractChangeRows();
    $input = CONTRACT_TERMS_INPUT;
    unset($input[$field]);
    actingAs(contractChangeEditor());
    forbidContractChangeActions();

    from(route('agent.clients.contracts.terms.edit', $contract))->followingRedirects()
        ->put(route('agent.clients.contracts.terms.update', $contract), [...$input, ...OpenedRows::field($contract)])
        ->assertOk()->assertSee($message);

    expect(contractChangeRows())->toBe($before);
})->with([
    '精算幅の下限' => ['settlement_min', '精算幅の下限の欄がありません。'],
    '精算幅の上限' => ['settlement_max', '精算幅の上限の欄がありません。'],
]);

test('条件も終了日も今の契約と同じ値で条件を変えると、入力画面へ戻り、操作の例外の文が出て、入力が残り、契約は増えず変わらない', function () {
    $contract = contractChangeYearContract();
    $before = contractChangeRows();
    $input = [...CONTRACT_TERMS_INPUT, 'rate' => '500000', 'settlement_min' => '140', 'settlement_max' => '180', 'payment_terms_days' => '30'];
    actingAs(contractChangeEditor());

    $response = from(route('agent.clients.contracts.terms.edit', $contract))->followingRedirects()
        ->put(route('agent.clients.contracts.terms.update', $contract), [...$input, ...OpenedRows::field($contract)]);

    $response->assertOk()->assertSee(contractChangeRuleError('条件も終了日も今の契約と同じです。変える値を入れてください。'), false);
    expect(contractChangeFieldAttributes((string) $response->getContent(), 'value'))->toBe($input)
        ->and(contractChangeRows())->toBe($before);
});

test('条件の変更で、単価 4294967295・支払いサイト 65535・精算幅の無い固定の月額は保存できる', function () {
    $contract = contractChangeYearContract();
    actingAs(contractChangeEditor());

    put(route('agent.clients.contracts.terms.update', $contract), [
        ...OpenedRows::field($contract),
        ...CONTRACT_TERMS_INPUT, 'rate' => '4294967295', 'payment_terms_days' => '65535', 'settlement_min' => '', 'settlement_max' => '',
    ])->assertSessionHasNoErrors()->assertRedirect();

    expect(Contract::query()->whereKeyNot($contract->id)->sole()->only(['rate', 'payment_terms_days', 'settlement_min', 'settlement_max']))
        ->toBe(['rate' => 4294967295, 'payment_terms_days' => 65535, 'settlement_min' => null, 'settlement_max' => null]);
});

test('誤りの入力で途中終了すると、日本語の誤りの文が欄に付き、操作を呼ばず、行は変わらない', function (string $value, string $message) {
    $contract = contractChangeYearContract();
    $before = contractChangeRows();
    actingAs(contractChangeEditor());
    forbidContractChangeActions();

    $response = from(route('agent.clients.contracts.early-end.edit', $contract))->followingRedirects()
        ->put(route('agent.clients.contracts.early-end.update', $contract), [...OpenedRows::field($contract), 'end_date' => $value]);

    $response->assertOk()->assertSee($message);
    expect((string) $response->getContent())->toContain('aria-invalid="true" aria-describedby="error-end_date"')
        ->and(contractChangeRows())->toBe($before);
})->with([
    '空' => ['', '途中終了の日を入力してください。'],
    '日付でない' => ['abc', '途中終了の日は日付（例: 2027-04-01）で入力してください。'],
    '無い日（2月30日）' => ['2027-02-30', '途中終了の日は日付（例: 2027-04-01）で入力してください。'],
]);

test('条件の変更と途中終了は、操作のトランザクションだけを始め、外側のトランザクションで包まない（拒否の経路でも）', function (string $name, array $input, int $expected, bool $rejected) {
    /** @var array<string, string> $input */
    // 操作はロックの中で読み直す。外側のトランザクションの中で呼ぶと、読み取りの時点がロックの前に決まりうる（ContractRules）
    $contract = contractChangeYearContract();
    actingAs(contractChangeEditor());
    $begun = 0;
    Event::listen(TransactionBeginning::class, function () use (&$begun): void {
        $begun++;
    });

    $response = put(route($name, $contract), [...$input, ...OpenedRows::field($contract)])->assertRedirect();
    $rejected ? $response->assertSessionHasErrors(ContractRequest::RULE_ERROR) : $response->assertSessionHasNoErrors();

    expect($begun)->toBe($expected);
})->with([
    '条件の変更' => ['agent.clients.contracts.terms.update', CONTRACT_TERMS_INPUT, 1, false],
    '途中終了' => ['agent.clients.contracts.early-end.update', CONTRACT_EARLY_END_INPUT, 1, false],
    // 毎月1日の規則は入力の値だけで決まるので、操作はトランザクションを始める前に拒否する
    '条件の変更を4月15日から（トランザクションの前に拒否）' => ['agent.clients.contracts.terms.update', [...CONTRACT_TERMS_INPUT, 'start_date' => '2027-04-15'], 0, true],
    // 今の契約の期間との比べは、ロックの中で読み直した後に行う
    '条件の変更を今の開始日の1月1日から（ロックの中で拒否）' => ['agent.clients.contracts.terms.update', [...CONTRACT_TERMS_INPUT, 'start_date' => '2027-01-01'], 1, true],
    '途中終了を今の終了日に（ロックの中で拒否）' => ['agent.clients.contracts.early-end.update', ['end_date' => '2027-12-31'], 1, true],
]);

test('条件の変更と途中終了の入力を、契約だけを結び付けるルートの外で使うと、判定に落とさず例外にする', function (string $request, string $uri) {
    /** @var class-string<ContractTermsRequest|ContractEarlyEndRequest> $request */
    Route::put($uri, fn () => app($request) instanceof $request ? 'ok' : 'ng')->middleware(['web', 'auth']);
    actingAs(contractChangeEditor());
    $contract = contractChangeYearContract();

    $response = put(str_replace(['{project}', '{contract}'], [(string) $contract->project_id, (string) $contract->id], $uri), CONTRACT_TERMS_INPUT);

    $response->assertInternalServerError();
    expect($response->exception)->toBeInstanceOf(LogicException::class)
        ->and($response->exception?->getMessage())->toBe(class_basename($request).' を、契約だけを結び付けるルートの外で使っている');
})->with([
    '条件の変更' => [ContractTermsRequest::class],
    '途中終了' => [ContractEarlyEndRequest::class],
])->with([
    '{contract} が文字列のまま' => ['/contract-change-probe/{contract}'],
    '{project} と {contract} が文字列のまま' => ['/contract-change-probe/{project}/{contract}'],
    'どちらも無い' => ['/contract-change-probe-none'],
]);
