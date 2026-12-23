<?php

use App\Enums\ContractPartyType;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\WorkRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\NarrowSelect;

use function Pest\Laravel\travelTo;

// 稼働記録の保存と関連、ホームに出す契約と今日の区間の問い合わせ（ExecPlan 013 U1）。
// 記録の規則（期間・作業中の重なり・秒の切り捨て）は U2 の操作が確かめるので、ここでは見ない

uses(RefreshDatabase::class);

/**
 * 日本時間の1月15日 10時0分に固定し、その日（日本時間の今日）を返す
 */
function workRecordToday(): CarbonImmutable
{
    travelTo(CarbonImmutable::parse('2027-01-15 10:00:00', 'Asia/Tokyo'));

    return CarbonImmutable::today();
}

/**
 * $engineer の契約を作る（既定は agent_engineer の1月1日〜3月31日。案件はそのたびに新しく作る）
 *
 * @param  array<string, mixed>  $attributes
 */
function workRecordContract(Engineer $engineer, array $attributes = []): Contract
{
    return Contract::factory()->for(Project::factory())->for($engineer)->createOne([
        'contract_party_type' => ContractPartyType::AgentEngineer,
        'start_date' => '2027-01-01',
        'end_date' => '2027-03-31',
        ...$attributes,
    ]);
}

test('work_records の列と、必須か任意かが、ExecPlan 013 の Decision Log と過不足なく一致する', function () {
    $columns = array_column(Schema::getColumns('work_records'), 'nullable', 'name');

    expect(array_keys($columns, false, true))->toEqualCanonicalizing(['id', 'contract_id', 'work_date', 'start_time'])
        ->and(array_keys($columns, true, true))->toEqualCanonicalizing(['end_time', 'created_at', 'updated_at']);
});

test('work_records の一意の索引は主キーだけで、契約と日付の組に索引がある', function () {
    $indexes = Schema::getIndexes('work_records');
    $unique = array_values(array_filter($indexes, fn (array $index): bool => $index['unique']));

    expect(array_map(fn (array $index): array => $index['columns'], $unique))->toBe([['id']])
        ->and(array_map(fn (array $index): array => $index['columns'], $indexes))->toContain(['contract_id', 'work_date']);
});

test('同じ契約・同じ work_date の区間を2件保存でき、読み直すと互いに辿れ、日付は日付で、時刻は秒が 00 の文字列で返る', function () {
    $contract = Contract::factory()->createOne();
    $first = WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-15', 'start_time' => '09:00', 'end_time' => '12:00']);
    $second = WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '13:00']);

    $records = WorkRecord::query()->with('contract')->orderBy('id')->get();
    $found = Contract::query()->with('workRecords')->findOrFail($contract->id);

    expect($records->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and($records->map(fn (WorkRecord $record): array => [
            $record->contract?->id,
            $record->work_date->toDateString(),
            $record->start_time,
            $record->end_time,
            $record->isInProgress(),
        ])->all())->toBe([
            [$contract->id, '2027-01-15', '09:00:00', '12:00:00', false],
            [$contract->id, '2027-01-15', '13:00:00', null, true],
        ])
        ->and($found->workRecords->sortBy('id')->pluck('id')->all())->toBe([$first->id, $second->id]);
});

test('稼働記録のある契約を消そうとすると、外部キーの制約の例外になり、どの行も残る', function () {
    $record = WorkRecord::factory()->createOne();
    $counts = fn (): array => [Contract::query()->count(), WorkRecord::query()->count()];

    expect(fn () => Contract::query()->findOrFail($record->contract_id)->delete())->toThrow(QueryException::class, 'foreign key constraint fails')
        ->and($counts())->toBe([1, 1]);
});

test('稼働記録のどの列も、一括代入しようとすると例外になり、値が変わらない', function () {
    $record = WorkRecord::factory()->createOne();
    $before = $record->getAttributes();
    $newValues = [
        'id' => $record->id + 1,
        'contract_id' => Contract::factory()->createOne()->id,
        'work_date' => '2030-01-01',
        'start_time' => '01:00:00',
        'end_time' => '02:00:00',
        'created_at' => '2030-01-01 00:00:00',
        'updated_at' => '2030-01-01 00:00:00',
    ];

    expect(array_keys($newValues))->toEqualCanonicalizing(Schema::getColumnListing('work_records'));
    foreach ($newValues as $column => $value) {
        expect(fn () => $record->fill([$column => $value]))->toThrow(MassAssignmentException::class)
            ->and($record->getAttributes())->toBe($before);
    }
    expect(fn () => WorkRecord::query()->create(array_diff_key($newValues, ['id' => true])))->toThrow(MassAssignmentException::class)
        ->and(WorkRecord::query()->count())->toBe(1);
});

test('ホームに出す契約は、1月15日に、本人のエンジニアが当事者の組み合わせで期間に今日を含む契約を、開始日の順に返す', function () {
    $today = workRecordToday();
    $engineer = Engineer::factory()->createOne();
    $other = Engineer::factory()->createOne();
    $agentEngineer = workRecordContract($engineer);
    $direct = workRecordContract($engineer, ['contract_party_type' => ContractPartyType::ClientEngineerDirect, 'start_date' => '2026-12-01']);
    $startsToday = workRecordContract($engineer, ['start_date' => '2027-01-15']);
    $endsToday = workRecordContract($engineer, ['start_date' => '2026-11-01', 'end_date' => '2027-01-15']);
    workRecordContract($engineer, ['contract_party_type' => ContractPartyType::AgentClient]);
    workRecordContract($other);
    workRecordContract($other, ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    workRecordContract($engineer, ['start_date' => '2027-01-16']);
    workRecordContract($engineer, ['start_date' => '2026-10-01', 'end_date' => '2027-01-14']);

    $shown = Contract::query()->shownOnEngineerHome($engineer, $today)->get();

    expect($shown->pluck('id')->all())->toBe([$endsToday->id, $direct->id, $agentEngineer->id, $startsToday->id])
        ->and($shown->map(fn (Contract $contract): bool => $contract->coversDay($today))->unique()->all())->toBe([true]);
});

test('1月14日終了の契約は、1月15日の作業中の区間があれば稼働中でない契約として返り、その区間が終わっていれば返らない', function () {
    $today = workRecordToday();
    $engineer = Engineer::factory()->createOne();
    $active = workRecordContract($engineer);
    $ended = workRecordContract($engineer, ['start_date' => '2026-10-01', 'end_date' => '2027-01-14']);
    $record = WorkRecord::factory()->for($ended)->inProgress()->createOne(['work_date' => '2027-01-15']);
    $shown = fn (): array => Contract::query()->shownOnEngineerHome($engineer, $today)->get()
        ->map(fn (Contract $contract): array => [$contract->id, $contract->coversDay($today)])->all();

    expect($shown())->toBe([[$ended->id, false], [$active->id, true]]);

    $record->end_time = '11:00:00';
    $record->save();

    expect($shown())->toBe([[$active->id, true]]);
});

test('期間外の契約は、前日の作業中の区間や今日の終わった区間では返らず、本人の agent_client やほかのエンジニアの契約は今日の作業中の区間があっても返らない', function () {
    $today = workRecordToday();
    $engineer = Engineer::factory()->createOne();
    $other = Engineer::factory()->createOne();
    $ended = workRecordContract($engineer, ['start_date' => '2026-10-01', 'end_date' => '2027-01-14']);
    WorkRecord::factory()->for($ended)->inProgress()->createOne(['work_date' => '2027-01-14']);
    WorkRecord::factory()->for($ended)->createOne(['work_date' => '2027-01-15']);
    $notStarted = workRecordContract($engineer, ['start_date' => '2027-01-16']);
    WorkRecord::factory()->for($notStarted)->inProgress()->createOne(['work_date' => '2027-01-16']);
    $agentClient = workRecordContract($engineer, ['contract_party_type' => ContractPartyType::AgentClient]);
    WorkRecord::factory()->for($agentClient)->inProgress()->createOne(['work_date' => '2027-01-15']);
    $others = workRecordContract($other);
    WorkRecord::factory()->for($others)->inProgress()->createOne(['work_date' => '2027-01-15']);

    expect(Contract::query()->shownOnEngineerHome($engineer, $today)->pluck('contracts.id')->all())->toBe([]);
});

test('ホームに出す契約の問い合わせは、契約の id・期間と案件名・クライアント名だけを読み、単価などの条件と全列を読まない', function () {
    $today = workRecordToday();
    $engineer = Engineer::factory()->createOne();
    workRecordContract($engineer);
    workRecordContract($engineer, ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);

    $shown = NarrowSelect::assertNarrow(
        fn () => Contract::query()->shownOnEngineerHome($engineer, $today)->get(),
        ['contracts', 'projects', 'clients'],
    );

    expect($shown)->toHaveCount(2);
    foreach ($shown as $contract) {
        $project = Project::query()->with('client')->findOrFail($contract->project_id);
        expect($contract->project?->title)->toBe($project->title)
            ->and($contract->project?->client?->name)->toBe($project->client?->name)
            ->and(fn () => $contract->rate)->toThrow(MissingAttributeException::class)
            ->and(fn () => $contract->project?->rate_min)->toThrow(MissingAttributeException::class)
            ->and(fn () => $contract->project?->client?->notes)->toThrow(MissingAttributeException::class);
    }
});

test('今日の区間の問い合わせは、その契約の今日の区間だけを開始の順に返し、前日・翌日とほかの契約の区間を返さない', function () {
    $today = workRecordToday();
    $engineer = Engineer::factory()->createOne();
    $contract = workRecordContract($engineer);
    $another = workRecordContract($engineer, ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-14', 'start_time' => '08:00']);
    $afternoon = WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '13:00']);
    $morning = WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-15', 'start_time' => '09:00', 'end_time' => '12:00']);
    $sameStart = WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-15', 'start_time' => '09:00', 'end_time' => '09:00']);
    WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-16', 'start_time' => '07:00']);
    WorkRecord::factory()->for($another)->createOne(['work_date' => '2027-01-15', 'start_time' => '08:30']);

    expect($contract->workRecords()->onDay($today)->inStartOrder()->pluck('id')->all())
        ->toBe([$morning->id, $sameStart->id, $afternoon->id]);
});

test('ホームに出す契約ごとの今日の区間を、1回の問い合わせで開始の順に読める', function () {
    $today = workRecordToday();
    $engineer = Engineer::factory()->createOne();
    $first = workRecordContract($engineer, ['start_date' => '2026-12-01']);
    $second = workRecordContract($engineer, ['contract_party_type' => ContractPartyType::ClientEngineerDirect]);
    WorkRecord::factory()->for($first)->createOne(['work_date' => '2027-01-14', 'start_time' => '08:00']);
    $firstLate = WorkRecord::factory()->for($first)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '13:00']);
    $firstEarly = WorkRecord::factory()->for($first)->createOne(['work_date' => '2027-01-15', 'start_time' => '09:00', 'end_time' => '12:00']);
    $secondRecord = WorkRecord::factory()->for($second)->createOne(['work_date' => '2027-01-15', 'start_time' => '07:00', 'end_time' => '08:00']);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $shown = Contract::query()->shownOnEngineerHome($engineer, $today)->withWorkRecordsOn($today)->get();
    $records = $shown->mapWithKeys(fn (Contract $contract): array => [
        $contract->id => $contract->workRecords->map(fn (WorkRecord $record): array => [$record->id, $record->start_time, $record->end_time, $record->isInProgress()])->all(),
    ])->all();
    DB::disableQueryLog();
    // 契約の問い合わせの中の exists（今日の作業中の区間）は数えず、work_records を主に読む問い合わせだけを数える
    $workRecordQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/\A[^(]*from `work_records`/', (string) $query['query']) === 1);

    expect($records)->toBe([
        $first->id => [[$firstEarly->id, '09:00:00', '12:00:00', false], [$firstLate->id, '13:00:00', null, true]],
        $second->id => [[$secondRecord->id, '07:00:00', '08:00:00', false]],
    ])
        ->and($workRecordQueries)->toHaveCount(1);
});

test('エンジニアの今日の作業中の区間は、本人のどの契約のものでも返り、前日の作業中・今日の終わった区間・ほかのエンジニアの区間は返らない', function () {
    $today = workRecordToday();
    $engineer = Engineer::factory()->createOne();
    $other = Engineer::factory()->createOne();
    $contract = workRecordContract($engineer);
    $ended = workRecordContract($engineer, ['contract_party_type' => ContractPartyType::ClientEngineerDirect, 'start_date' => '2026-10-01', 'end_date' => '2027-01-14']);
    WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-01-14']);
    WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-01-15', 'start_time' => '08:00', 'end_time' => '09:00']);
    $open = WorkRecord::factory()->for($ended)->inProgress()->createOne(['work_date' => '2027-01-15', 'start_time' => '09:30']);
    WorkRecord::factory()->for(workRecordContract($other))->inProgress()->createOne(['work_date' => '2027-01-15']);

    expect(WorkRecord::query()->ofEngineer($engineer)->onDay($today)->inProgress()->pluck('id')->all())->toBe([$open->id])
        ->and(WorkRecord::query()->ofEngineer($other)->onDay($today)->inProgress()->count())->toBe(1);
});
