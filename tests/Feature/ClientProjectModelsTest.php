<?php

use App\Enums\ProjectStatus;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

// クライアント・クライアント担当者・案件の保存と関連（ExecPlan 010 U1）

uses(RefreshDatabase::class);

test('クライアントに担当者2人と案件2件を保存し、読み直すと互いに辿れて値が日本語を含めて同じ', function () {
    $clientValues = [
        'name' => '株式会社髙橋システム',
        'address' => '東京都千代田区丸の内1-1-1',
        'notes' => "支払いは月末締め翌月末払い。\n担当の交代が多い😀",
    ];
    $contactValues = [
        ['name' => '佐藤 花子', 'email' => 'hanako@example.com'],
        ['name' => '鈴木 一郎', 'email' => 'ichiro@example.com'],
    ];
    $projectValues = [
        [
            'title' => '販売管理システムの刷新',
            'description' => str_repeat('既存の販売管理を Laravel へ移す。', 100),
            'skills' => 'PHP、Laravel、MySQL',
            'rate_min' => 600000,
            'rate_max' => 800000,
            'location' => '東京都港区（週2日出社）',
            'utilization_rate' => 100,
            'commercial_flow' => '株式会社髙橋システム → 自社',
            'status' => ProjectStatus::Active,
        ],
        [
            'title' => '社内ツールの保守',
            'description' => null,
            'skills' => null,
            'rate_min' => null,
            'rate_max' => null,
            'location' => null,
            'utilization_rate' => null,
            'commercial_flow' => null,
            'status' => ProjectStatus::BeforeStart,
        ],
    ];
    $client = Client::query()->create($clientValues);
    $user = User::factory()->clientContact()->createOne();
    $contacts = [];
    foreach ($contactValues as $index => $values) {
        $contact = new ClientContact($values);
        $contact->client()->associate($client);
        if ($index === 0) {
            $contact->user()->associate($user);
        }
        $contact->save();
        $contacts[] = $contact;
    }
    $projects = [];
    foreach ($projectValues as $values) {
        $project = new Project($values);
        $project->client()->associate($client);
        $project->save();
        $projects[] = $project;
    }

    $found = Client::query()->with(['contacts.client', 'contacts.user', 'projects.client'])->findOrFail($client->id);

    expect($found->only(array_keys($clientValues)))->toBe($clientValues)
        ->and($found->contacts->sortBy('id')->pluck('id')->all())->toBe(array_map(fn (ClientContact $c): int => $c->id, $contacts))
        ->and($found->projects->sortBy('id')->pluck('id')->all())->toBe(array_map(fn (Project $p): int => $p->id, $projects));
    foreach ($found->contacts->sortBy('id')->values() as $index => $contact) {
        expect($contact->only(['name', 'email']))->toBe($contactValues[$index])
            ->and($contact->client?->id)->toBe($client->id)
            ->and($contact->user?->id)->toBe($index === 0 ? $user->id : null);
    }
    foreach ($found->projects->sortBy('id')->values() as $index => $project) {
        expect($project->only(array_keys($projectValues[$index])))->toBe($projectValues[$index])
            ->and($project->client?->id)->toBe($client->id);
    }
});

test('ユーザーの無い担当者を保存でき、関連は null になる', function () {
    $contact = ClientContact::query()->findOrFail(ClientContact::factory()->createOne()->id);

    expect($contact->user_id)->toBeNull()
        ->and($contact->user)->toBeNull();
});

test('同じユーザーに2人目の担当者を保存すると、一意の制約の例外になる', function () {
    $user = User::factory()->clientContact()->createOne();
    ClientContact::factory()->for($user)->create();

    expect(fn () => ClientContact::factory()->for($user)->create())->toThrow(UniqueConstraintViolationException::class)
        ->and(ClientContact::query()->count())->toBe(1);
});

test('同じメールアドレスの担当者を2人保存できる', function () {
    ClientContact::factory()->count(2)->create(['email' => 'same@example.com']);

    expect(ClientContact::query()->where('email', 'same@example.com')->count())->toBe(2);
});

test('参照されている行を消そうとすると、外部キーの制約の例外になり、どの行も残る', function (Closure $prepare, Closure $target) {
    /** @var Closure(Client): void $prepare */
    /** @var Closure(): (Client|User) $target */
    $client = Client::factory()->createOne();
    $prepare($client);
    $counts = fn (): array => [Client::query()->count(), ClientContact::query()->count(), Project::query()->count(), User::query()->count()];
    $before = $counts();

    expect(fn () => $target()->delete())->toThrow(QueryException::class, 'foreign key constraint fails')
        ->and($counts())->toBe($before);
})->with([
    '担当者のいるクライアント' => [
        fn (Client $client) => ClientContact::factory()->for($client)->create(),
        fn (): Client => Client::query()->sole(),
    ],
    '案件のあるクライアント' => [
        fn (Client $client) => Project::factory()->for($client)->create(),
        fn (): Client => Client::query()->sole(),
    ],
    '担当者に結ばれたユーザー' => [
        fn (Client $client) => ClientContact::factory()->for($client)->for(User::factory()->clientContact())->create(),
        fn (): User => User::query()->sole(),
    ],
]);

test('3つのテーブルの列と、必須か任意かが、ExecPlan 010 の表と過不足なく一致する（案件の商流は、後から足した列）', function (string $table, array $required, array $optional) {
    $columns = array_column(Schema::getColumns($table), 'nullable', 'name');

    expect(array_keys($columns, false, true))->toEqualCanonicalizing(['id', ...$required])
        ->and(array_keys($columns, true, true))->toEqualCanonicalizing([...$optional, 'created_at', 'updated_at']);
})->with([
    ['clients', ['name'], ['address', 'notes']],
    ['client_contacts', ['client_id', 'name', 'email', 'is_active'], ['user_id']],
    ['projects', ['client_id', 'title', 'status'], ['description', 'skills', 'rate_min', 'rate_max', 'location', 'utilization_rate', 'commercial_flow']],
]);

test('案件の状態の値が、稼働前・稼働中・終了の3つ', function () {
    expect(array_map(fn (ProjectStatus $status): string => $status->value, ProjectStatus::cases()))
        ->toBe(['before_start', 'active', 'ended']);
});

test('状態を選ばずに案件を保存すると例外になり、案件が増えない', function () {
    expect(fn () => Project::factory()->create(['status' => null]))->toThrow(QueryException::class)
        ->and(Project::query()->count())->toBe(0);
});
