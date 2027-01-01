<?php

use App\Actions\ChangeContractTerms;
use App\Actions\ContractRules;
use App\Actions\ContractTerms;
use App\Actions\CorrectContract;
use App\Actions\EndContractEarly;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Exceptions\ContractRuleViolationException;
use App\Http\Requests\ContractCorrectionRequest;
use App\Http\Requests\ContractRequest;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OpenedRows;
use Tests\Support\PageHeading;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// 契約の開始前の修正（登録内容の修正）の操作と画面、ロックの後のエンジニアの照合（ExecPlan 011 U6。
// project-contract-lifecycle.md「4.3」、access-control-and-roles.md「3.1」「3.2」「6.4」）。
// テストの名前の先頭の [U6-n] は、ExecPlan の受け入れ条件の [U6] の n 行目。今日は日本時間の日付で、テストで固定する

uses(RefreshDatabase::class);

/** 開けるロール。RouteAccess の表から作らず直に書く */
const CONTRACT_CORRECTION_ROLES = [UserRole::Owner, UserRole::Agent];

/** 範囲外のロール */
const CONTRACT_CORRECTION_OTHER_ROLES = [UserRole::Engineer, UserRole::ClientContact];

/** 比べる列 */
const CONTRACT_CORRECTION_COLUMNS = [
    'id', 'project_id', 'engineer_id', 'contract_party_type', 'start_date', 'end_date',
    'rate', 'settlement_min', 'settlement_max', 'payment_terms_days',
];

/** 4月1日〜翌年3月31日の契約の開始日の前日（日本時間の3月31日の正午） */
const CONTRACT_CORRECTION_DAY_BEFORE = '2027-03-31 12:00:00';

/** 規則ごとの例外の文 */
const CONTRACT_CORRECTION_RULE_PERIOD = '終了日が開始日より前です。終了日は開始日以降の日にしてください。';
const CONTRACT_CORRECTION_RULE_RATE = '単価は1円以上にしてください。';
const CONTRACT_CORRECTION_RULE_OVERLAP = '同じ案件・エンジニア・当事者の組み合わせで、期間の重なる契約があります。';
const CONTRACT_CORRECTION_RULE_SAME_MONTH = '同じ案件・エンジニア・当事者の組み合わせの別の契約と、同じ月に掛かります。1つの月に掛けられる契約は、組み合わせごとに1つです。';

function contractCorrectionEditor(UserRole $role = UserRole::Agent): User
{
    return User::factory()->createOne(['role' => $role]);
}

/**
 * 日本時間の時刻に固定する
 */
function contractCorrectionTravel(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

/**
 * 4月1日〜翌年3月31日・単価500000円・精算幅140〜180時間・支払いサイト30日の agent_engineer の契約
 *
 * @param  array<string, mixed>  $attributes
 */
function contractCorrectionContract(array $attributes = []): Contract
{
    return Contract::factory()->createOne([
        'contract_party_type' => ContractPartyType::AgentEngineer,
        'start_date' => '2027-04-01',
        'end_date' => '2028-03-31',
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
function contractCorrectionRows(): array
{
    return array_values(Contract::query()->orderBy('id')->get(CONTRACT_CORRECTION_COLUMNS)
        ->map(fn (Contract $contract): array => [
            ...$contract->only(CONTRACT_CORRECTION_COLUMNS),
            'start_date' => $contract->start_date->toDateString(),
            'end_date' => $contract->end_date->toDateString(),
        ])
        ->all());
}

/**
 * 操作で直す（期間は日付の文字列）
 */
function correctContract(
    Contract $contract,
    Project $project,
    Engineer $engineer,
    ContractPartyType $partyType,
    string $start,
    string $end,
    ContractTerms $terms = new ContractTerms(500000, 140, 180, 30),
): Contract {
    return app(CorrectContract::class)->handle(
        $contract,
        OpenedRows::key($contract),
        $project,
        $engineer,
        $partyType,
        CarbonImmutable::parse($start),
        CarbonImmutable::parse($end),
        $terms,
    );
}

/**
 * 契約を今の値のまま直す（期間・条件の値だけを変える）
 */
function correctContractKeeping(Contract $contract, string $start, string $end, ContractTerms $terms = new ContractTerms(500000, 140, 180, 30)): Contract
{
    return correctContract(
        $contract,
        $contract->project()->sole(),
        $contract->engineer()->sole(),
        $contract->contract_party_type,
        $start,
        $end,
        $terms,
    );
}

/**
 * 操作が、指定の文の ContractRuleViolationException で拒否され、contracts の行が数も値も変わらないことを確かめる
 */
function expectContractCorrectionRejected(Closure $operation, string $message): void
{
    $before = contractCorrectionRows();
    $thrown = null;

    try {
        $operation();
    } catch (ContractRuleViolationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ContractRuleViolationException::class)
        ->and($thrown?->getMessage())->toBe($message)
        ->and(contractCorrectionRows())->toBe($before);
}

/**
 * 修正の本文（開始前の契約の値から、全項目を直す）
 *
 * @return array<string, string>
 */
function contractCorrectionInput(Project $project, Engineer $engineer): array
{
    return [
        'project_id' => (string) $project->id,
        'engineer_id' => (string) $engineer->id,
        'contract_party_type' => 'client_engineer_direct',
        'start_date' => '2027-05-01',
        'end_date' => '2027-10-31',
        'rate' => '700000',
        'settlement_min' => '',
        'settlement_max' => '',
        'payment_terms_days' => '45',
    ];
}

/**
 * ルートへ要求を送る（get・put）。get は本文を送らない
 *
 * @param  array<string, mixed>  $data
 * @return TestResponse<Response>
 */
function contractCorrectionRequest(string $method, string $url, array $data = []): TestResponse
{
    return match ($method) {
        'get' => get($url),
        'put' => put($url, $data),
        default => throw new LogicException("知らないメソッド: {$method}"),
    };
}

/**
 * 画面の HTML の XPath
 */
function contractCorrectionXPath(string $html): DOMXPath
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);

    return new DOMXPath($document);
}

/**
 * フォームの欄の値（入力欄の value と、選択欄の選んだ値。隠し入力を除く）
 *
 * @return array<string, string>
 */
function contractCorrectionFieldValues(string $html): array
{
    $xpath = contractCorrectionXPath($html);
    $values = [];
    foreach ($xpath->query('//form//select | //form//input[@type!="hidden"]') ?: [] as $field) {
        if (! $field instanceof DOMElement) {
            continue;
        }
        if ($field->tagName === 'select') {
            $selected = $xpath->query('.//option[@selected]', $field);
            $option = $selected === false ? null : $selected->item(0);
            $values[$field->getAttribute('name')] = $option instanceof DOMElement ? $option->getAttribute('value') : '';
        } else {
            $values[$field->getAttribute('name')] = $field->getAttribute('value');
        }
    }

    return $values;
}

/**
 * 送り先が $action の POST のフォームの数と、その中の隠し入力（名前 => 値）
 *
 * @return array{int, array<string, string>}
 */
function contractCorrectionForm(string $html, string $action): array
{
    $xpath = contractCorrectionXPath($html);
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
 * 欄に結び付かない誤り（操作の例外の文）の表示
 */
function contractCorrectionRuleError(string $message): string
{
    return '<p id="error-'.ContractRequest::RULE_ERROR.'" role="alert" class="alert alert-error">'.e($message).'</p>';
}

/**
 * 修正の操作を呼ぶと例外にする（入力の検査で止まり、操作を呼ばないことを確かめる）
 */
function forbidCorrectContract(): void
{
    app()->bind(CorrectContract::class, fn () => throw new LogicException('操作を呼んだ'));
}

// ---- 操作 ----

test('[U6-1] 今日が開始日の前日の契約は、案件・エンジニア・組み合わせ・期間・条件のすべてを直せ、行の数は変わらない', function () {
    $contract = contractCorrectionContract();
    $other = contractCorrectionContract(['start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
    $project = Project::factory()->createOne();
    $engineer = Engineer::factory()->createOne();
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);
    $before = contractCorrectionRows();

    $corrected = correctContract($contract, $project, $engineer, ContractPartyType::ClientEngineerDirect, '2027-05-01', '2027-10-31', new ContractTerms(700000, null, null, 45));

    $expected = $before;
    $expected[0] = [
        'id' => $contract->id,
        'project_id' => $project->id,
        'engineer_id' => $engineer->id,
        'contract_party_type' => ContractPartyType::ClientEngineerDirect,
        'start_date' => '2027-05-01',
        'end_date' => '2027-10-31',
        'rate' => 700000,
        'settlement_min' => null,
        'settlement_max' => null,
        'payment_terms_days' => 45,
    ];
    expect(contractCorrectionRows())->toBe($expected)
        ->and($corrected->id)->toBe($contract->id)
        ->and($corrected->engineer_id)->toBe($engineer->id)
        // 渡した契約は書き換えない
        ->and($contract->engineer_id)->not->toBe($engineer->id)
        ->and($contract->start_date->toDateString())->toBe('2027-04-01')
        ->and($other->is(Contract::query()->findOrFail($other->id)))->toBeTrue();
});

test('[U6-1] 期間を変えずに単価だけ直せる（直す契約自身とは重ならない）', function () {
    $contract = contractCorrectionContract();
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);
    $before = contractCorrectionRows();

    correctContractKeeping($contract, '2027-04-01', '2028-03-31', new ContractTerms(550000, 140, 180, 30));

    $expected = $before;
    $expected[0]['rate'] = 550000;
    expect(contractCorrectionRows())->toBe($expected);
});

test('[U6-1] 開始日を今日より前の日へ直せる（登録と同じ規則の帰結）', function () {
    $contract = contractCorrectionContract();
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);

    correctContractKeeping($contract, '2027-03-01', '2028-02-29');

    expect(contractCorrectionRows()[0])->toMatchArray(['start_date' => '2027-03-01', 'end_date' => '2028-02-29']);
});

test('[U6-2] 契約を読み込んだ後に DB の engineer_id を別のエンジニアへ書き換えると、途中終了・条件の変更・修正はどれも拒否され、行は変わらない', function (string $operation) {
    $contract = contractCorrectionContract();
    $stale = Contract::query()->findOrFail($contract->id);
    $moved = Engineer::factory()->createOne();
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);
    DB::table('contracts')->where('id', $contract->id)->update(['engineer_id' => $moved->id]);

    $call = match ($operation) {
        '途中終了' => fn () => app(EndContractEarly::class)->handle($stale, OpenedRows::key($stale), CarbonImmutable::parse('2027-09-15')),
        '条件の変更' => fn () => app(ChangeContractTerms::class)->handle($stale, OpenedRows::key($stale), CarbonImmutable::parse('2027-10-01'), CarbonImmutable::parse('2028-03-31'), new ContractTerms(650000, 140, 180, 30)),
        '修正（エンジニアはそのまま）' => fn () => correctContractKeeping($stale, '2027-04-01', '2028-03-31', new ContractTerms(550000, 140, 180, 30)),
        '修正（今の行のエンジニアへ）' => fn () => correctContract($stale, $stale->project()->sole(), $moved, ContractPartyType::AgentEngineer, '2027-04-01', '2028-03-31'),
        default => throw new LogicException("知らない操作: {$operation}"),
    };

    expectContractCorrectionRejected($call, ContractRules::ENGINEER_CHANGED);
    expect(Contract::query()->findOrFail($contract->id)->engineer_id)->toBe($moved->id);
})->with(['途中終了', '条件の変更', '修正（エンジニアはそのまま）', '修正（今の行のエンジニアへ）']);

test('[U6-2] 修正は、今のエンジニアと直した先のエンジニアの行を id の小さい順にロックしてから、契約をロックして読み直す', function (string $direction) {
    $low = Engineer::factory()->createOne();
    $high = Engineer::factory()->createOne();
    [$from, $to] = $direction === '小さい id から大きい id へ' ? [$low, $high] : [$high, $low];
    $contract = contractCorrectionContract(['engineer_id' => $from->id]);
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);
    $locks = [];
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$locks): void {
        if (str_contains($query->sql, 'for update')) {
            $table = str_contains($query->sql, '`engineers`') ? 'engineers' : (str_contains($query->sql, '`contracts`') ? 'contracts' : $query->sql);
            $locks[] = [$table, $query->bindings[0] ?? null];
        }
    });

    correctContract($contract, $contract->project()->sole(), $to, ContractPartyType::AgentEngineer, '2027-04-01', '2028-03-31');

    expect($locks)->toBe([['engineers', $low->id], ['engineers', $high->id], ['contracts', $contract->id]])
        ->and(Contract::query()->findOrFail($contract->id)->engineer_id)->toBe($to->id);
})->with(['小さい id から大きい id へ', '大きい id から小さい id へ']);

test('[U6-2] 途中終了・条件の変更・エンジニアを替えない修正は、契約のエンジニアの行だけをロックしてから契約をロックする', function (string $operation) {
    $contract = contractCorrectionContract();
    Engineer::factory()->createOne();
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);
    $locks = [];
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$locks): void {
        if (str_contains($query->sql, 'for update')) {
            $locks[] = [str_contains($query->sql, '`engineers`') ? 'engineers' : 'contracts', $query->bindings[0] ?? null];
        }
    });

    match ($operation) {
        '途中終了' => app(EndContractEarly::class)->handle($contract, OpenedRows::key($contract), CarbonImmutable::parse('2027-09-15')),
        '条件の変更' => app(ChangeContractTerms::class)->handle($contract, OpenedRows::key($contract), CarbonImmutable::parse('2027-10-01'), CarbonImmutable::parse('2028-03-31'), new ContractTerms(650000, 140, 180, 30)),
        default => correctContractKeeping($contract, '2027-04-01', '2028-03-31'),
    };

    expect($locks)->toBe([['engineers', $contract->engineer_id], ['contracts', $contract->id]]);
})->with(['途中終了', '条件の変更', '修正']);

test('[U6-3] 今日が開始日の当日か後の契約の修正は、操作の例外の文で拒否され、何も変わらない', function (string $today) {
    $contract = contractCorrectionContract();
    contractCorrectionTravel($today);

    expectContractCorrectionRejected(fn () => correctContractKeeping($contract, '2027-04-01', '2028-03-31', new ContractTerms(550000, 140, 180, 30)), CorrectContract::STARTED);
})->with([
    '開始日の当日の0時' => '2027-04-01 00:00:00',
    '開始日の翌日' => '2027-04-02 12:00:00',
    '終了日の後' => '2028-05-01 12:00:00',
]);

test('[U6-3] 開始日より前かは日本時間の日付で決める（協定世界時では前の日でも、日本時間で開始日なら拒否する）', function () {
    $contract = contractCorrectionContract();

    // 日本時間の3月31日 23時30分（協定世界時の3月31日 14時30分）は開始日の前日なので直せる
    contractCorrectionTravel('2027-03-31 23:30:00');
    correctContractKeeping($contract, '2027-04-01', '2028-03-31', new ContractTerms(510000, 140, 180, 30));
    expect(contractCorrectionRows()[0]['rate'])->toBe(510000);

    // 日本時間の4月1日 0時30分（協定世界時の3月31日 15時30分）は開始日の当日なので直せない
    contractCorrectionTravel('2027-04-01 00:30:00');
    expectContractCorrectionRejected(fn () => correctContractKeeping($contract, '2027-04-01', '2028-03-31', new ContractTerms(520000, 140, 180, 30)), CorrectContract::STARTED);
});

test('[U6-3] 今日は受け付けた時点（ロックを取る前）に求める。ロックを待つ間に開始日になっても、受け付けた日で判定する', function () {
    $contract = contractCorrectionContract();
    contractCorrectionTravel('2027-03-31 23:59:59');
    // 最初のロック（エンジニアの行）を取った直後に、開始日の0時へ進める
    $moved = false;
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$moved): void {
        if (! $moved && str_contains($query->sql, 'for update')) {
            $moved = true;
            contractCorrectionTravel('2027-04-01 00:00:00');
        }
    });

    correctContractKeeping($contract, '2027-04-01', '2028-03-31', new ContractTerms(530000, 140, 180, 30));

    expect($moved)->toBeTrue()
        ->and(CarbonImmutable::today()->toDateString())->toBe('2027-04-01')
        ->and(contractCorrectionRows()[0]['rate'])->toBe(530000);
});

test('[015] ロックを待つ間に開始日になって稼働記録が付いた契約は、受け付けた日が開始日の前でも直せず、記録は前のエンジニアの契約に残る', function () {
    $contract = contractCorrectionContract();
    contractCorrectionTravel('2027-03-31 23:59:59');
    // 最初のロックを取った直後に、開始日になって稼働記録が付いた状態にする
    $recorded = false;
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$recorded, $contract): void {
        if (! $recorded && str_contains($query->sql, 'for update')) {
            $recorded = true;
            WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-04-01', 'start_time' => '00:00:00', 'end_time' => '00:00:00']);
        }
    });
    $before = contractCorrectionRows();

    expect(fn () => correctContract($contract, $contract->project()->sole(), Engineer::factory()->createOne(), ContractPartyType::AgentEngineer, '2027-04-01', '2028-03-31', new ContractTerms(500000, 140, 180, 30)))
        ->toThrow(ContractRuleViolationException::class, CorrectContract::HAS_WORK_RECORDS)
        ->and($recorded)->toBeTrue()
        ->and(contractCorrectionRows())->toBe($before);
});

test('[U6-3] 修正は、渡した契約が古くても、ロックの中で読み直した開始日で判定する', function () {
    $contract = contractCorrectionContract();
    $stale = Contract::query()->findOrFail($contract->id);
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);
    // 別の修正が、開始日を今日より前へ直した
    correctContractKeeping($contract, '2027-03-01', '2028-02-29');

    expectContractCorrectionRejected(fn () => correctContractKeeping($stale, '2027-04-01', '2028-03-31'), CorrectContract::STARTED);
});

test('[U6-4] 直した値が登録の規則に反すると、操作の例外の文で拒否され、何も変わらない', function (Closure $correct, string $message) {
    $contract = contractCorrectionContract();
    $project = Project::factory()->createOne();
    $engineer = Engineer::factory()->createOne();
    // 直した先の組み合わせ（別の案件・別のエンジニアの agent_engineer）の、1月1日〜5月15日の契約
    contractCorrectionContract(['project_id' => $project->id, 'engineer_id' => $engineer->id, 'start_date' => '2027-01-01', 'end_date' => '2027-05-15']);
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);

    expectContractCorrectionRejected(fn () => $correct($contract, $project, $engineer), $message);
})->with([
    '直した先の組み合わせの契約と同じ暦月に掛かる' => [
        fn (Contract $contract, Project $project, Engineer $engineer) => correctContract($contract, $project, $engineer, ContractPartyType::AgentEngineer, '2027-05-20', '2028-03-31'),
        CONTRACT_CORRECTION_RULE_SAME_MONTH,
    ],
    '直した先の組み合わせの契約と期間が重なる' => [
        fn (Contract $contract, Project $project, Engineer $engineer) => correctContract($contract, $project, $engineer, ContractPartyType::AgentEngineer, '2027-04-01', '2028-03-31'),
        CONTRACT_CORRECTION_RULE_OVERLAP,
    ],
    '終了日が開始日より前' => [
        fn (Contract $contract) => correctContractKeeping($contract, '2027-04-01', '2027-03-31'),
        CONTRACT_CORRECTION_RULE_PERIOD,
    ],
    '単価0円' => [
        fn (Contract $contract) => correctContractKeeping($contract, '2027-04-01', '2028-03-31', new ContractTerms(0, 140, 180, 30)),
        CONTRACT_CORRECTION_RULE_RATE,
    ],
]);

test('[U6-4] 直した先の組み合わせの契約と別の月なら直せ、組み合わせのどれかが違えば同じ期間でも直せる', function (string $start, ContractPartyType $partyType) {
    $contract = contractCorrectionContract();
    $project = Project::factory()->createOne();
    $engineer = Engineer::factory()->createOne();
    contractCorrectionContract(['project_id' => $project->id, 'engineer_id' => $engineer->id, 'start_date' => '2027-01-01', 'end_date' => '2027-05-15']);
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);

    correctContract($contract, $project, $engineer, $partyType, $start, '2028-03-31');

    expect(Contract::query()->findOrFail($contract->id)->only(['project_id', 'engineer_id', 'contract_party_type']))
        ->toBe(['project_id' => $project->id, 'engineer_id' => $engineer->id, 'contract_party_type' => $partyType]);
})->with([
    '翌月1日から' => ['2027-06-01', ContractPartyType::AgentEngineer],
    '組み合わせが違う' => ['2027-04-01', ContractPartyType::AgentClient],
]);

test('[U6-1] 例外の文は日本語で、ほかの規則の文と違う', function () {
    $messages = [CorrectContract::STARTED, CorrectContract::HAS_WORK_RECORDS, ContractRules::ENGINEER_CHANGED, CONTRACT_CORRECTION_RULE_PERIOD, CONTRACT_CORRECTION_RULE_RATE, CONTRACT_CORRECTION_RULE_OVERLAP, CONTRACT_CORRECTION_RULE_SAME_MONTH];

    expect(array_unique($messages))->toHaveCount(count($messages));
    foreach ([CorrectContract::STARTED, CorrectContract::HAS_WORK_RECORDS, ContractRules::ENGINEER_CHANGED] as $message) {
        expect($message)->toMatch('/\p{Han}/u')->toMatch('/\p{Hiragana}/u');
    }
});

// ---- 画面 ----

// 足したルートすべて（メソッド・ルート名）
dataset('contract correction routes', [
    '修正の画面' => ['get', 'agent.clients.contracts.edit'],
    '修正' => ['put', 'agent.clients.contracts.update'],
]);

test('修正の画面は、オーナーとエージェントだけが開け、ほかのロールは 403', function (string $method, string $name, UserRole $role) {
    $contract = contractCorrectionContract();
    $input = contractCorrectionInput($contract->project()->sole(), $contract->engineer()->sole());
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);
    $before = contractCorrectionRows();
    actingAs(contractCorrectionEditor($role));

    $response = contractCorrectionRequest($method, route($name, $contract), [...$input, ...OpenedRows::field($contract)]);

    if (! in_array($role, CONTRACT_CORRECTION_ROLES, true)) {
        $response->assertForbidden();
        expect(contractCorrectionRows())->toBe($before);
    } elseif ($method === 'get') {
        $response->assertOk();
    } else {
        $response->assertRedirect(route('agent.clients.contracts.show', $contract));
        expect($response->headers->get('Location'))->not->toContain('/login')
            ->and(contractCorrectionRows())->not->toBe($before);
    }
})->with('contract correction routes')->with(UserRole::cases());

test('Policy が拒否すると、オーナーとエージェントでも、修正の画面は 403 で、行は変わらない', function (string $method, string $name, UserRole $role) {
    $contract = contractCorrectionContract();
    $input = contractCorrectionInput($contract->project()->sole(), $contract->engineer()->sole());
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);
    $before = contractCorrectionRows();
    Gate::before(fn (): bool => false);
    actingAs(contractCorrectionEditor($role));

    contractCorrectionRequest($method, route($name, $contract), $input)->assertForbidden();

    expect(contractCorrectionRows())->toBe($before);
})->with('contract correction routes')->with(CONTRACT_CORRECTION_ROLES);

test('修正は、その契約の update で判定する', function (string $method, string $name) {
    $contract = contractCorrectionContract();
    $other = contractCorrectionContract();
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);
    $before = contractCorrectionRows();
    actingAs(contractCorrectionEditor());

    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof Contract && $arguments[0]->is($contract) ? false : null);
    contractCorrectionRequest($method, route($name, $contract), contractCorrectionInput($contract->project()->sole(), $contract->engineer()->sole()))->assertForbidden();
    expect(contractCorrectionRows())->toBe($before);
    get(route('agent.clients.contracts.show', $contract))->assertOk();

    $response = contractCorrectionRequest($method, route($name, $other), [...contractCorrectionInput($other->project()->sole(), $other->engineer()->sole()), ...OpenedRows::field($other)]);
    $method === 'get' ? $response->assertOk() : $response->assertRedirect(route('agent.clients.contracts.show', $other));
})->with('contract correction routes');

test('修正の画面を未ログインで開くと、ログイン画面へ送られ、行は変わらない', function (string $method, string $name) {
    $contract = contractCorrectionContract();
    $before = contractCorrectionRows();

    contractCorrectionRequest($method, route($name, $contract), contractCorrectionInput($contract->project()->sole(), $contract->engineer()->sole()))
        ->assertRedirect('/login');
    contractCorrectionRequest($method, route($name, $contract->id + 1000))->assertRedirect('/login');

    expect(contractCorrectionRows())->toBe($before);
})->with('contract correction routes');

test('範囲外のロールには、契約の id が有っても無くても 403 で、オーナーとエージェントには存在しない契約は 404', function (string $method, string $name) {
    $contract = contractCorrectionContract();
    $input = contractCorrectionInput($contract->project()->sole(), $contract->engineer()->sole());
    $before = contractCorrectionRows();

    foreach (CONTRACT_CORRECTION_OTHER_ROLES as $role) {
        actingAs(contractCorrectionEditor($role));
        contractCorrectionRequest($method, route($name, $contract), $input)->assertForbidden();
        contractCorrectionRequest($method, route($name, $contract->id + 1000), $input)->assertForbidden();
    }
    foreach (CONTRACT_CORRECTION_ROLES as $role) {
        actingAs(contractCorrectionEditor($role));
        contractCorrectionRequest($method, route($name, $contract->id + 1000), $input)->assertNotFound();
    }

    expect(contractCorrectionRows())->toBe($before);
})->with('contract correction routes');

test('[U6-3] 契約の詳細に「登録内容を修正する」のリンクが出るのは、今日が開始日より前のときだけ', function (string $today, bool $shown) {
    $contract = contractCorrectionContract();
    contractCorrectionTravel($today);
    actingAs(contractCorrectionEditor());

    $html = (string) get(route('agent.clients.contracts.show', $contract))->assertOk()
        ->assertSee('<a href="'.route('agent.clients.contracts.terms.edit', $contract).'" class="link">条件を変更する</a>', false)
        ->assertSee('<a href="'.route('agent.clients.contracts.early-end.edit', $contract).'" class="link">途中終了する</a>', false)
        ->getContent();

    $link = '<a href="'.route('agent.clients.contracts.edit', $contract).'" class="link">登録内容を修正する</a>';
    expect(str_contains($html, $link))->toBe($shown)
        ->and(str_contains($html, route('agent.clients.contracts.edit', $contract)))->toBe($shown);
})->with([
    '開始日の前日（日本時間の23時30分）' => ['2027-03-31 23:30:00', true],
    '開始日の当日（日本時間の0時30分）' => ['2027-04-01 00:30:00', false],
    '期間の後' => ['2028-05-01 12:00:00', false],
]);

test('[U6-3] 開始日以後に修正の画面を開くと、form が無く、理由と条件の変更・途中終了へのリンクだけが出る', function (string $today) {
    $contract = contractCorrectionContract();
    contractCorrectionTravel($today);
    actingAs(contractCorrectionEditor());

    $response = get(route('agent.clients.contracts.edit', $contract))->assertOk()
        ->assertSee(CorrectContract::STARTED)
        ->assertSee('<a href="'.route('agent.clients.contracts.terms.edit', $contract).'" class="link">条件を変更する</a>', false)
        ->assertSee('<a href="'.route('agent.clients.contracts.early-end.edit', $contract).'" class="link">途中終了する</a>', false);
    $html = (string) $response->getContent();

    // ログアウトのフォームだけ。本文の枠の中のリンクは2つだけ
    expect(substr_count($html, '<form'))->toBe(1)
        ->and(contractCorrectionForm($html, route('agent.clients.contracts.update', $contract))[0])->toBe(0);
    $links = contractCorrectionXPath($html)->query('//main//a');
    expect($links === false ? 0 : $links->length)->toBe(2);
})->with(['開始日の当日' => '2027-04-01 00:00:00', '開始日の後' => '2027-06-15 12:00:00']);

test('[U6-3] 今日が開始日の当日か後の契約を送って直そうとすると、操作の例外の文が出て、何も変わらない', function () {
    $contract = contractCorrectionContract();
    $input = contractCorrectionInput(Project::factory()->createOne(), Engineer::factory()->createOne());
    contractCorrectionTravel('2027-04-01 00:30:00');
    $before = contractCorrectionRows();
    actingAs(contractCorrectionEditor());

    $response = from(route('agent.clients.contracts.edit', $contract))->followingRedirects()
        ->put(route('agent.clients.contracts.update', $contract), [...$input, ...OpenedRows::field($contract)]);

    $response->assertOk()->assertSee(contractCorrectionRuleError(CorrectContract::STARTED), false);
    // 理由の文は誤りの表示の1回だけ（直せない形の段落で、同じ文をもう1回出さない。PR2 の全体レビューの推奨）
    expect(substr_count((string) $response->getContent(), e(CorrectContract::STARTED)))->toBe(1)
        ->and(substr_count((string) $response->getContent(), '<form'))->toBe(1)
        ->and(contractCorrectionRows())->toBe($before);
});

test('開始日以後の修正の画面は、理由の文を1回だけ出す', function () {
    $contract = contractCorrectionContract();
    contractCorrectionTravel('2027-04-01 00:30:00');
    actingAs(contractCorrectionEditor());

    $html = (string) get(route('agent.clients.contracts.edit', $contract))->assertOk()->getContent();
    expect(substr_count($html, e(CorrectContract::STARTED)))->toBe(1);
});

test('開始日以後の修正の画面に、ほかの拒否の文（エンジニアが替わった）で戻ったときは、その文と理由の文を1回ずつ出す', function () {
    $contract = contractCorrectionContract();
    contractCorrectionTravel('2027-04-01 00:30:00');
    actingAs(contractCorrectionEditor());

    // 拒否されて戻ったときの誤りの表示（操作の例外の文を、コントローラーと同じ形で付けて修正の画面へ戻す）
    Route::get('/contract-correction-error-probe', fn () => redirect()->route('agent.clients.contracts.edit', $contract)
        ->withErrors([ContractRequest::RULE_ERROR => ContractRules::ENGINEER_CHANGED]))->middleware('web');
    $html = (string) followingRedirects()->get('/contract-correction-error-probe')->assertOk()->getContent();

    expect($html)->toContain(contractCorrectionRuleError(ContractRules::ENGINEER_CHANGED))
        ->and(substr_count($html, e(ContractRules::ENGINEER_CHANGED)))->toBe(1)
        ->and(substr_count($html, e(CorrectContract::STARTED)))->toBe(1);
});

test('修正の画面は、今の値を入れた全項目の欄を出し、CSRF のトークンと PUT の指定を付けてその契約へ送る', function () {
    $client = Client::factory()->createOne(['name' => '株式会社<b>修正</b>']);
    $project = Project::factory()->for($client)->createOne(['title' => '基幹<b>"システム"</b>']);
    $otherProject = Project::factory()->for(Client::factory()->state(['name' => '別の会社']))->createOne(['title' => '別の案件']);
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '山田 <b>太郎</b>', 'email' => 'yamada@example.com']))->createOne();
    $contract = contractCorrectionContract(['project_id' => $project->id, 'engineer_id' => $engineer->id]);
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);
    actingAs(contractCorrectionEditor());

    $response = get(route('agent.clients.contracts.edit', $contract))->assertOk()
        ->assertSeeInOrder([
            '<option value="'.$project->id.'" selected>'.e('基幹<b>"システム"</b>（株式会社<b>修正</b>）').'</option>',
            '<option value="'.$otherProject->id.'" >別の案件（別の会社）</option>',
            '<option value="'.$engineer->id.'" selected>'.e('山田 <b>太郎</b>').'（yamada@example.com）</option>',
        ], false)
        ->assertSee('href="'.route('agent.clients.contracts.show', $contract).'"', false);
    $html = (string) $response->getContent();
    PageHeading::assertOne($html, $project->title.'の契約（山田 <b>太郎</b>）の登録内容の修正');

    // 案件・エンジニアは選択欄で送る。隠し入力で id を送らない
    expect(contractCorrectionForm($html, route('agent.clients.contracts.update', $contract)))
        ->toBe([1, ['_token' => session()->token(), '_method' => 'PUT', ...OpenedRows::field($contract)]])
        ->and(contractCorrectionFieldValues($html))->toBe([
            'project_id' => (string) $project->id,
            'engineer_id' => (string) $engineer->id,
            'contract_party_type' => 'agent_engineer',
            'start_date' => '2027-04-01',
            'end_date' => '2028-03-31',
            'rate' => '500000',
            'settlement_min' => '140',
            'settlement_max' => '180',
            'payment_terms_days' => '30',
        ])
        ->and($html)->not->toContain('<b>');
});

test('[U6-1] 修正の画面から全項目を直すと、詳細へ移って通知表示と直した値が出て、行の数は変わらない', function (UserRole $role) {
    $contract = contractCorrectionContract();
    $other = contractCorrectionContract(['start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
    $project = Project::factory()->createOne(['title' => '直した先の案件']);
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '直した先の人']))->createOne();
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);
    $before = contractCorrectionRows();
    actingAs(contractCorrectionEditor($role));

    // 本文の id は使わない
    put(route('agent.clients.contracts.update', $contract), [...OpenedRows::field($contract), ...contractCorrectionInput($project, $engineer), 'id' => $other->id])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('agent.clients.contracts.show', $contract));

    $expected = $before;
    $expected[0] = [
        'id' => $contract->id,
        'project_id' => $project->id,
        'engineer_id' => $engineer->id,
        'contract_party_type' => ContractPartyType::ClientEngineerDirect,
        'start_date' => '2027-05-01',
        'end_date' => '2027-10-31',
        'rate' => 700000,
        'settlement_min' => null,
        'settlement_max' => null,
        'payment_terms_days' => 45,
    ];
    expect(contractCorrectionRows())->toBe($expected);

    get(route('agent.clients.contracts.show', $contract))->assertOk()
        ->assertSee('<p role="'.Notice::ROLE.'" class="alert alert-success">登録内容を修正しました。</p>', false)
        ->assertSeeInOrder([
            '案件', '直した先の案件',
            'エンジニア', '直した先の人',
            '当事者の組み合わせ', 'クライアント-エンジニア間の直接契約条件',
            '期間', '2027年5月1日〜2027年10月31日',
            '単価（月額・税抜）', '700,000円',
            '精算幅', 'なし（固定の月額）',
            '支払いサイト', '45日（月末締め）',
        ]);
})->with(CONTRACT_CORRECTION_ROLES);

test('[U6-4] 修正の画面で規則に反する値を送ると、操作の例外の文が出て、入力が残り、何も変わらない', function (array $input, string $message) {
    /** @var array<string, string> $input */
    $contract = contractCorrectionContract();
    $project = Project::factory()->createOne();
    $engineer = Engineer::factory()->createOne();
    contractCorrectionContract(['project_id' => $project->id, 'engineer_id' => $engineer->id, 'start_date' => '2027-01-01', 'end_date' => '2027-05-15']);
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);
    $before = contractCorrectionRows();
    actingAs(contractCorrectionEditor());
    $sent = [...contractCorrectionInput($project, $engineer), 'contract_party_type' => 'agent_engineer', ...$input];

    $response = from(route('agent.clients.contracts.edit', $contract))->followingRedirects()
        ->put(route('agent.clients.contracts.update', $contract), [...$sent, ...OpenedRows::field($contract)]);

    $response->assertOk()->assertSee(contractCorrectionRuleError($message), false);
    expect(contractCorrectionFieldValues((string) $response->getContent()))->toBe($sent)
        ->and(contractCorrectionRows())->toBe($before);
})->with([
    '直した先の組み合わせの契約と同じ暦月に掛かる' => [['start_date' => '2027-05-20'], CONTRACT_CORRECTION_RULE_SAME_MONTH],
    '終了日が開始日より前' => [['start_date' => '2027-06-01', 'end_date' => '2027-05-31'], CONTRACT_CORRECTION_RULE_PERIOD],
    '単価0円' => [['start_date' => '2027-06-01', 'rate' => '0'], CONTRACT_CORRECTION_RULE_RATE],
]);

test('誤りの入力で直すと、日本語の誤りの文が欄に付き、操作を呼ばず、行は変わらない', function (string $field, string $value, string $message) {
    $contract = contractCorrectionContract();
    contractCorrectionTravel(CONTRACT_CORRECTION_DAY_BEFORE);
    $before = contractCorrectionRows();
    actingAs(contractCorrectionEditor());
    forbidCorrectContract();

    $response = from(route('agent.clients.contracts.edit', $contract))->followingRedirects()
        ->put(route('agent.clients.contracts.update', $contract), [...OpenedRows::field($contract), ...contractCorrectionInput($contract->project()->sole(), $contract->engineer()->sole()), $field => $value]);

    $response->assertOk()->assertSee($message);
    expect((string) $response->getContent())->toContain('aria-invalid="true" aria-describedby="error-'.$field.'"')
        ->and(contractCorrectionRows())->toBe($before);
})->with([
    '案件が空' => ['project_id', '', '案件を選んでください。'],
    '存在しない案件' => ['project_id', '999999', '案件は選択肢から選んでください。'],
    'エンジニアが空' => ['engineer_id', '', 'エンジニアを選んでください。'],
    '存在しないエンジニア' => ['engineer_id', '999999', 'エンジニアは選択肢から選んでください。'],
    '組み合わせが3つ以外' => ['contract_party_type', 'other', '当事者の組み合わせは選択肢から選んでください。'],
    '開始日が日付でない' => ['start_date', 'abc', '開始日は日付（例: 2027-04-01）で入力してください。'],
    '単価が 4294967296' => ['rate', '4294967296', '単価は 4294967295 以下で入力してください。'],
    '支払いサイトが 65536' => ['payment_terms_days', '65536', '支払いサイトは 65535 以下で入力してください。'],
]);

test('修正は、操作のトランザクションだけを始め、外側のトランザクションで包まない（拒否の経路でも）', function (array $input, string $today, int $expected, bool $rejected) {
    /** @var array<string, string> $input */
    // 操作はロックの中で読み直す。外側のトランザクションの中で呼ぶと、読み取りの時点がロックの前に決まりうる（ContractRules）
    $contract = contractCorrectionContract();
    contractCorrectionTravel($today);
    actingAs(contractCorrectionEditor());
    $begun = 0;
    Event::listen(TransactionBeginning::class, function () use (&$begun): void {
        $begun++;
    });

    $response = put(route('agent.clients.contracts.update', $contract), [...OpenedRows::field($contract), ...contractCorrectionInput($contract->project()->sole(), $contract->engineer()->sole()), ...$input])
        ->assertRedirect();
    $rejected ? $response->assertSessionHasErrors(ContractRequest::RULE_ERROR) : $response->assertSessionHasNoErrors();

    expect($begun)->toBe($expected);
})->with([
    '直せる' => [[], CONTRACT_CORRECTION_DAY_BEFORE, 1, false],
    // 開始日より前かは、ロックの中で読み直した開始日で確かめる。拒否でも操作のトランザクションの1回だけ
    'ロックの中で拒否（開始日の当日）' => [[], '2027-04-01 00:30:00', 1, true],
    // 入力の値だけで決まる規則は、トランザクションを始める前に拒否する
    'トランザクションの前に拒否（終了日が開始日より前）' => [['start_date' => '2027-06-01', 'end_date' => '2027-05-31'], CONTRACT_CORRECTION_DAY_BEFORE, 0, true],
]);

test('ContractCorrectionRequest を、契約だけを結び付けるルートの外で使うと、判定に落とさず例外にする', function (string $uri) {
    Route::put($uri, fn (ContractCorrectionRequest $request): string => 'ok')->middleware(['web', 'auth']);
    actingAs(contractCorrectionEditor());
    $contract = contractCorrectionContract();

    $response = put(str_replace(['{project}', '{contract}'], [(string) $contract->project_id, (string) $contract->id], $uri), contractCorrectionInput($contract->project()->sole(), $contract->engineer()->sole()));

    $response->assertInternalServerError();
    expect($response->exception)->toBeInstanceOf(LogicException::class)
        ->and($response->exception?->getMessage())->toBe('ContractCorrectionRequest を、契約だけを結び付けるルートの外で使っている');
})->with([
    '{contract} が文字列のまま' => ['/contract-correction-probe/{contract}'],
    '{project} と {contract} が文字列のまま' => ['/contract-correction-probe/{project}/{contract}'],
    'どちらも無い' => ['/contract-correction-probe-none'],
]);
