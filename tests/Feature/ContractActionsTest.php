<?php

use App\Actions\ChangeContractTerms;
use App\Actions\ContractTerms;
use App\Actions\EndContractEarly;
use App\Actions\RegisterContract;
use App\Enums\ContractPartyType;
use App\Exceptions\ContractRuleViolationException;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\OpenedRows;

// 契約の登録・条件の変更・途中終了の操作（ExecPlan 010 U3。project-contract-lifecycle.md「4.3」「4.4」）。
// テストの名前の先頭の [U3-n] は、ExecPlan の受け入れ条件の [U3] の n 行目。
// 拒否は、例外の文で反した規則を見分け、contracts の行が数も値も操作の前と同じことを確かめる

uses(RefreshDatabase::class);

// 規則ごとの例外の文（テストは文で規則を見分ける）
const RULE_PERIOD = '終了日が開始日より前です。終了日は開始日以降の日にしてください。';
const RULE_RATE = '単価は1円以上にしてください。';
const RULE_SETTLEMENT_PAIR = '精算幅は、下限と上限の両方を入れるか、両方とも空にしてください。';
const RULE_SETTLEMENT_NEGATIVE = '精算幅は0時間以上にしてください。';
const RULE_SETTLEMENT_ORDER = '精算幅の下限は上限以下にしてください。';
const RULE_PAYMENT_TERMS = '支払いサイトは0日以上にしてください。';
const RULE_OVERLAP = '同じ案件・エンジニア・当事者の組み合わせで、期間の重なる契約があります。';
const RULE_SAME_MONTH = '同じ案件・エンジニア・当事者の組み合わせの別の契約と、同じ月に掛かります。1つの月に掛けられる契約は、組み合わせごとに1つです。';
const RULE_CHANGE_FIRST_DAY = '条件を変える日（新しい条件の開始日）は、毎月1日にしてください。';
const RULE_CHANGE_WITHIN = '新しい条件の開始日は、今の契約の開始日の翌日から終了日までの日にしてください。';
const RULE_END_EARLY_BEFORE_END = '途中終了の日は、今の終了日より前の日にしてください。';
const RULE_CHANGE_UNCHANGED = '条件も終了日も今の契約と同じです。変える値を入れてください。';

function contractDay(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date);
}

function contractTerms(int $rate = 600000, ?int $min = 140, ?int $max = 180, int $days = 30): ContractTerms
{
    return new ContractTerms($rate, $min, $max, $days);
}

/**
 * 契約を登録する（組み合わせは既定で agent_engineer）
 */
function registerContract(
    Engineer $engineer,
    Project $project,
    string $start,
    string $end,
    ?ContractTerms $terms = null,
    ContractPartyType $partyType = ContractPartyType::AgentEngineer,
): Contract {
    return app(RegisterContract::class)->handle(
        $engineer,
        $project,
        $partyType,
        contractDay($start),
        contractDay($end),
        $terms ?? contractTerms(),
    );
}

function changeContractTerms(Contract $contract, string $start, string $end, ?ContractTerms $terms = null): Contract
{
    return app(ChangeContractTerms::class)->handle($contract, OpenedRows::key($contract), contractDay($start), contractDay($end), $terms ?? contractTerms(650000));
}

function endContractEarly(Contract $contract, string $end): Contract
{
    return app(EndContractEarly::class)->handle($contract, OpenedRows::key($contract), contractDay($end));
}

/**
 * contracts の全行の全列（id の順）
 *
 * @return list<array<mixed>>
 */
function contractRows(): array
{
    $rows = [];
    foreach (DB::table('contracts')->orderBy('id')->get() as $row) {
        $rows[] = get_object_vars($row);
    }

    return $rows;
}

/**
 * 操作が、指定の文の ContractRuleViolationException で拒否され、contracts の行が数も値も変わらないことを確かめる
 */
function expectContractRejected(Closure $operation, string $message): void
{
    $before = contractRows();
    $thrown = null;

    try {
        $operation();
    } catch (ContractRuleViolationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ContractRuleViolationException::class)
        ->and($thrown?->getMessage())->toBe($message)
        ->and(contractRows())->toBe($before);
}

/**
 * 契約の期間（開始日と終了日の文字列）
 *
 * @return array{string, string}
 */
function contractPeriod(Contract $contract): array
{
    $fresh = Contract::query()->findOrFail($contract->id);

    return [$fresh->start_date->toDateString(), $fresh->end_date->toDateString()];
}

/**
 * 契約の相手のエンジニアと案件を1組作る
 *
 * @return array{Engineer, Project}
 */
function contractParties(): array
{
    return [Engineer::factory()->createOne(), Project::factory()->createOne()];
}

test('[U3-1] 正常系の通し: 1月1日〜12月31日の契約を4月1日から新しい条件に変え、新契約を9月15日で途中終了する', function () {
    [$engineer, $project] = contractParties();
    $old = registerContract($engineer, $project, '2027-01-01', '2027-12-31', contractTerms(600000, 140, 180, 30));

    $new = changeContractTerms($old, '2027-04-01', '2027-12-31', contractTerms(650000, null, null, 45));

    $read = fn (Contract $contract): array => [
        'project_id' => $contract->project_id,
        'engineer_id' => $contract->engineer_id,
        'contract_party_type' => $contract->contract_party_type,
        'start_date' => $contract->start_date->toDateString(),
        'end_date' => $contract->end_date->toDateString(),
        'rate' => $contract->rate,
        'settlement_min' => $contract->settlement_min,
        'settlement_max' => $contract->settlement_max,
        'payment_terms_days' => $contract->payment_terms_days,
    ];
    $common = [
        'project_id' => $project->id,
        'engineer_id' => $engineer->id,
        'contract_party_type' => ContractPartyType::AgentEngineer,
    ];
    $contracts = Contract::query()->orderBy('start_date')->get();

    expect($contracts)->toHaveCount(2)
        ->and($contracts[0]->id)->toBe($old->id)
        ->and($read($contracts[0]))->toBe($common + [
            'start_date' => '2027-01-01',
            'end_date' => '2027-03-31',
            'rate' => 600000,
            'settlement_min' => 140,
            'settlement_max' => 180,
            'payment_terms_days' => 30,
        ])
        ->and($contracts[1]->id)->toBe($new->id)
        ->and($read($contracts[1]))->toBe($common + [
            'start_date' => '2027-04-01',
            'end_date' => '2027-12-31',
            'rate' => 650000,
            'settlement_min' => null,
            'settlement_max' => null,
            'payment_terms_days' => 45,
        ]);

    $before = contractRows();
    $ended = endContractEarly($new, '2027-09-15');
    $after = contractRows();
    $withoutEndAndUpdated = fn (array $row): array => array_diff_key($row, ['end_date' => true, 'updated_at' => true]);

    expect($ended->id)->toBe($new->id)
        ->and(contractPeriod($new))->toBe(['2027-04-01', '2027-09-15'])
        ->and($after)->toHaveCount(2)
        ->and($after[0])->toBe($before[0])
        ->and($withoutEndAndUpdated($after[1]))->toBe($withoutEndAndUpdated($before[1]));
});

test('[U3-2] 登録は、終了日・精算幅・単価・支払いサイトの値が規則に反すると拒否する', function (string $start, string $end, ContractTerms $terms, string $message) {
    [$engineer, $project] = contractParties();
    expectContractRejected(fn () => registerContract($engineer, $project, $start, $end, $terms), $message);
    expect(Contract::query()->count())->toBe(0);
})->with([
    '終了日が開始日より前' => ['2027-01-10', '2027-01-09', contractTerms(), RULE_PERIOD],
    '精算幅が下限だけ' => ['2027-01-01', '2027-12-31', contractTerms(min: 140, max: null), RULE_SETTLEMENT_PAIR],
    '精算幅が上限だけ' => ['2027-01-01', '2027-12-31', contractTerms(min: null, max: 180), RULE_SETTLEMENT_PAIR],
    '精算幅の下限が上限より大きい' => ['2027-01-01', '2027-12-31', contractTerms(min: 181, max: 180), RULE_SETTLEMENT_ORDER],
    '単価が0円' => ['2027-01-01', '2027-12-31', contractTerms(rate: 0), RULE_RATE],
    '単価が負' => ['2027-01-01', '2027-12-31', contractTerms(rate: -1), RULE_RATE],
    '精算幅の下限が負' => ['2027-01-01', '2027-12-31', contractTerms(min: -1, max: 180), RULE_SETTLEMENT_NEGATIVE],
    '精算幅の上限が負（下限は0）' => ['2027-01-01', '2027-12-31', contractTerms(min: 0, max: -1), RULE_SETTLEMENT_NEGATIVE],
    '支払いサイトが負' => ['2027-01-01', '2027-12-31', contractTerms(days: -1), RULE_PAYMENT_TERMS],
]);

test('[U3-2] 条件の変更は、終了日・精算幅・単価・支払いサイトの値が規則に反すると拒否する', function (string $end, ContractTerms $terms, string $message) {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, '2027-01-01', '2027-12-31');

    expectContractRejected(fn () => changeContractTerms($contract, '2027-04-01', $end, $terms), $message);
    expect(Contract::query()->count())->toBe(1)
        ->and(contractPeriod($contract))->toBe(['2027-01-01', '2027-12-31']);
})->with([
    '新しい終了日が新しい開始日より前' => ['2027-03-31', contractTerms(), RULE_PERIOD],
    '精算幅が下限だけ' => ['2027-12-31', contractTerms(min: 140, max: null), RULE_SETTLEMENT_PAIR],
    '精算幅が上限だけ' => ['2027-12-31', contractTerms(min: null, max: 180), RULE_SETTLEMENT_PAIR],
    '精算幅の下限が上限より大きい' => ['2027-12-31', contractTerms(min: 181, max: 180), RULE_SETTLEMENT_ORDER],
    '単価が0円' => ['2027-12-31', contractTerms(rate: 0), RULE_RATE],
    '精算幅の下限が負' => ['2027-12-31', contractTerms(min: -1, max: 180), RULE_SETTLEMENT_NEGATIVE],
    '精算幅の上限が負（下限は0）' => ['2027-12-31', contractTerms(min: 0, max: -1), RULE_SETTLEMENT_NEGATIVE],
    '支払いサイトが負' => ['2027-12-31', contractTerms(days: -1), RULE_PAYMENT_TERMS],
]);

test('[U3-2] 単価1円・精算幅0時間・支払いサイト0日と、精算幅の無い固定の月額、1日だけの期間は、登録も条件の変更も通る', function () {
    [$engineer, $project] = contractParties();
    $registered = registerContract($engineer, $project, '2027-01-01', '2027-06-30', contractTerms(1, 0, 0, 0));
    $oneDay = registerContract($engineer, $project, '2027-08-01', '2027-08-01', contractTerms(1, null, null, 0));
    $changed = changeContractTerms($registered, '2027-04-01', '2027-04-01', contractTerms(1, 0, 0, 0));
    $fixed = registerContract($engineer, $project, '2027-01-01', '2027-12-31', contractTerms(1, null, null, 0), ContractPartyType::AgentClient);

    foreach ([$registered, $oneDay, $changed, $fixed] as $contract) {
        $fresh = Contract::query()->findOrFail($contract->id);
        expect($fresh->rate)->toBe(1)
            ->and($fresh->payment_terms_days)->toBe(0);
    }
    expect(Contract::query()->findOrFail($changed->id)->settlement_min)->toBe(0)
        ->and(Contract::query()->findOrFail($changed->id)->settlement_max)->toBe(0)
        ->and(Contract::query()->findOrFail($fixed->id)->settlement_min)->toBeNull()
        ->and(contractPeriod($registered))->toBe(['2027-01-01', '2027-03-31'])
        ->and(contractPeriod($changed))->toBe(['2027-04-01', '2027-04-01'])
        ->and(contractPeriod($oneDay))->toBe(['2027-08-01', '2027-08-01'])
        ->and(Contract::query()->count())->toBe(4);
});

test('[U3-3] 登録は、同じ組み合わせで期間が1日でも重なる契約があれば拒否する', function (string $existingStart, string $existingEnd, string $start, string $end) {
    [$engineer, $project] = contractParties();
    registerContract($engineer, $project, $existingStart, $existingEnd);

    expectContractRejected(fn () => registerContract($engineer, $project, $start, $end), RULE_OVERLAP);
})->with([
    '後ろの契約の終了日と同じ日に始まる' => ['2027-01-01', '2027-03-31', '2027-03-31', '2027-06-30'],
    '前の契約の開始日と同じ日に終わる' => ['2027-04-01', '2027-06-30', '2027-01-01', '2027-04-01'],
    '今の契約の中に収まる' => ['2027-01-01', '2027-12-31', '2027-05-01', '2027-05-31'],
    '今の契約を覆う' => ['2027-04-01', '2027-04-30', '2027-01-01', '2027-12-31'],
    '同じ期間（開始日を1日ずらす）' => ['2027-01-01', '2027-12-31', '2027-01-02', '2027-12-31'],
    'うるう年の2月29日に終わる契約に、2月29日から' => ['2028-01-01', '2028-02-29', '2028-02-29', '2028-05-31'],
]);

test('[U3-3] 3月31日に終わる契約の翌日の4月1日から、間を空けずに登録できる（うるう年の2月29日の翌日の3月1日も）', function (string $existingEnd, string $start) {
    [$engineer, $project] = contractParties();
    $existing = registerContract($engineer, $project, '2027-01-01', $existingEnd);

    $next = registerContract($engineer, $project, $start, '2028-12-31');

    expect(Contract::query()->count())->toBe(2)
        ->and(contractPeriod($existing)[1])->toBe($existingEnd)
        ->and(contractPeriod($next)[0])->toBe($start);
})->with([
    '3月31日の翌日' => ['2027-03-31', '2027-04-01'],
    'うるう年の2月29日の翌日' => ['2028-02-29', '2028-03-01'],
]);

test('[U3-3] 月の途中で終わる契約の翌日に始まる登録は、暦月の規則で拒否する', function (string $existingEnd, string $start) {
    [$engineer, $project] = contractParties();
    registerContract($engineer, $project, '2027-01-01', $existingEnd);

    expectContractRejected(fn () => registerContract($engineer, $project, $start, '2028-12-31'), RULE_SAME_MONTH);
})->with([
    '3月15日の翌日' => ['2027-03-15', '2027-03-16'],
    'うるう年の2月28日の翌日の2月29日' => ['2028-02-28', '2028-02-29'],
]);

test('[U3-4] 1月1日〜3月15日の契約がある組み合わせに、3月20日開始の登録は同じ暦月に掛かるので拒否する', function () {
    [$engineer, $project] = contractParties();
    registerContract($engineer, $project, '2027-01-01', '2027-03-15');

    expectContractRejected(fn () => registerContract($engineer, $project, '2027-03-20', '2027-12-31'), RULE_SAME_MONTH);
});

test('[U3-4] 1月1日〜3月15日の契約がある組み合わせに、4月1日開始と5月15日開始は登録できる', function (string $start) {
    [$engineer, $project] = contractParties();
    registerContract($engineer, $project, '2027-01-01', '2027-03-15');

    $next = registerContract($engineer, $project, $start, '2027-12-31');

    expect(Contract::query()->count())->toBe(2)
        ->and(contractPeriod($next))->toBe([$start, '2027-12-31']);
})->with(['4月1日' => '2027-04-01', '5月15日' => '2027-05-15']);

test('[U3-5] 4月15日〜12月31日の契約がある組み合わせに、1月1日〜4月10日は後ろの契約と同じ暦月に掛かるので拒否する', function () {
    [$engineer, $project] = contractParties();
    registerContract($engineer, $project, '2027-04-15', '2027-12-31');

    expectContractRejected(fn () => registerContract($engineer, $project, '2027-01-01', '2027-04-10'), RULE_SAME_MONTH);
});

test('[U3-5] 4月15日〜12月31日の契約がある組み合わせに、1月1日〜3月31日は登録できる', function () {
    [$engineer, $project] = contractParties();
    registerContract($engineer, $project, '2027-04-15', '2027-12-31');

    $earlier = registerContract($engineer, $project, '2027-01-01', '2027-03-31');

    expect(Contract::query()->count())->toBe(2)
        ->and(contractPeriod($earlier))->toBe(['2027-01-01', '2027-03-31']);
});

test('[U3-6] 組み合わせの最初の契約は、月の何日に始まってもよい', function (string $start) {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, $start, '2027-12-31');

    expect(contractPeriod($contract))->toBe([$start, '2027-12-31']);
})->with(['1月17日' => '2027-01-17', '2月28日' => '2027-02-28', '3月31日' => '2027-03-31']);

test('[U3-6] 組み合わせ（案件・エンジニア・当事者の組み合わせ）のどれかが違えば、同じ期間でも登録できる', function () {
    [$engineer, $project] = contractParties();
    $otherProject = Project::factory()->createOne();
    $otherEngineer = Engineer::factory()->createOne();

    registerContract($engineer, $project, '2027-01-01', '2027-12-31');
    registerContract($engineer, $project, '2027-01-01', '2027-12-31', partyType: ContractPartyType::AgentClient);
    registerContract($engineer, $project, '2027-01-01', '2027-12-31', partyType: ContractPartyType::ClientEngineerDirect);
    registerContract($engineer, $otherProject, '2027-01-01', '2027-12-31');
    registerContract($otherEngineer, $project, '2027-01-01', '2027-12-31');
    // 月の途中で終わる契約の続きも、組み合わせが違えば同じ月から登録できる
    registerContract($engineer, $otherProject, '2028-01-01', '2028-03-15', partyType: ContractPartyType::AgentClient);
    registerContract($engineer, $otherProject, '2028-03-20', '2028-12-31', partyType: ContractPartyType::ClientEngineerDirect);

    expect(Contract::query()->count())->toBe(7);
});

test('[U3-7] 条件の変更は、新しい条件の開始日が1日でなければ拒否する', function (string $start) {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, '2027-01-01', '2027-12-31');

    expectContractRejected(fn () => changeContractTerms($contract, $start, '2027-12-31'), RULE_CHANGE_FIRST_DAY);
})->with(['4月15日' => '2027-04-15', '4月2日' => '2027-04-02', '3月31日' => '2027-03-31']);

test('[U3-7] 条件の変更は、新しい条件の開始日が旧契約の開始日以前か終了日より後なら拒否する', function (string $oldStart, string $oldEnd, string $start) {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, $oldStart, $oldEnd);

    expectContractRejected(fn () => changeContractTerms($contract, $start, '2028-12-31'), RULE_CHANGE_WITHIN);
})->with([
    '旧契約の開始日と同じ日' => ['2027-01-01', '2027-12-31', '2027-01-01'],
    '旧契約の開始日より前' => ['2027-01-15', '2027-12-31', '2027-01-01'],
    '旧契約の終了日の翌日' => ['2027-01-01', '2027-06-30', '2027-07-01'],
    '旧契約の終了日より後' => ['2027-01-01', '2027-06-30', '2027-09-01'],
]);

test('[U3-7] 条件の変更は、旧契約の開始日の翌日以降・終了日までの1日なら通り、旧契約は前の月の末日で閉じる', function (string $oldStart, string $oldEnd, string $start, string $closedEnd) {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, $oldStart, $oldEnd);

    $next = changeContractTerms($contract, $start, '2028-12-31');

    expect(contractPeriod($contract))->toBe([$oldStart, $closedEnd])
        ->and(contractPeriod($next))->toBe([$start, '2028-12-31']);
})->with([
    '旧契約が月の途中に始まり、翌月1日から' => ['2027-01-15', '2027-12-31', '2027-02-01', '2027-01-31'],
    '旧契約の終了日の1日から' => ['2027-01-01', '2027-05-01', '2027-05-01', '2027-04-30'],
    'うるう年の3月1日から' => ['2028-01-01', '2028-12-31', '2028-03-01', '2028-02-29'],
]);

test('[U3-7] 条件の変更は、新しい終了日が新しい開始日より前なら拒否する', function () {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, '2027-01-01', '2027-12-31');

    expectContractRejected(fn () => changeContractTerms($contract, '2027-04-01', '2027-03-31'), RULE_PERIOD);
});

test('[U3-7] 条件の変更は、新契約が後ろの契約と重なるか同じ暦月に掛かれば拒否する', function (string $end, string $message) {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, '2027-01-01', '2027-06-30');
    registerContract($engineer, $project, '2027-07-15', '2027-12-31');

    expectContractRejected(fn () => changeContractTerms($contract, '2027-04-01', $end), $message);
})->with([
    '4月1日〜7月10日（7月が後ろの契約と同じ）' => ['2027-07-10', RULE_SAME_MONTH],
    '4月1日〜7月15日（後ろの契約と1日重なる）' => ['2027-07-15', RULE_OVERLAP],
]);

test('[U3-7] 条件の変更は、新契約が後ろの契約の前の月で終われば通る（旧契約は重なりの検査から除く）', function () {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, '2027-01-01', '2027-06-30');
    $later = registerContract($engineer, $project, '2027-07-15', '2027-12-31');

    $next = changeContractTerms($contract, '2027-04-01', '2027-06-30');

    expect(contractPeriod($contract))->toBe(['2027-01-01', '2027-03-31'])
        ->and(contractPeriod($next))->toBe(['2027-04-01', '2027-06-30'])
        ->and(contractPeriod($later))->toBe(['2027-07-15', '2027-12-31']);
});

test('[U3-8] 途中終了は、新しい終了日が開始日より前か、今の終了日以降なら拒否する', function (string $end, string $message) {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, '2027-01-10', '2027-12-31');

    expectContractRejected(fn () => endContractEarly($contract, $end), $message);
})->with([
    '開始日の前日' => ['2027-01-09', RULE_PERIOD],
    '今の終了日と同じ日' => ['2027-12-31', RULE_END_EARLY_BEFORE_END],
    '今の終了日より後' => ['2028-01-31', RULE_END_EARLY_BEFORE_END],
]);

test('[U3-8] 途中終了は、開始日と同じ日と、今の終了日の前日にできる', function (string $end) {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, '2027-01-10', '2027-12-31');

    endContractEarly($contract, $end);

    expect(contractPeriod($contract))->toBe(['2027-01-10', $end]);
})->with(['開始日と同じ日' => '2027-01-10', '今の終了日の前日' => '2027-12-30']);

test('[U3-9] 例外の文は日本語で、反した規則ごとに違う', function () {
    $messages = [
        RULE_PERIOD,
        RULE_RATE,
        RULE_SETTLEMENT_PAIR,
        RULE_SETTLEMENT_NEGATIVE,
        RULE_SETTLEMENT_ORDER,
        RULE_PAYMENT_TERMS,
        RULE_OVERLAP,
        RULE_SAME_MONTH,
        RULE_CHANGE_FIRST_DAY,
        RULE_CHANGE_WITHIN,
        RULE_END_EARLY_BEFORE_END,
        RULE_CHANGE_UNCHANGED,
    ];

    expect(array_unique($messages))->toHaveCount(count($messages));
    foreach ($messages as $message) {
        expect($message)->toMatch('/\p{Han}/u')->toMatch('/\p{Hiragana}/u');
    }
});

test('[U3-9] 条件の変更で新契約の保存が DB に拒否されると、旧契約も閉じずに元のまま残る（1つのトランザクション）', function () {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, '2027-01-01', '2027-12-31');
    $before = contractRows();

    // 単価の列（符号なしの32ビット）に入らない値。規則の検査は通り、新契約の保存で DB が拒否する
    expect(fn () => changeContractTerms($contract, '2027-04-01', '2027-12-31', contractTerms(rate: 4294967296)))
        ->toThrow(QueryException::class)
        ->and(contractRows())->toBe($before);
});

test('[U3-9] 条件の変更と途中終了は、渡された契約が古くても、読み直した今の期間で確かめる', function () {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, '2027-01-01', '2027-12-31');
    $stale = Contract::query()->findOrFail($contract->id);
    endContractEarly($contract, '2027-03-15');

    expectContractRejected(fn () => changeContractTerms($stale, '2027-04-01', '2027-12-31'), RULE_CHANGE_WITHIN);
    expectContractRejected(fn () => endContractEarly($stale, '2027-06-30'), RULE_END_EARLY_BEFORE_END);
    expect($stale->end_date->toDateString())->toBe('2027-12-31')
        ->and(contractPeriod($contract))->toBe(['2027-01-01', '2027-03-15']);
});

test('[変更なし] 条件の変更は、条件と終了日がすべて今の契約と同じなら拒否し、契約は増えず変わらない', function (ContractTerms $terms) {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, '2027-01-01', '2027-12-31', $terms);

    expectContractRejected(fn () => changeContractTerms($contract, '2027-04-01', '2027-12-31', $terms), RULE_CHANGE_UNCHANGED);
    expect(Contract::query()->count())->toBe(1)
        ->and(contractPeriod($contract))->toBe(['2027-01-01', '2027-12-31']);
})->with([
    '精算幅あり' => [contractTerms(600000, 140, 180, 30)],
    '精算幅の無い固定の月額' => [contractTerms(600000, null, null, 30)],
    '精算幅0時間・支払いサイト0日' => [contractTerms(1, 0, 0, 0)],
]);

test('[変更なし] 条件の変更は、終了日だけか、条件のどれか1つだけが今の契約と違えば通る', function (string $end, ContractTerms $terms) {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, '2027-01-01', '2027-12-31', contractTerms(600000, 140, 180, 30));

    $next = changeContractTerms($contract, '2027-04-01', $end, $terms);
    $fresh = Contract::query()->findOrFail($next->id);

    expect(Contract::query()->count())->toBe(2)
        ->and(contractPeriod($contract))->toBe(['2027-01-01', '2027-03-31'])
        ->and(contractPeriod($next))->toBe(['2027-04-01', $end])
        ->and([$fresh->rate, $fresh->settlement_min, $fresh->settlement_max, $fresh->payment_terms_days])
        ->toBe([$terms->rate, $terms->settlementMin, $terms->settlementMax, $terms->paymentTermsDays]);
})->with([
    '終了日を延ばす' => ['2028-03-31', contractTerms(600000, 140, 180, 30)],
    '終了日を縮める' => ['2027-09-30', contractTerms(600000, 140, 180, 30)],
    '単価だけ' => ['2027-12-31', contractTerms(600001, 140, 180, 30)],
    '精算幅の下限だけ' => ['2027-12-31', contractTerms(600000, 141, 180, 30)],
    '精算幅の上限だけ' => ['2027-12-31', contractTerms(600000, 140, 181, 30)],
    '精算幅を固定の月額へ' => ['2027-12-31', contractTerms(600000, null, null, 30)],
    '支払いサイトだけ' => ['2027-12-31', contractTerms(600000, 140, 180, 31)],
]);

test('[変更なし] 条件の変更は、渡された契約が古くても、読み直した今の条件と終了日で比べる', function () {
    [$engineer, $project] = contractParties();
    $contract = registerContract($engineer, $project, '2027-01-01', '2027-12-31', contractTerms(600000, 140, 180, 30));
    $stale = Contract::query()->findOrFail($contract->id);
    // 渡す契約を読んだ後に、今の契約の条件と終了日が変わる（古い値では「同じ」に見え、今の値では違う）
    DB::table('contracts')->where('id', $contract->id)->update(['rate' => 700000, 'end_date' => '2027-11-30']);

    $next = changeContractTerms($stale, '2027-04-01', '2027-12-31', contractTerms(600000, 140, 180, 30));
    expect(contractPeriod($next))->toBe(['2027-04-01', '2027-12-31'])
        ->and(Contract::query()->count())->toBe(2);

    // 古い値では違って見え、今の値では同じなら拒否する
    [$engineer2, $project2] = contractParties();
    $other = registerContract($engineer2, $project2, '2027-01-01', '2027-12-31', contractTerms(600000, 140, 180, 30));
    $staleOther = Contract::query()->findOrFail($other->id);
    DB::table('contracts')->where('id', $other->id)->update(['rate' => 650000, 'end_date' => '2027-11-30']);

    expectContractRejected(fn () => changeContractTerms($staleOther, '2027-04-01', '2027-11-30', contractTerms(650000, 140, 180, 30)), RULE_CHANGE_UNCHANGED);
    expect($staleOther->rate)->toBe(600000)
        ->and(contractPeriod($other))->toBe(['2027-01-01', '2027-11-30']);
});
