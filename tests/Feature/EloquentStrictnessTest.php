<?php

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Project;
use App\Models\SkillSheet;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Tests\Support\ProductionBoot;

// Eloquent の厳格な設定（ExecPlan 009 U1。AppServiceProvider）。違反は例外になり、本番では警告のログを残して続ける。
// ログは全体の一致で見るので、モデルと名前のほかに値が混ざれば落ちる

uses(RefreshDatabase::class);

/**
 * production で起動した状態で処理を実行し、その間のログを集める
 *
 * @param  Closure(): void  $callback
 * @return list<array{string, string, array<mixed>}> レベル・文・文脈
 */
function logsInProduction(Closure $callback): array
{
    /** @var ArrayObject<int, array{string, string, array<mixed>}> $logs */
    $logs = new ArrayObject;
    Event::listen(function (MessageLogged $event) use ($logs): void {
        $logs->append([$event->level, (string) $event->message, $event->context]);
    });

    ProductionBoot::run($callback);

    return array_values($logs->getArrayCopy());
}

dataset('一括代入できない列', [
    'Engineer の user_id' => [
        fn (): Model => Engineer::factory()->createOne(),
        'user_id',
        fn (): int => User::factory()->engineerRoleOnly()->createOne()->id,
    ],
    'Engineer の engineer_lead_id' => [
        fn (): Model => Engineer::factory()->for(EngineerLead::factory())->createOne(),
        'engineer_lead_id',
        fn (): int => EngineerLead::factory()->createOne()->id,
    ],
    'SkillSheet の engineer_id' => [
        fn (): Model => SkillSheet::factory()->createOne(),
        'engineer_id',
        fn (): int => Engineer::factory()->createOne()->id,
    ],
    'ClientContact の client_id' => [
        fn (): Model => ClientContact::factory()->createOne(),
        'client_id',
        fn (): int => Client::factory()->createOne()->id,
    ],
    'ClientContact の user_id' => [
        fn (): Model => ClientContact::factory()->for(User::factory()->clientContact())->createOne(),
        'user_id',
        fn (): int => User::factory()->clientContact()->createOne()->id,
    ],
    'Project の client_id' => [
        fn (): Model => Project::factory()->createOne(),
        'client_id',
        fn (): int => Client::factory()->createOne()->id,
    ],
    'Contract の project_id' => [
        fn (): Model => Contract::factory()->createOne(),
        'project_id',
        fn (): int => Project::factory()->createOne()->id,
    ],
    'Contract の engineer_id' => [
        fn (): Model => Contract::factory()->createOne(),
        'engineer_id',
        fn (): int => Engineer::factory()->createOne()->id,
    ],
    'User の role' => [
        fn (): Model => User::factory()->engineer()->createOne(),
        'role',
        fn (): string => UserRole::Owner->value,
    ],
]);

test('持ち主・参照・ロールの列を一括代入すると例外になる', function (Closure $create, string $column, Closure $newValue) {
    /** @var Closure(): Model $create */
    $model = $create();
    $original = $model->getAttribute($column);
    $value = $newValue();

    expect(fn () => $model->fill([$column => $value]))->toThrow(MassAssignmentException::class)
        ->and($model->getAttribute($column))->toBe($original);
})->with('一括代入できない列');

test('本番では、持ち主・参照・ロールの列の一括代入は、値が入らず警告のログに残る', function (Closure $create, string $column, Closure $newValue) {
    /** @var Closure(): Model $create */
    $model = $create();
    $original = $model->getAttribute($column);
    $value = $newValue();

    $logs = logsInProduction(function () use ($model, $column, $value): void {
        $model->fill([$column => $value])->save();
    });

    expect($model->refresh()->getAttribute($column))->toBe($original)
        ->and($logs)->toBe([
            ['warning', '一括代入できない属性を捨てた', ['model' => $model::class, 'names' => [$column]]],
        ]);
})->with('一括代入できない列');

test('まとめて読んだ Engineer の、読み込んでいない user に触ると例外になり、先に読み込めば通る', function () {
    $ids = Engineer::factory()->count(2)->create()->pluck('user_id')->all();

    expect(fn () => Engineer::query()->get()->map(fn (Engineer $engineer) => $engineer->user))
        ->toThrow(LazyLoadingViolationException::class)
        ->and(Engineer::query()->with('user')->get()->map(fn (Engineer $engineer) => $engineer->user?->id)->all())
        ->toEqualCanonicalizing($ids);
});

test('本番では、読み込んでいない user も正しく返り、警告のログに残る', function () {
    Engineer::factory()->count(2)->create();
    $engineers = Engineer::query()->get();

    $logs = logsInProduction(function () use ($engineers): void {
        foreach ($engineers as $engineer) {
            expect($engineer->user?->id)->toBe($engineer->user_id);
        }
    });

    $warning = ['warning', 'まとめて読んだモデルから、読み込んでいない関連を読んだ（N+1）', ['model' => Engineer::class, 'names' => ['user']]];
    expect($logs)->toBe([$warning, $warning]);
});

test('取り出していない列に触ると例外になる', function () {
    EngineerLead::factory()->createOne();
    $lead = EngineerLead::query()->select('id')->sole();

    expect(fn () => $lead->name)->toThrow(MissingAttributeException::class);
});

test('本番では、取り出していない列は null になり、警告のログに残る', function () {
    EngineerLead::factory()->createOne();
    $lead = EngineerLead::query()->select('id')->sole();

    $logs = logsInProduction(function () use ($lead): void {
        expect($lead->getAttribute('name'))->toBeNull();
    });

    expect($logs)->toBe([
        ['warning', '取り出していない列を読んだ', ['model' => EngineerLead::class, 'names' => ['name']]],
    ]);
});

test('production で起動した後に元の環境で起動をやり直すと、3つの違反がまた例外になる', function () {
    Engineer::factory()->count(2)->create();
    $violations = [
        MassAssignmentException::class => fn () => (new Engineer)->fill(['user_id' => 1]),
        LazyLoadingViolationException::class => fn () => Engineer::query()->get()->map(fn (Engineer $engineer) => $engineer->user),
        MissingAttributeException::class => fn () => Engineer::query()->select('id')->firstOrFail()->user_id,
    ];

    // production の間は、どれも例外にならない
    logsInProduction(function () use ($violations): void {
        foreach ($violations as $violate) {
            $violate();
        }
    });

    foreach ($violations as $exception => $violate) {
        expect($violate)->toThrow($exception);
    }
});
