<?php

use App\Actions\ChangeContractTerms;
use App\Actions\ContractTerms;
use App\Actions\CorrectContract;
use App\Actions\EndContractEarly;
use App\Actions\EndWork;
use App\Actions\StartWork;
use App\Actions\WorkRecordRules;
use App\Enums\ContractPartyType;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\WorkRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\OpenedRows;

use function Pest\Laravel\travelTo;

// 作業開始・作業終了の操作（ExecPlan 013 U2。work-record-and-report-design.md「3.1」「3.2」、open-questions.md「7.15」、
// project-contract-lifecycle.md「6.1」〜「6.3」）。テストの名前の先頭の [U2-n] は、ExecPlan の受け入れ条件の [U2] の n 行目。
// 時刻は travelTo() で日本時間に固定し、操作には呼ぶ側（コントローラー）と同じく CarbonImmutable::now() を渡す

uses(RefreshDatabase::class);

/**
 * 日本時間の時刻に固定する
 */
function workActionTravel(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

/**
 * $engineer の契約を作る（既定は agent_engineer の1月1日〜3月31日。案件はそのたびに新しく作る）
 *
 * @param  array<string, mixed>  $attributes
 */
function workActionContract(Engineer $engineer, array $attributes = []): Contract
{
    return Contract::factory()->for(Project::factory())->for($engineer)->createOne([
        'contract_party_type' => ContractPartyType::AgentEngineer,
        'start_date' => '2027-01-01',
        'end_date' => '2027-03-31',
        ...$attributes,
    ]);
}

function workActionStart(Engineer $engineer, Contract $contract): WorkRecord
{
    return app(StartWork::class)->handle($engineer, $contract, CarbonImmutable::now());
}

function workActionEnd(Engineer $engineer, Contract $contract): WorkRecord
{
    return app(EndWork::class)->handle($engineer, $contract, CarbonImmutable::now());
}

/**
 * DB に保存された区間（契約・日付・開始・終了）を id の順に返す。時刻は DB が返す値のまま比べる
 *
 * @return list<array{0: int, 1: int, 2: string, 3: string, 4: string|null}>
 */
function workActionRows(): array
{
    return array_values(DB::table('work_records')->orderBy('id')->get(['id', 'contract_id', 'work_date', 'start_time', 'end_time'])
        ->map(function (object $row): array {
            /** @var object{id: int|string, contract_id: int|string, work_date: string, start_time: string, end_time: string|null} $row */
            return [(int) $row->id, (int) $row->contract_id, $row->work_date, $row->start_time, $row->end_time];
        })
        ->all());
}

/**
 * 区間を、id を除いて（契約・日付・開始・終了）返す
 *
 * @return list<array{0: int, 1: string, 2: string, 3: string|null}>
 */
function workActionSegments(): array
{
    return array_map(fn (array $row): array => [$row[1], $row[2], $row[3], $row[4]], workActionRows());
}

/**
 * 操作が規則の例外（$message の文）になり、区間が何も変わらないことを確かめる
 */
function expectWorkActionRejected(Closure $operation, string $message): void
{
    $before = workActionRows();
    $thrown = null;

    try {
        $operation();
    } catch (WorkRecordRuleViolationException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(WorkRecordRuleViolationException::class)
        ->and($thrown?->getMessage())->toBe($message)
        ->and(workActionRows())->toBe($before);
}

test('[U2-1] 1月15日 9時0分の作業開始で作業中の区間が1件でき、12時0分の作業終了で終了 12:00 が入る。修正履歴は残らない', function () {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);

    workActionTravel('2027-01-15 09:00:00');
    $started = workActionStart($engineer, $contract);

    expect(workActionRows())->toBe([[$started->id, $contract->id, '2027-01-15', '09:00:00', null]])
        ->and($started->isInProgress())->toBeTrue();

    workActionTravel('2027-01-15 12:00:00');
    $ended = workActionEnd($engineer, $contract);

    expect($ended->id)->toBe($started->id)
        ->and($ended->isInProgress())->toBeFalse()
        ->and(workActionRows())->toBe([[$started->id, $contract->id, '2027-01-15', '09:00:00', '12:00:00']])
        ->and(DB::table('work_record_revisions')->count())->toBe(0);
});

test('[U2-2] 9時0分59秒の作業開始は 9:00、12時0分59秒の作業終了は 12:00 で保存される（区間ごとに秒を切り捨てる）', function () {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);

    workActionTravel('2027-01-15 09:00:59');
    workActionStart($engineer, $contract);
    workActionTravel('2027-01-15 12:00:59');
    workActionEnd($engineer, $contract);

    expect(workActionSegments())->toBe([[$contract->id, '2027-01-15', '09:00:00', '12:00:00']]);
});

test('[U2-2] 開始と同じ分の作業終了は通り、0分の区間として残る', function () {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);

    workActionTravel('2027-01-15 09:00:10');
    workActionStart($engineer, $contract);
    workActionTravel('2027-01-15 09:00:50');
    workActionEnd($engineer, $contract);

    expect(workActionSegments())->toBe([[$contract->id, '2027-01-15', '09:00:00', '09:00:00']]);
});

test('[U2-2] 作業終了の時刻は開始より前にならない（受け付けた時刻が開始の分より前なら、開始と同じ分にする）', function () {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);
    // 先に受け付けた作業終了が、後から受け付けた作業開始よりあとにロックを取った（作業開始は 9:05 で記録済み）
    WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '09:05:00']);

    $ended = app(EndWork::class)->handle($engineer, $contract, CarbonImmutable::parse('2027-01-15 09:03:30', 'Asia/Tokyo'));

    expect($ended->end_time)->toBe('09:05:00')
        ->and(workActionSegments())->toBe([[$contract->id, '2027-01-15', '09:05:00', '09:05:00']]);
});

test('[U2-3] 作業終了の後の13時0分の作業開始は、9:00〜12:00 の区間を変えずに新しい区間を作り、18時0分の作業終了で 13:00〜18:00 になる', function () {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);
    workActionTravel('2027-01-15 09:00:00');
    $morning = workActionStart($engineer, $contract);
    workActionTravel('2027-01-15 12:00:00');
    workActionEnd($engineer, $contract);

    workActionTravel('2027-01-15 13:00:00');
    $afternoon = workActionStart($engineer, $contract);

    expect($afternoon->id)->not->toBe($morning->id)
        ->and(workActionRows())->toBe([
            [$morning->id, $contract->id, '2027-01-15', '09:00:00', '12:00:00'],
            [$afternoon->id, $contract->id, '2027-01-15', '13:00:00', null],
        ]);

    workActionTravel('2027-01-15 18:00:00');
    workActionEnd($engineer, $contract);

    expect(workActionRows())->toBe([
        [$morning->id, $contract->id, '2027-01-15', '09:00:00', '12:00:00'],
        [$afternoon->id, $contract->id, '2027-01-15', '13:00:00', '18:00:00'],
    ])
        ->and($contract->workRecords()->onDay(CarbonImmutable::today())->count())->toBe(2);
});

test('[U2-4] 作業中にもう一度作業開始すると「作業中です」の文の例外になり、区間は変わらない（2回押しでも作業中の区間は1件）', function () {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);
    workActionTravel('2027-01-15 09:00:00');
    workActionStart($engineer, $contract);

    workActionTravel('2027-01-15 09:00:01');
    expectWorkActionRejected(fn () => workActionStart($engineer, $contract), StartWork::IN_PROGRESS);
    workActionTravel('2027-01-15 10:30:00');
    expectWorkActionRejected(fn () => workActionStart($engineer, $contract), StartWork::IN_PROGRESS);

    expect(StartWork::IN_PROGRESS)->toStartWith('作業中です。')
        ->and(WorkRecord::query()->inProgress()->count())->toBe(1)
        ->and(workActionSegments())->toBe([[$contract->id, '2027-01-15', '09:00:00', null]]);
});

test('[U2-4] 作業中でないときに作業終了を2つ続けて送ると、2つ目は「作業開始の記録がありません」の文の例外になり、終了時刻は1つ目のまま', function () {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);
    workActionTravel('2027-01-15 09:00:00');
    workActionStart($engineer, $contract);
    workActionTravel('2027-01-15 12:00:00');
    workActionEnd($engineer, $contract);

    workActionTravel('2027-01-15 12:01:00');
    expectWorkActionRejected(fn () => workActionEnd($engineer, $contract), EndWork::NOT_STARTED);

    expect(EndWork::NOT_STARTED)->toStartWith('作業開始の記録がありません。')
        ->and(workActionSegments())->toBe([[$contract->id, '2027-01-15', '09:00:00', '12:00:00']]);
});

test('[U2-4] 一度も作業開始していない契約の作業終了は「作業開始の記録がありません」の文で、区間を作らない', function () {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);
    workActionTravel('2027-01-15 12:00:00');

    expectWorkActionRejected(fn () => workActionEnd($engineer, $contract), EndWork::NOT_STARTED);
    expect(workActionRows())->toBe([]);
});

test('[U2-5] A の今日の区間が作業中なら B の作業開始は「先に作業終了を記録してください」の文で拒否され、A の作業終了の後なら B の作業開始ができる', function () {
    $engineer = Engineer::factory()->createOne();
    $a = workActionContract($engineer);
    $b = workActionContract($engineer, ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    workActionTravel('2027-01-15 09:00:00');
    workActionStart($engineer, $a);

    workActionTravel('2027-01-15 10:00:00');
    expectWorkActionRejected(fn () => workActionStart($engineer, $b), StartWork::OTHER_IN_PROGRESS);
    expect(StartWork::OTHER_IN_PROGRESS)->toContain('先に作業終了を記録してください');

    workActionTravel('2027-01-15 11:00:00');
    workActionEnd($engineer, $a);
    workActionTravel('2027-01-15 11:30:00');
    workActionStart($engineer, $b);

    expect(workActionSegments())->toBe([
        [$a->id, '2027-01-15', '09:00:00', '11:00:00'],
        [$b->id, '2027-01-15', '11:30:00', null],
    ]);
});

test('[U2-5] ほかのエンジニアの作業中の区間は、作業開始を止めない', function () {
    $engineer = Engineer::factory()->createOne();
    $other = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);
    $others = workActionContract($other);
    workActionTravel('2027-01-15 09:00:00');
    workActionStart($other, $others);

    workActionStart($engineer, $contract);

    expect(workActionSegments())->toBe([
        [$others->id, '2027-01-15', '09:00:00', null],
        [$contract->id, '2027-01-15', '09:00:00', null],
    ]);
});

test('[U2-6] 日本時間の1月15日 23時59分の作業開始は1月15日の区間で、今日の区間・ホームに出す契約の問い合わせもその日で返す', function () {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);
    workActionTravel('2027-01-15 23:59:59');

    $record = workActionStart($engineer, $contract);
    $today = CarbonImmutable::today();

    expect(workActionSegments())->toBe([[$contract->id, '2027-01-15', '23:59:00', null]])
        ->and($today->toDateString())->toBe('2027-01-15')
        ->and(WorkRecord::query()->onDay($today)->pluck('id')->all())->toBe([$record->id])
        ->and(Contract::query()->shownOnEngineerHome($engineer, $today)->pluck('contracts.id')->all())->toBe([$contract->id]);
});

test('[U2-6] 日本時間の1月16日 0時0分（協定世界時では1月15日）の作業開始は1月16日の区間で、今日の区間・ホームに出す契約の問い合わせもその日で返す', function () {
    $engineer = Engineer::factory()->createOne();
    // 1月15日で終わる契約は、1月16日の作業中の区間を持っても期間外。1月16日に稼働中の契約だけがホームに出る
    $endsOn15 = workActionContract($engineer, ['contract_party_type' => ContractPartyType::ClientEngineerDirect, 'start_date' => '2026-10-01', 'end_date' => '2027-01-15']);
    $contract = workActionContract($engineer);
    workActionTravel('2027-01-16 00:00:00');

    $record = workActionStart($engineer, $contract);
    $today = CarbonImmutable::today();

    expect(workActionSegments())->toBe([[$contract->id, '2027-01-16', '00:00:00', null]])
        ->and($today->toDateString())->toBe('2027-01-16')
        ->and(WorkRecord::query()->onDay($today)->pluck('id')->all())->toBe([$record->id])
        ->and(WorkRecord::query()->onDay($today->subDay())->count())->toBe(0)
        ->and(Contract::query()->shownOnEngineerHome($engineer, $today)->pluck('contracts.id')->all())->toBe([$contract->id])
        ->and($endsOn15->coversDay($today))->toBeFalse();
});

test('[U2-6] 渡された時刻が協定世界時でも、日付と時刻は日本時間で決める', function () {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);

    app(StartWork::class)->handle($engineer, $contract, CarbonImmutable::parse('2027-01-15 15:00:30', 'UTC'));

    expect(workActionSegments())->toBe([[$contract->id, '2027-01-16', '00:00:00', null]]);
});

test('[U2-6] 1月15日に A で作業中のまま1月16日になると、1月15日の区間は作業終了で閉じず、1月16日に A でも B でも作業開始できる', function () {
    $engineer = Engineer::factory()->createOne();
    $a = workActionContract($engineer);
    $b = workActionContract($engineer, ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    workActionTravel('2027-01-15 20:00:00');
    $previous = workActionStart($engineer, $a);

    workActionTravel('2027-01-16 09:00:00');
    expectWorkActionRejected(fn () => workActionEnd($engineer, $a), EndWork::NOT_STARTED);

    $onA = workActionStart($engineer, $a);
    workActionTravel('2027-01-16 10:00:00');
    workActionEnd($engineer, $a);
    workActionTravel('2027-01-16 10:30:00');
    $onB = workActionStart($engineer, $b);

    expect(workActionRows())->toBe([
        [$previous->id, $a->id, '2027-01-15', '20:00:00', null],
        [$onA->id, $a->id, '2027-01-16', '09:00:00', '10:00:00'],
        [$onB->id, $b->id, '2027-01-16', '10:30:00', null],
    ]);
});

test('[U2-6] 前日の作業中の区間があっても、今日の B の作業開始は止まらない', function () {
    $engineer = Engineer::factory()->createOne();
    $a = workActionContract($engineer);
    $b = workActionContract($engineer, ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    WorkRecord::factory()->for($a)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '20:00:00']);
    workActionTravel('2027-01-16 09:00:00');

    workActionStart($engineer, $b);

    expect(workActionSegments())->toBe([
        [$a->id, '2027-01-15', '20:00:00', null],
        [$b->id, '2027-01-16', '09:00:00', null],
    ]);
});

test('[U2-7] 作業中のまま途中終了で A の終了日を1月14日にしても、A の作業終了で終了時刻が入り、その後 B の作業開始ができる', function () {
    $engineer = Engineer::factory()->createOne();
    $a = workActionContract($engineer);
    $b = workActionContract($engineer, ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    workActionTravel('2027-01-15 09:00:00');
    workActionStart($engineer, $a);

    app(EndContractEarly::class)->handle($a, OpenedRows::key($a), CarbonImmutable::parse('2027-01-14'));
    expect(Contract::query()->findOrFail($a->id)->coversDay(CarbonImmutable::today()))->toBeFalse();
    workActionTravel('2027-01-15 10:00:00');
    // A の作業開始は、A が作業中でも期間外の文になる（判定の順は 期間外 → 作業中）
    expectWorkActionRejected(fn () => workActionStart($engineer, $a), StartWork::OUT_OF_PERIOD);
    // B の作業開始は、期間外になった A の区間がまだ作業中なので止まる
    expectWorkActionRejected(fn () => workActionStart($engineer, $b), StartWork::OTHER_IN_PROGRESS);

    workActionTravel('2027-01-15 11:00:00');
    workActionEnd($engineer, $a);
    workActionTravel('2027-01-15 11:30:00');
    workActionStart($engineer, $b);

    expect(workActionSegments())->toBe([
        [$a->id, '2027-01-15', '09:00:00', '11:00:00'],
        [$b->id, '2027-01-15', '11:30:00', null],
    ]);

    // 閉じた後の A は期間外なので、作業開始できない
    workActionTravel('2027-01-15 12:00:00');
    workActionEnd($engineer, $b);
    expectWorkActionRejected(fn () => workActionStart($engineer, $a), StartWork::OUT_OF_PERIOD);
});

test('[U2-7] 2月10日に作業中のまま2月1日からの新条件 A\' を足し A を1月31日で閉じても、A の作業終了で終了時刻が入り、その後 A\' の作業開始ができる', function () {
    $engineer = Engineer::factory()->createOne();
    // 単価は、新しい条件の単価（65万円）と違う値に固定する（ファクトリーの既定は乱数で、同じになると「変更なし」で拒否される）
    $a = workActionContract($engineer, ['rate' => 600000]);
    workActionTravel('2027-02-10 09:00:00');
    workActionStart($engineer, $a);

    $next = app(ChangeContractTerms::class)->handle($a, OpenedRows::key($a), CarbonImmutable::parse('2027-02-01'), CarbonImmutable::parse('2027-03-31'), new ContractTerms(650000, 140, 180, 30));
    expect(Contract::query()->findOrFail($a->id)->end_date->toDateString())->toBe('2027-01-31');

    workActionTravel('2027-02-10 10:00:00');
    expectWorkActionRejected(fn () => workActionStart($engineer, $next), StartWork::OTHER_IN_PROGRESS);

    workActionTravel('2027-02-10 11:00:00');
    workActionEnd($engineer, $a);
    workActionTravel('2027-02-10 11:00:30');
    workActionStart($engineer, $next);

    expect(workActionSegments())->toBe([
        [$a->id, '2027-02-10', '09:00:00', '11:00:00'],
        [$next->id, '2027-02-10', '11:00:00', null],
    ]);
});

test('[U2-7] 期間外で作業中の区間の無い契約の作業終了は「作業開始の記録がありません」の文で、区間は変わらない', function () {
    $engineer = Engineer::factory()->createOne();
    $ended = workActionContract($engineer, ['start_date' => '2026-10-01', 'end_date' => '2027-01-14']);
    WorkRecord::factory()->for($ended)->createOne(['work_date' => '2027-01-14', 'start_time' => '09:00:00', 'end_time' => '12:00:00']);
    WorkRecord::factory()->for($ended)->inProgress()->createOne(['work_date' => '2027-01-14', 'start_time' => '13:00:00']);
    workActionTravel('2027-01-15 12:00:00');

    expectWorkActionRejected(fn () => workActionEnd($engineer, $ended), EndWork::NOT_STARTED);
});

test('[U2-8] 期間外の作業開始は、期間外の文の例外になり区間は増えない', function (string $now) {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);
    workActionTravel($now);

    expectWorkActionRejected(fn () => workActionStart($engineer, $contract), StartWork::OUT_OF_PERIOD);
    expect(workActionRows())->toBe([]);
})->with([
    '1月1日開始の契約の12月31日（23時59分）' => '2026-12-31 23:59:00',
    '3月31日終了の契約の4月1日（0時0分）' => '2027-04-01 00:00:00',
]);

test('[U2-8] 開始日の当日（0時0分）と終了日の当日（23時59分）の作業開始は通る', function (string $now, string $date, string $time) {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);
    workActionTravel($now);

    workActionStart($engineer, $contract);

    expect(workActionSegments())->toBe([[$contract->id, $date, $time, null]]);
})->with([
    '開始日' => ['2027-01-01 00:00:00', '2027-01-01', '00:00:00'],
    '終了日' => ['2027-03-31 23:59:00', '2027-03-31', '23:59:00'],
]);

test('[U2-8] 本人の agent_client と、ほかのエンジニアの契約は、作業開始も作業終了も例外になり区間は変わらない', function (string $whose, string $operation) {
    $engineer = Engineer::factory()->createOne();
    $contract = $whose === '本人の agent_client'
        ? workActionContract($engineer, ['contract_party_type' => ContractPartyType::AgentClient])
        : workActionContract(Engineer::factory()->createOne());
    workActionTravel('2027-01-15 09:00:00');
    // 作業終了は、閉じる対象の作業中の区間があっても拒否する
    WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '08:00:00']);

    expectWorkActionRejected(
        fn () => $operation === '作業開始' ? workActionStart($engineer, $contract) : workActionEnd($engineer, $contract),
        WorkRecordRules::NOT_OWN,
    );
})->with(['本人の agent_client', 'ほかのエンジニアの契約'])->with(['作業開始', '作業終了']);

test('[U2-8] 渡された契約が古くても、ロックの中で読み直した契約で判定する', function () {
    $engineer = Engineer::factory()->createOne();
    $moved = Engineer::factory()->createOne();
    $contract = workActionContract($engineer, ['start_date' => '2027-04-01', 'end_date' => '2028-03-31']);
    $shortened = workActionContract($engineer, ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    $staleMoved = Contract::query()->findOrFail($contract->id);
    $staleShortened = Contract::query()->findOrFail($shortened->id);
    // 開いた後に、別の操作が契約のエンジニアを替え、もう1件の契約の終了日を前倒しした
    workActionTravel('2027-03-31 12:00:00');
    app(CorrectContract::class)->handle($contract, OpenedRows::key($contract), $contract->project()->sole(), $moved, ContractPartyType::AgentEngineer, CarbonImmutable::parse('2027-04-01'), CarbonImmutable::parse('2028-03-31'), new ContractTerms(500000, 140, 180, 30));
    app(EndContractEarly::class)->handle($shortened, OpenedRows::key($shortened), CarbonImmutable::parse('2027-03-30'));

    expectWorkActionRejected(fn () => workActionStart($engineer, $staleShortened), StartWork::OUT_OF_PERIOD);
    workActionTravel('2027-04-01 09:00:00');
    expectWorkActionRejected(fn () => workActionStart($engineer, $staleMoved), WorkRecordRules::NOT_OWN);
});

test('[U2-8] 作業開始・作業終了は、操作のトランザクションだけを始め、外側のトランザクションで包まない（拒否の経路でも）', function (string $operation, bool $rejected) {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);
    workActionTravel('2027-01-15 09:00:00');
    if ($operation === '作業終了' && ! $rejected) {
        WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '08:00:00']);
    }
    if ($operation === '作業開始' && $rejected) {
        WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '08:00:00']);
    }
    $begun = 0;
    Event::listen(TransactionBeginning::class, function () use (&$begun): void {
        $begun++;
    });

    try {
        $operation === '作業開始' ? workActionStart($engineer, $contract) : workActionEnd($engineer, $contract);
        $thrown = false;
    } catch (WorkRecordRuleViolationException) {
        $thrown = true;
    }

    expect($thrown)->toBe($rejected)
        ->and($begun)->toBe(1);
})->with([
    '作業開始' => ['作業開始', false],
    '作業開始（作業中で拒否）' => ['作業開始', true],
    '作業終了' => ['作業終了', false],
    '作業終了（作業中の区間が無く拒否）' => ['作業終了', true],
]);

test('[U2-8] 作業開始・作業終了は、エンジニアの行の for update を、contracts と work_records の読み取りより先に出す', function (string $operation) {
    $engineer = Engineer::factory()->createOne();
    $contract = workActionContract($engineer);
    $other = workActionContract($engineer, ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    workActionTravel('2027-01-15 09:00:00');
    WorkRecord::factory()->for($other)->createOne(['work_date' => '2027-01-15', 'start_time' => '07:00:00', 'end_time' => '08:00:00']);
    if ($operation === '作業終了') {
        WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '08:30:00']);
    }
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });

    $operation === '作業開始' ? workActionStart($engineer, $contract) : workActionEnd($engineer, $contract);

    $locks = array_filter($queries, fn (array $query): bool => str_contains($query[0], 'for update'));
    $touches = array_keys(array_filter($queries, fn (array $query): bool => str_contains($query[0], '`contracts`') || str_contains($query[0], '`work_records`')));
    $lockAt = array_key_first($locks);

    // ロックはエンジニアの行の1つだけ（契約の操作の ContractRules と同じ順で、契約と記録は範囲のロックを取らない）
    expect($locks)->toHaveCount(1)
        ->and(array_values($locks)[0][0])->toContain('from `engineers`')
        ->and(array_values($locks)[0][1])->toBe([$engineer->id])
        ->and($lockAt)->toBeInt()
        ->and($touches)->not->toBe([])
        ->and(array_filter($touches, fn (int $index): bool => $index < (int) $lockAt))->toBe([]);
})->with(['作業開始', '作業終了']);
