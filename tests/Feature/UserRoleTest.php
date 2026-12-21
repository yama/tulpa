<?php

use App\Enums\UserRole;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ProductionBoot;

// ユーザーのロール（ExecPlan 007 U1）。ロールは既定値の無い必須の列で、一括代入では変えられない。
// 本番以外では一括代入そのものが例外になる（EloquentStrictnessTest）ので、捨てられることは production の条件で見る

uses(RefreshDatabase::class);

test('Factory の状態で作って読み直すと、ロールがその UserRole になる', function (Closure $state, UserRole $role) {
    /** @var Closure(UserFactory): UserFactory $state */
    $user = $state(User::factory())->createOne();

    expect(User::query()->findOrFail($user->id)->role)->toBe($role);
})->with([
    'owner()' => [fn (UserFactory $factory): UserFactory => $factory->owner(), UserRole::Owner],
    'agent()' => [fn (UserFactory $factory): UserFactory => $factory->agent(), UserRole::Agent],
    'engineer()' => [fn (UserFactory $factory): UserFactory => $factory->engineer(), UserRole::Engineer],
    'clientContact()' => [fn (UserFactory $factory): UserFactory => $factory->clientContact(), UserRole::ClientContact],
]);

test('ロールの値が設計書の表記で、表記が日本語の種別になる', function () {
    expect(array_map(fn (UserRole $role): array => [$role->value, $role->label()], UserRole::cases()))->toBe([
        ['owner', 'オーナー'],
        ['agent', 'エージェント'],
        ['engineer', 'エンジニア'],
        ['client_contact', 'クライアント担当者'],
    ]);
});

test('ロールを付けずに Factory で保存すると例外になり、ユーザーが増えない', function () {
    expect(fn () => User::factory()->create())->toThrow(QueryException::class)
        ->and(User::query()->count())->toBe(0);
});

test('本番では、一括代入でロールを渡して作っても、ロールは付かず保存が例外になる', function () {
    expect(fn () => ProductionBoot::run(fn () => User::query()->create([
        'name' => 'オーナー',
        'email' => 'owner@example.com',
        'password' => 'password-for-test',
        'role' => UserRole::Owner->value,
    ])))->toThrow(QueryException::class)
        ->and(User::query()->count())->toBe(0);
});

test('Enum に無い値をロールへ代入すると例外になる', function () {
    $user = User::factory()->engineer()->make();

    expect(fn () => $user->setAttribute('role', 'admin'))->toThrow(ValueError::class)
        ->and($user->role)->toBe(UserRole::Engineer);
});

test('本番では、fill() にロールを渡しても、ロールは変わらず、ほかの属性は変わる', function () {
    $user = User::factory()->engineer()->createOne();

    ProductionBoot::run(fn () => $user->fill(['name' => '変更後の名前', 'role' => UserRole::Owner->value])->save());

    $reloaded = User::query()->findOrFail($user->id);
    expect($reloaded->role)->toBe(UserRole::Engineer)
        ->and($reloaded->name)->toBe('変更後の名前');
});
