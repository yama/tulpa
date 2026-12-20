<?php

use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\SkillSheet;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;

// エンジニア・見込みエンジニア・スキルシートを見てよい範囲（ExecPlan 009 U3。access-control-and-roles.md「4」「6.4」）。
// 403 と 404 は can() では見分けられないので、ルートで使うときと同じ形で Gate::authorize() を呼び、応答の番号で見る

uses(RefreshDatabase::class);

const ENGINEER_DATA_MODELS = [Engineer::class, EngineerLead::class, SkillSheet::class];

/**
 * ユーザーでログインし、操作を Gate::authorize() に通したときの応答の番号
 *
 * @param  Model|class-string<Model>  $target
 */
function authorizeStatus(User $user, string $ability, Model|string $target): int
{
    Route::get('/policy-probe', function () use ($ability, $target): string {
        Gate::authorize($ability, $target);

        return 'ok';
    })->middleware('web');

    return actingAs($user)->get('/policy-probe')->getStatusCode();
}

/**
 * 別人2人分の Engineer・見込み・スキルシートを作り、ユーザーが Engineer を持てば、その見込みとスキルシートも作る。
 * 一覧から取り出した形（読み込んでいない関連に触ると例外になる）で、モデルごとに「自分」「別人」の1件ずつを返す
 *
 * @return array<string, Model>
 */
function engineerDataFor(User $user): array
{
    foreach (range(1, 2) as $ignored) {
        SkillSheet::factory()->for(Engineer::factory()->for(EngineerLead::factory()))->create();
    }
    $own = $user->engineer;
    if ($own !== null) {
        $own->engineerLead()->associate(EngineerLead::factory()->createOne())->save();
        SkillSheet::factory()->for($own)->create();
    }

    $targets = [];
    foreach (Engineer::query()->get() as $engineer) {
        $targets[($engineer->id === $own?->id ? '自分' : '別人').'の Engineer'] = $engineer;
    }
    foreach (EngineerLead::query()->get() as $lead) {
        $targets[($lead->id === $own?->engineer_lead_id ? '自分' : '別人').'の EngineerLead'] = $lead;
    }
    foreach (SkillSheet::query()->get() as $sheet) {
        $targets[($sheet->engineer_id === $own?->id ? '自分' : '別人').'の SkillSheet'] = $sheet;
    }

    return $targets;
}

// ユーザーの作り方・viewAny の応答・view の応答（自分のデータは、Engineer を持つユーザーにだけある）
dataset('見る人', [
    'オーナー' => [
        fn (UserFactory $factory): UserFactory => $factory->owner(),
        200,
        ['別人の Engineer' => 200, '別人の EngineerLead' => 200, '別人の SkillSheet' => 200],
    ],
    'エージェント' => [
        fn (UserFactory $factory): UserFactory => $factory->agent(),
        200,
        ['別人の Engineer' => 200, '別人の EngineerLead' => 200, '別人の SkillSheet' => 200],
    ],
    'エンジニア' => [
        fn (UserFactory $factory): UserFactory => $factory->engineer(),
        403,
        [
            '自分の Engineer' => 200, '自分の EngineerLead' => 404, '自分の SkillSheet' => 200,
            '別人の Engineer' => 404, '別人の EngineerLead' => 404, '別人の SkillSheet' => 404,
        ],
    ],
    'Engineer の無いエンジニア' => [
        fn (UserFactory $factory): UserFactory => $factory->engineerRoleOnly(),
        403,
        ['別人の Engineer' => 404, '別人の EngineerLead' => 404, '別人の SkillSheet' => 404],
    ],
    'クライアント担当者' => [
        fn (UserFactory $factory): UserFactory => $factory->clientContact(),
        403,
        ['別人の Engineer' => 404, '別人の EngineerLead' => 404, '別人の SkillSheet' => 404],
    ],
    'Engineer を持つクライアント担当者' => [
        fn (UserFactory $factory): UserFactory => $factory->clientContact()->has(Engineer::factory()),
        403,
        [
            '自分の Engineer' => 404, '自分の EngineerLead' => 404, '自分の SkillSheet' => 404,
            '別人の Engineer' => 404, '別人の EngineerLead' => 404, '別人の SkillSheet' => 404,
        ],
    ],
]);

test('一覧（viewAny）は、オーナーとエージェントだけに許し、ほかは 403', function (Closure $state, int $viewAny) {
    /** @var Closure(UserFactory): UserFactory $state */
    $user = $state(User::factory())->createOne();

    foreach (ENGINEER_DATA_MODELS as $model) {
        expect(authorizeStatus($user, 'viewAny', $model))->toBe($viewAny, $model);
    }
})->with('見る人');

test('1件（view）は、オーナーとエージェントに全件、エンジニアに自分の Engineer とスキルシートだけを許し、ほかは 404', function (Closure $state, int $viewAny, array $view) {
    /** @var Closure(UserFactory): UserFactory $state */
    // users の id を engineers の id と離し、2つの id を取り違えた判定が偶然の一致で通らないようにする
    $user = $state(User::factory())->createOne(['id' => 1_000_000]);

    $statuses = array_map(
        fn (Model $target): int => authorizeStatus($user, 'view', $target),
        engineerDataFor($user),
    );

    ksort($statuses);
    ksort($view);
    expect($statuses)->toBe($view);
})->with('見る人');

test('持ち主の無いスキルシートを、Engineer の無いエンジニアのものと見なさない', function () {
    $user = User::factory()->engineerRoleOnly()->createOne();

    expect(authorizeStatus($user, 'view', new SkillSheet))->toBe(404);
});

test('作成・編集・削除は、自分のデータでも、どのロールにも許さない', function (Closure $state) {
    /** @var Closure(UserFactory): UserFactory $state */
    $user = $state(User::factory())->createOne();

    foreach (ENGINEER_DATA_MODELS as $model) {
        expect(authorizeStatus($user, 'create', $model))->toBe(403, $model);
    }
    foreach (engineerDataFor($user) as $name => $target) {
        expect(authorizeStatus($user, 'update', $target))->toBe(403, $name)
            ->and(authorizeStatus($user, 'delete', $target))->toBe(403, $name);
    }
})->with('見る人');
