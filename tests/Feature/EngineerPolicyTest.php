<?php

use App\Enums\UserRole;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\SkillSheet;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PolicyProbe;

// エンジニア・見込みエンジニア・スキルシートを見てよい範囲（ExecPlan 009 U3。access-control-and-roles.md「4」「6.4」）。
// 403 と 404 は can() では見分けられないので、応答の番号で見る（tests/Support/PolicyProbe.php）

uses(RefreshDatabase::class);

const ENGINEER_DATA_MODELS = [Engineer::class, EngineerLead::class, SkillSheet::class];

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

// ユーザーの作り方・viewAny の応答・view の応答（自分のデータは、Engineer を持つユーザーにだけある）・スキルシートの create の応答
dataset('見る人', [
    'オーナー' => [
        fn (UserFactory $factory): UserFactory => $factory->owner(),
        200,
        ['別人の Engineer' => 200, '別人の EngineerLead' => 200, '別人の SkillSheet' => 200],
        403,
    ],
    'エージェント' => [
        fn (UserFactory $factory): UserFactory => $factory->agent(),
        200,
        ['別人の Engineer' => 200, '別人の EngineerLead' => 200, '別人の SkillSheet' => 200],
        403,
    ],
    'エンジニア' => [
        fn (UserFactory $factory): UserFactory => $factory->engineer(),
        403,
        [
            '自分の Engineer' => 200, '自分の EngineerLead' => 404, '自分の SkillSheet' => 200,
            '別人の Engineer' => 404, '別人の EngineerLead' => 404, '別人の SkillSheet' => 404,
        ],
        200,
    ],
    'Engineer の無いエンジニア' => [
        fn (UserFactory $factory): UserFactory => $factory->engineerRoleOnly(),
        403,
        ['別人の Engineer' => 404, '別人の EngineerLead' => 404, '別人の SkillSheet' => 404],
        403,
    ],
    'クライアント担当者' => [
        fn (UserFactory $factory): UserFactory => $factory->clientContact(),
        403,
        ['別人の Engineer' => 404, '別人の EngineerLead' => 404, '別人の SkillSheet' => 404],
        403,
    ],
    'Engineer を持つクライアント担当者' => [
        fn (UserFactory $factory): UserFactory => $factory->clientContact()->has(Engineer::factory()),
        403,
        [
            '自分の Engineer' => 404, '自分の EngineerLead' => 404, '自分の SkillSheet' => 404,
            '別人の Engineer' => 404, '別人の EngineerLead' => 404, '別人の SkillSheet' => 404,
        ],
        403,
    ],
]);

test('一覧（viewAny）は、オーナーとエージェントだけに許し、ほかは 403', function (Closure $state, int $viewAny) {
    /** @var Closure(UserFactory): UserFactory $state */
    $user = $state(User::factory())->createOne();

    foreach (ENGINEER_DATA_MODELS as $model) {
        expect(PolicyProbe::status($user, 'viewAny', $model))->toBe($viewAny, $model);
    }
})->with('見る人');

test('1件（view）は、オーナーとエージェントに全件、エンジニアに自分の Engineer とスキルシートだけを許し、ほかは 404', function (Closure $state, int $viewAny, array $view) {
    /** @var Closure(UserFactory): UserFactory $state */
    // users の id を engineers の id と離し、2つの id を取り違えた判定が偶然の一致で通らないようにする
    $user = $state(User::factory())->createOne(['id' => 1_000_000]);

    $statuses = array_map(
        fn (Model $target): int => PolicyProbe::status($user, 'view', $target),
        engineerDataFor($user),
    );

    ksort($statuses);
    ksort($view);
    expect($statuses)->toBe($view);
})->with('見る人');

test('持ち主の無いスキルシートを、Engineer の無いエンジニアのものと見なさない', function () {
    $user = User::factory()->engineerRoleOnly()->createOne();

    expect(PolicyProbe::status($user, 'view', new SkillSheet))->toBe(404)
        ->and(PolicyProbe::status($user, 'update', new SkillSheet))->toBe(404);
});

test('スキルシートの作成は、Engineer のあるエンジニアだけに許し、ほかは 403', function (Closure $state, int $viewAny, array $view, int $createSkillSheet) {
    /** @var Closure(UserFactory): UserFactory $state */
    $user = $state(User::factory())->createOne();

    expect(PolicyProbe::status($user, 'create', SkillSheet::class))->toBe($createSkillSheet);
})->with('見る人');

test('スキルシートの編集は、エンジニア本人だけに許し、見られるオーナーとエージェントも含めて、ほかは 404', function (Closure $state) {
    /** @var Closure(UserFactory): UserFactory $state */
    $user = $state(User::factory())->createOne(['id' => 1_000_000]);
    $sheets = array_filter(engineerDataFor($user), fn (Model $target): bool => $target instanceof SkillSheet);

    expect($sheets)->toHaveKey('別人の SkillSheet');
    foreach ($sheets as $name => $sheet) {
        $isAllowed = $name === '自分の SkillSheet' && $user->role === UserRole::Engineer;
        expect(PolicyProbe::status($user, 'update', $sheet))->toBe($isAllowed ? 200 : 404, $name);
    }
})->with('見る人');

test('スキルシートの削除と、エンジニアの作成・編集・削除と、見込みエンジニアの作成は、自分のデータでも、どのロールにも許さない。見込みエンジニアの編集（担当者と初回連絡。ExecPlan 028 U3）と削除（同 U4）は、オーナーとエージェントだけに許し、ほかは 403', function (Closure $state) {
    /** @var Closure(UserFactory): UserFactory $state */
    $user = $state(User::factory())->createOne();

    foreach ([Engineer::class, EngineerLead::class] as $model) {
        expect(PolicyProbe::status($user, 'create', $model))->toBe(403, $model);
    }
    foreach (engineerDataFor($user) as $name => $target) {
        $isAllowed = $target instanceof EngineerLead && in_array($user->role, [UserRole::Owner, UserRole::Agent], true);
        expect(PolicyProbe::status($user, 'delete', $target))->toBe($isAllowed ? 200 : 403, $name);
        // スキルシートの編集は、上のテストが見る
        if (! $target instanceof SkillSheet) {
            expect(PolicyProbe::status($user, 'update', $target))->toBe($isAllowed ? 200 : 403, $name);
        }
    }
})->with('見る人');
