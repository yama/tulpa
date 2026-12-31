<?php

use App\Enums\UserRole;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\SkillSheet;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

// エンジニア・見込みエンジニア・スキルシートの保存と関連（ExecPlan 009 U1）

uses(RefreshDatabase::class);

test('見込みから正式登録したエンジニアとスキルシートを保存し、読み直すと互いに辿れて値が同じ', function () {
    $leadValues = [
        'name' => '山田 太郎',
        'email' => 'taro@example.com',
        'profile_text' => "業務系の開発が中心です。\n週4日で参画できます。",
        'skills' => 'PHP、Laravel、髙度な設計😀',
    ];
    $sheetValues = [
        'skills' => 'PHP・Laravel・MySQL',
        'ai_skills' => '生成AIを使ったコードレビュー',
        'experience' => str_repeat('販売管理システムの開発。', 100),
    ];
    $lead = EngineerLead::query()->create($leadValues);
    $user = User::factory()->engineerRoleOnly()->createOne();
    $engineer = new Engineer;
    $engineer->user()->associate($user);
    $engineer->engineerLead()->associate($lead);
    $engineer->save();
    $sheet = $engineer->skillSheet()->create($sheetValues);

    $foundEngineer = User::query()->findOrFail($user->id)->engineer;
    $foundSheet = $foundEngineer?->skillSheet;
    $foundLead = $foundEngineer?->engineerLead;

    expect($foundEngineer?->id)->toBe($engineer->id)
        ->and($foundEngineer?->user?->id)->toBe($user->id)
        ->and($foundSheet?->id)->toBe($sheet->id)
        ->and($foundSheet?->only(array_keys($sheetValues)))->toBe($sheetValues)
        ->and($foundSheet?->engineer?->id)->toBe($engineer->id)
        ->and($foundLead?->id)->toBe($lead->id)
        ->and($foundLead?->only(array_keys($leadValues)))->toBe($leadValues)
        ->and(EngineerLead::query()->findOrFail($lead->id)->engineer?->id)->toBe($engineer->id);
});

test('見込みもスキルシートも無い Engineer を保存でき、関連は null になる', function () {
    $engineer = Engineer::query()->findOrFail(Engineer::factory()->createOne()->id);

    expect($engineer->engineerLead)->toBeNull()
        ->and($engineer->skillSheet)->toBeNull();
});

test('1人のユーザー・1件の見込みに2件目の Engineer、1件の Engineer に2件目のスキルシートは、一意の制約の例外になる', function (Closure $prepare) {
    /** @var Closure(): (Closure(): mixed) $prepare */
    $save = $prepare();
    $save();

    expect($save)->toThrow(UniqueConstraintViolationException::class);
})->with([
    'ユーザー' => [function (): Closure {
        $user = User::factory()->engineerRoleOnly()->createOne();

        return fn () => Engineer::factory()->for($user)->create();
    }],
    '見込み' => [function (): Closure {
        $lead = EngineerLead::factory()->createOne();

        return fn () => Engineer::factory()->for($lead)->create();
    }],
    'スキルシート' => [function (): Closure {
        $engineer = Engineer::factory()->createOne();

        return fn () => SkillSheet::factory()->for($engineer)->create();
    }],
]);

test('同じメールアドレスの見込みエンジニアを2件保存できる', function () {
    EngineerLead::factory()->count(2)->create(['email' => 'same@example.com']);

    expect(EngineerLead::query()->where('email', 'same@example.com')->count())->toBe(2);
});

test('参照されている行を消そうとすると、外部キーの制約の例外になり、どの行も残る', function (string $model) {
    /** @var class-string<User|EngineerLead|Engineer> $model */
    SkillSheet::factory()->for(Engineer::factory()->for(EngineerLead::factory()))->create();

    expect(fn () => $model::query()->sole()->delete())->toThrow(QueryException::class, 'foreign key constraint fails')
        ->and(User::query()->count())->toBe(1)
        ->and(EngineerLead::query()->count())->toBe(1)
        ->and(Engineer::query()->count())->toBe(1)
        ->and(SkillSheet::query()->count())->toBe(1);
})->with([
    'Engineer のいるユーザー' => [User::class],
    'Engineer の元になった見込み' => [EngineerLead::class],
    'スキルシートのある Engineer' => [Engineer::class],
]);

test('3つのテーブルの列と、必須か任意かが、ExecPlan 009 の表（engineer_leads は ExecPlan 028 と 029 で足した列を含む）と過不足なく一致する', function (string $table, array $required, array $optional) {
    $columns = array_column(Schema::getColumns($table), 'nullable', 'name');

    expect(array_keys($columns, false, true))->toEqualCanonicalizing(['id', ...$required])
        ->and(array_keys($columns, true, true))->toEqualCanonicalizing([...$optional, 'created_at', 'updated_at']);
})->with([
    ['engineer_leads', ['name', 'email', 'reminder_mode'], ['residence', 'years_of_experience', 'profile_text', 'skills', 'desired_work_style', 'consented_at', 'consent_text', 'assigned_agent_id', 'first_contacted_at', 'first_contact_method', 'status', 'interview_candidates', 'interview_scheduled_at', 'next_action_on']],
    ['engineers', ['user_id'], ['engineer_lead_id']],
    ['skill_sheets', ['engineer_id', 'skills'], ['ai_skills', 'experience']],
]);

test('Factory でユーザーと Engineer のどちらから作っても、エンジニアのロールのユーザー1人に Engineer が1件ずつ', function (Closure $create, int $count) {
    $create();

    $users = User::query()->with('engineer')->get();
    expect($users)->toHaveCount($count)
        ->and(Engineer::query()->count())->toBe($count);
    foreach ($users as $user) {
        expect($user->role)->toBe(UserRole::Engineer)
            ->and($user->engineer)->not->toBeNull();
    }
})->with([
    'ユーザーから1人' => [fn () => User::factory()->engineer()->create(), 1],
    'ユーザーから3人' => [fn () => User::factory()->count(3)->engineer()->create(), 3],
    'Engineer から1人' => [fn () => Engineer::factory()->create(), 1],
    'Engineer から3人' => [fn () => Engineer::factory()->count(3)->create(), 3],
]);

test('エンジニア以外のロールで作ったユーザーは Engineer を持たない', function (Closure $state) {
    /** @var Closure(UserFactory): UserFactory $state */
    $user = $state(User::factory())->createOne();

    expect($user->engineer)->toBeNull()
        ->and(Engineer::query()->count())->toBe(0);
})->with([
    'owner()' => [fn (UserFactory $factory): UserFactory => $factory->owner()],
    'agent()' => [fn (UserFactory $factory): UserFactory => $factory->agent()],
    'clientContact()' => [fn (UserFactory $factory): UserFactory => $factory->clientContact()],
]);
