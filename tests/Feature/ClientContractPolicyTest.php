<?php

use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PolicyProbe;

// クライアント・クライアント担当者・案件・契約を見てよい範囲（ExecPlan 010 U4。access-control-and-roles.md「4」と補足、「6.4」）。
// 403 と 404 は can() では見分けられないので、応答の番号で見る（tests/Support/PolicyProbe.php）

uses(RefreshDatabase::class);

const CLIENT_CONTRACT_MODELS = [Client::class, ClientContact::class, Project::class, Contract::class];

/**
 * クライアント（担当者1人）・案件・契約を作る。契約は渡したエンジニアに、当事者の組み合わせ3つの分を作る。
 * 作った行の id を、名前の接頭辞を付けて $ids に足す
 *
 * @param  array<string, array{class-string<Model>, int}>  $ids
 */
function clientWithContracts(array &$ids, string $prefix, ?Engineer $engineer, ?User $contactUser = null): void
{
    $client = Client::factory()->createOne();
    $contact = ClientContact::factory()->for($client);
    $contact = ($contactUser !== null ? $contact->for($contactUser) : $contact)->createOne();
    // 案件と契約の id を、users・engineers の id と離す（持ち主の番号の取り違えが、偶然の一致で通らないようにする）
    $project = Project::factory()->for($client)->createOne(['id' => 3_000_000 + count($ids)]);

    $ids[$prefix.'Client'] = [Client::class, $client->id];
    $ids[$prefix.'ClientContact'] = [ClientContact::class, $contact->id];
    $ids[$prefix.'Project'] = [Project::class, $project->id];

    if ($engineer === null) {
        return;
    }
    foreach (ContractPartyType::cases() as $type) {
        $contract = Contract::factory()->for($project)->for($engineer)->createOne([
            'id' => 2_000_000 + count($ids),
            'contract_party_type' => $type,
        ]);
        $ids[$prefix.'Contract（'.$type->value.'）'] = [Contract::class, $contract->id];
    }
}

/**
 * 別人のクライアント・担当者・案件・契約を作り、ユーザーが Engineer を持てば自分の契約（とその案件・クライアント・担当者）を、
 * ロールがクライアント担当者なら自社のクライアント・自分の担当者の行・自社の案件と、その案件の別人のエンジニアの契約を作る。
 * 一覧から取り出した形（読み込んでいない関連に触ると例外になる）で、名前ごとに1件を返す
 *
 * @return array<string, Model>
 */
function clientContractDataFor(User $user): array
{
    $ids = [];
    clientWithContracts($ids, '別人の ', Engineer::factory()->createOne());
    if ($user->engineer !== null) {
        clientWithContracts($ids, '自分の契約の ', $user->engineer);
    }
    if ($user->role === UserRole::ClientContact) {
        // 自社の案件に別人のエンジニアの契約を置き、担当者に自社の案件の契約を見せる判定が通らないことを確かめる
        clientWithContracts($ids, '自社の ', Engineer::factory()->createOne(), $user);
    }

    /** @var array<class-string<Model>, Collection<int, Model>> $loaded */
    $loaded = [];
    foreach (CLIENT_CONTRACT_MODELS as $model) {
        $loaded[$model] = $model::query()->get();
    }

    $targets = [];
    foreach ($ids as $name => [$model, $id]) {
        $targets[$name] = $loaded[$model]->find($id) ?? throw new LogicException("{$name} を読み直せない");
    }

    return $targets;
}

/**
 * どの名前にも同じ応答を返す表
 *
 * @param  list<string>  $prefixes
 * @return array<string, int>
 */
function allClientContractData(array $prefixes, int $status): array
{
    $view = [];
    foreach ($prefixes as $prefix) {
        foreach (['Client', 'ClientContact', 'Project'] as $model) {
            $view[$prefix.$model] = $status;
        }
        foreach (ContractPartyType::cases() as $type) {
            $view[$prefix.'Contract（'.$type->value.'）'] = $status;
        }
    }

    return $view;
}

// ユーザーの作り方・viewAny の応答・view の応答・作成と編集を許すか（ExecPlan 011。CLIENT_CONTRACT_EDITABLE_MODELS のモデルで）
dataset('見る人', [
    'オーナー' => [
        fn (UserFactory $factory): UserFactory => $factory->owner(),
        200,
        allClientContractData(['別人の '], 200),
        true,
    ],
    'エージェント' => [
        fn (UserFactory $factory): UserFactory => $factory->agent(),
        200,
        allClientContractData(['別人の '], 200),
        true,
    ],
    'エンジニア' => [
        fn (UserFactory $factory): UserFactory => $factory->engineer(),
        403,
        [
            ...allClientContractData(['別人の ', '自分の契約の '], 404),
            '自分の契約の Contract（agent_engineer）' => 200,
            '自分の契約の Contract（client_engineer_direct）' => 200,
        ],
        false,
    ],
    'Engineer の無いエンジニア' => [
        fn (UserFactory $factory): UserFactory => $factory->engineerRoleOnly(),
        403,
        allClientContractData(['別人の '], 404),
        false,
    ],
    'クライアント担当者' => [
        fn (UserFactory $factory): UserFactory => $factory->clientContact(),
        403,
        allClientContractData(['別人の ', '自社の '], 404),
        false,
    ],
    'Engineer を持つクライアント担当者' => [
        fn (UserFactory $factory): UserFactory => $factory->clientContact()->has(Engineer::factory()),
        403,
        allClientContractData(['別人の ', '自分の契約の ', '自社の '], 404),
        false,
    ],
]);

test('一覧（viewAny）は、オーナーとエージェントだけに許し、ほかは 403', function (Closure $state, int $viewAny) {
    /** @var Closure(UserFactory): UserFactory $state */
    $user = $state(User::factory())->createOne();

    foreach (CLIENT_CONTRACT_MODELS as $model) {
        expect(PolicyProbe::status($user, 'viewAny', $model))->toBe($viewAny, $model);
    }
})->with('見る人');

test('1件（view）は、オーナーとエージェントに全件、エンジニアに自分の agent_engineer・client_engineer_direct の契約だけを許し、ほかは 404', function (Closure $state, int $viewAny, array $view) {
    /** @var Closure(UserFactory): UserFactory $state */
    // users の id を engineers の id と離し、2つの id を取り違えた判定が偶然の一致で通らないようにする
    $user = $state(User::factory())->createOne(['id' => 1_000_000]);

    $statuses = array_map(
        fn (Model $target): int => PolicyProbe::status($user, 'view', $target),
        clientContractDataFor($user),
    );

    ksort($statuses);
    ksort($view);
    expect($statuses)->toBe($view);
})->with('見る人');

// 作成・編集を許すモデル（ExecPlan 011。U2 でクライアント、U3 で案件、U4 で契約の作成、U5 で契約の編集。クライアント担当者は ExecPlan 024 U1。
// access-control-and-roles.md「3.1」「3.2」）。
// 許すロールは「見る人」の4つ目の値。エンジニアの自分の契約の案件の view が 404 のままなことは、上の view の表が確かめる
const CLIENT_CONTRACT_CREATABLE_MODELS = [Client::class, ClientContact::class, Project::class, Contract::class];

// 契約の update は条件の変更と途中終了（U5）と開始前の修正（U6）で使う。
// 今は CREATABLE と同じ中身だが、create と update は別の判定なので分けて持つ（片方だけを許すモデルを足したときに、もう片方の期待を変えずに済む）
const CLIENT_CONTRACT_EDITABLE_MODELS = [Client::class, ClientContact::class, Project::class, Contract::class];

test('作成と編集はクライアント・クライアント担当者・案件・契約を、オーナーとエージェントに許し、ほかのロールは自分の行でも 403。削除はどのロールにも許さない', function (Closure $state, int $viewAny, array $view, bool $isEditor) {
    /** @var Closure(UserFactory): UserFactory $state */
    $user = $state(User::factory())->createOne();

    foreach (CLIENT_CONTRACT_MODELS as $model) {
        $expected = $isEditor && in_array($model, CLIENT_CONTRACT_CREATABLE_MODELS, true) ? 200 : 403;
        expect(PolicyProbe::status($user, 'create', $model))->toBe($expected, $model);
    }
    foreach (clientContractDataFor($user) as $name => $target) {
        $expected = $isEditor && in_array($target::class, CLIENT_CONTRACT_EDITABLE_MODELS, true) ? 200 : 403;
        expect(PolicyProbe::status($user, 'update', $target))->toBe($expected, $name)
            ->and(PolicyProbe::status($user, 'delete', $target))->toBe(403, $name);
    }
})->with('見る人');
