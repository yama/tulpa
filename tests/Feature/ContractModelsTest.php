<?php

use App\Enums\ContractPartyType;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

// 契約の保存と関連（ExecPlan 010 U2）。規則（期間の重なり・暦月・値の範囲）は U3 の操作が確かめるので、ここでは見ない

uses(RefreshDatabase::class);

test('1つの案件・1人のエンジニアに組み合わせの違う契約を2件保存し、読み直すと互いに辿れ、組み合わせは Enum で返る', function () {
    $project = Project::factory()->createOne();
    $engineer = Engineer::factory()->createOne();
    $values = [
        [
            'contract_party_type' => ContractPartyType::AgentClient,
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'rate' => 900000,
            'settlement_min' => 140,
            'settlement_max' => 180,
            'payment_terms_days' => 30,
        ],
        [
            'contract_party_type' => ContractPartyType::AgentEngineer,
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'rate' => 700000,
            'settlement_min' => null,
            'settlement_max' => null,
            'payment_terms_days' => 0,
        ],
    ];
    $ids = array_map(
        fn (array $attributes): int => Contract::factory()->for($project)->for($engineer)->createOne($attributes)->id,
        $values,
    );
    $read = fn (Contract $contract): array => [
        'contract_party_type' => $contract->contract_party_type,
        'start_date' => $contract->start_date->toDateString(),
        'end_date' => $contract->end_date->toDateString(),
        'rate' => $contract->rate,
        'settlement_min' => $contract->settlement_min,
        'settlement_max' => $contract->settlement_max,
        'payment_terms_days' => $contract->payment_terms_days,
    ];

    $foundProject = Project::query()->with('contracts')->findOrFail($project->id);
    $foundEngineer = Engineer::query()->with('contracts')->findOrFail($engineer->id);
    $contracts = Contract::query()->with(['project', 'engineer'])->orderBy('id')->get();

    expect($foundProject->contracts->sortBy('id')->pluck('id')->all())->toBe($ids)
        ->and($foundEngineer->contracts->sortBy('id')->pluck('id')->all())->toBe($ids)
        ->and($contracts->pluck('id')->all())->toBe($ids);
    foreach ($contracts as $index => $contract) {
        expect($read($contract))->toBe($values[$index])
            ->and($contract->contract_party_type)->toBeInstanceOf(ContractPartyType::class)
            ->and($contract->project?->id)->toBe($project->id)
            ->and($contract->engineer?->id)->toBe($engineer->id);
    }
});

test('同じ案件・エンジニア・組み合わせ・開始日の契約を2件保存すると、一意の制約の例外になる', function () {
    $contract = Contract::factory()->createOne();

    expect(fn () => Contract::factory()->createOne([
        'project_id' => $contract->project_id,
        'engineer_id' => $contract->engineer_id,
        'contract_party_type' => $contract->contract_party_type,
        'start_date' => $contract->start_date,
        'end_date' => '2028-06-30',
        'rate' => $contract->rate + 10000,
    ]))->toThrow(UniqueConstraintViolationException::class)
        ->and(Contract::query()->count())->toBe(1);
});

test('一意の制約の4列のうち1つでも違えば、2件目を保存できる', function (Closure $differ) {
    /** @var Closure(Contract): array<string, mixed> $differ */
    $contract = Contract::factory()->createOne();
    $attributes = [
        'project_id' => $contract->project_id,
        'engineer_id' => $contract->engineer_id,
        'contract_party_type' => $contract->contract_party_type,
        'start_date' => $contract->start_date,
        ...$differ($contract),
    ];

    Contract::factory()->createOne($attributes);

    expect(Contract::query()->count())->toBe(2);
})->with([
    '案件' => [fn (Contract $contract): array => ['project_id' => Project::factory()->createOne()->id]],
    'エンジニア' => [fn (Contract $contract): array => ['engineer_id' => Engineer::factory()->createOne()->id]],
    '組み合わせ' => [fn (Contract $contract): array => ['contract_party_type' => ContractPartyType::AgentClient]],
    '開始日' => [fn (Contract $contract): array => ['start_date' => '2028-01-01', 'end_date' => '2028-12-31']],
]);

test('契約のある案件・エンジニアを消そうとすると、外部キーの制約の例外になり、どの行も残る', function (Closure $target) {
    /** @var Closure(Contract): (Project|Engineer) $target */
    $contract = Contract::factory()->createOne();
    $counts = fn (): array => [Project::query()->count(), Engineer::query()->count(), Contract::query()->count()];
    $before = $counts();

    expect(fn () => $target($contract)->delete())->toThrow(QueryException::class, 'foreign key constraint fails')
        ->and($counts())->toBe($before);
})->with([
    '案件' => [fn (Contract $contract): Project => Project::query()->findOrFail($contract->project_id)],
    'エンジニア' => [fn (Contract $contract): Engineer => Engineer::query()->findOrFail($contract->engineer_id)],
]);

test('契約のどの列も、一括代入しようとすると例外になり、値が変わらない', function () {
    $contract = Contract::factory()->createOne();
    $before = $contract->getAttributes();
    $stored = Contract::query()->findOrFail($contract->id)->getAttributes();
    $newValues = [
        'id' => $contract->id + 1,
        'project_id' => Project::factory()->createOne()->id,
        'engineer_id' => Engineer::factory()->createOne()->id,
        'contract_party_type' => ContractPartyType::ClientEngineerDirect->value,
        'start_date' => '2030-01-01',
        'end_date' => '2030-12-31',
        'rate' => 1,
        'settlement_min' => 0,
        'settlement_max' => 1,
        'payment_terms_days' => 90,
        'created_at' => '2030-01-01 00:00:00',
        'updated_at' => '2030-01-01 00:00:00',
    ];
    $columns = Schema::getColumnListing('contracts');

    expect(array_keys($newValues))->toEqualCanonicalizing($columns);
    foreach ($newValues as $column => $value) {
        expect(fn () => $contract->fill([$column => $value]))->toThrow(MassAssignmentException::class)
            ->and($contract->getAttributes())->toBe($before);
    }
    expect(fn () => Contract::query()->create(array_diff_key($newValues, ['id' => true])))->toThrow(MassAssignmentException::class)
        ->and(Contract::query()->count())->toBe(1)
        ->and(Contract::query()->sole()->getAttributes())->toBe($stored);
});

test('contracts の列と、必須か任意かが、ExecPlan 010 の表と過不足なく一致する', function () {
    $columns = array_column(Schema::getColumns('contracts'), 'nullable', 'name');

    expect(array_keys($columns, false, true))->toEqualCanonicalizing([
        'id', 'project_id', 'engineer_id', 'contract_party_type', 'start_date', 'end_date', 'rate', 'payment_terms_days',
    ])
        ->and(array_keys($columns, true, true))->toEqualCanonicalizing(['settlement_min', 'settlement_max', 'created_at', 'updated_at']);
});

test('当事者の組み合わせの値が、設計メモの3つ', function () {
    expect(array_map(fn (ContractPartyType $type): string => $type->value, ContractPartyType::cases()))
        ->toBe(['agent_client', 'agent_engineer', 'client_engineer_direct']);
});

test('エンジニアが当事者の組み合わせは agent_engineer と client_engineer_direct で、agent_client は入らない（本人に見せる契約と稼働中の判定。ExecPlan 011 U8）', function () {
    expect(ContractPartyType::engineerParties())->toBe([ContractPartyType::AgentEngineer, ContractPartyType::ClientEngineerDirect])
        ->and(array_map(fn (ContractPartyType $type): bool => $type->hasEngineerAsParty(), ContractPartyType::cases()))
        ->toBe([false, true, true]);
});

test('visibleToEngineer は、そのエンジニアの agent_engineer と client_engineer_direct の契約だけに絞る（ExecPlan 011 U8）', function () {
    $engineer = Engineer::factory()->createOne();
    $other = Engineer::factory()->createOne();
    $project = Project::factory()->createOne();
    $visible = [];
    foreach (ContractPartyType::cases() as $type) {
        $contract = Contract::factory()->for($project)->for($engineer)->createOne(['contract_party_type' => $type]);
        if ($type !== ContractPartyType::AgentClient) {
            $visible[] = $contract->id;
        }
        Contract::factory()->for($project)->for($other)->createOne(['contract_party_type' => $type]);
    }

    expect(Contract::query()->visibleToEngineer($engineer)->orderBy('id')->pluck('id')->all())->toBe($visible);
});
