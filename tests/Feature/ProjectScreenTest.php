<?php

use App\Enums\ProjectStatus;
use App\Enums\UserRole;
use App\Http\Requests\ProjectRequest;
use App\Models\Client;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OpenedRows;
use Tests\Support\PageHeading;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

// 案件の登録・詳細・編集の画面（ExecPlan 011 U3。requirements.md「3.3」「4.5.2」、project-contract-lifecycle.md「3」、
// access-control-and-roles.md「3.1」「3.2」「6.4」）。選択欄の部品そのものは ComponentTest、Policy は ClientContractPolicyTest

uses(RefreshDatabase::class);

/** 画面に出す値。日本語とエスケープの要る記号を含める */
const PROJECT_INPUT = [
    'title' => '基幹<b>"システム" & 刷新</b>',
    'description' => "1行目の概要\n2行目の概要",
    'skills' => "PHP\nLaravel",
    'rate_min' => '600000',
    'rate_max' => '800000',
    'location' => '東京都港区',
    'utilization_rate' => '80',
    'commercial_flow' => '元請け<b>"A" & B</b> → 自社',
    'status' => 'active',
];

/** 保存した後の値（数の列は整数で読み直す） */
const PROJECT_SAVED = [
    'title' => PROJECT_INPUT['title'],
    'description' => PROJECT_INPUT['description'],
    'skills' => PROJECT_INPUT['skills'],
    'rate_min' => 600000,
    'rate_max' => 800000,
    'location' => PROJECT_INPUT['location'],
    'utilization_rate' => 80,
    'commercial_flow' => PROJECT_INPUT['commercial_flow'],
    'status' => ProjectStatus::Active,
];

const PROJECT_COLUMNS = ['client_id', 'title', 'description', 'skills', 'rate_min', 'rate_max', 'location', 'utilization_rate', 'commercial_flow', 'status'];

/** 開けるロール。RouteAccess の表から作らず直に書く */
const PROJECT_SCREEN_ROLES = [UserRole::Owner, UserRole::Agent];

/** 範囲外のロール */
const PROJECT_OTHER_ROLES = [UserRole::Engineer, UserRole::ClientContact];

function projectEditor(UserRole $role = UserRole::Agent): User
{
    return User::factory()->createOne(['role' => $role]);
}

/**
 * ルートへ要求を送る（get・post・put）。get は本文を送らない
 *
 * @param  array<string, mixed>  $data
 * @return TestResponse<Response>
 */
function projectRequest(string $method, string $url, array $data = []): TestResponse
{
    return match ($method) {
        'get' => get($url),
        'post' => post($url, $data),
        'put' => put($url, $data),
        default => throw new LogicException("知らないメソッド: {$method}"),
    };
}

/**
 * 案件の行（比べる列だけ）
 *
 * @return list<array<string, mixed>>
 */
function projectRows(): array
{
    return array_values(Project::query()->orderBy('id')->get(['id', ...PROJECT_COLUMNS])
        ->map(fn (Project $project): array => $project->only(['id', ...PROJECT_COLUMNS]))
        ->all());
}

/**
 * 保存した値（client_id を除く）
 *
 * @return array<string, mixed>
 */
function projectSaved(Project $project): array
{
    return $project->only(array_keys(PROJECT_SAVED));
}

/**
 * ルートに渡す値（クライアントのルートはクライアント、案件のルートは案件）
 */
function projectRouteTarget(string $target, Project $project): Model
{
    return $target === 'client' ? $project->client()->sole() : $project;
}

/**
 * ルートに渡すものの id（クライアントのルートはクライアント、案件のルートは案件）
 */
function projectRouteId(string $target, Project $project): int
{
    return $target === 'client' ? $project->client_id : $project->id;
}

// 足したルートすべて（メソッド・ルート名・ルートに渡すもの）
dataset('project routes', [
    '登録の画面' => ['get', 'agent.clients.projects.create', 'client'],
    '登録' => ['post', 'agent.clients.projects.store', 'client'],
    '詳細' => ['get', 'agent.clients.projects.show', 'project'],
    '編集の画面' => ['get', 'agent.clients.projects.edit', 'project'],
    '編集' => ['put', 'agent.clients.projects.update', 'project'],
]);

test('案件の画面は、オーナーとエージェントだけが開け、ほかのロールは 403', function (string $method, string $name, string $target, UserRole $role) {
    $project = Project::factory()->createOne();
    $url = route($name, projectRouteTarget($target, $project));

    actingAs(projectEditor($role));
    $response = projectRequest($method, $url, [...PROJECT_INPUT, ...OpenedRows::field($project)]);

    if (! in_array($role, PROJECT_SCREEN_ROLES, true)) {
        $response->assertForbidden();
    } elseif ($method === 'get') {
        $response->assertOk();
    } else {
        // 登録・編集は、保存した案件の詳細へ移る（ログイン画面へ送られたのではない）
        $saved = $target === 'project' ? $project : Project::query()->whereKeyNot($project->id)->sole();
        $response->assertRedirect(route('agent.clients.projects.show', $saved));
        expect($response->headers->get('Location'))->not->toContain('/login');
    }
})->with('project routes')->with(UserRole::cases());

test('Policy が拒否すると、オーナーとエージェントでも、どの案件の画面も 403 で、行は増えず変わらない', function (string $method, string $name, string $target, UserRole $role) {
    // ルートのロールの制限とは別に、コントローラーと ProjectRequest が Policy を通していることを確かめる
    $project = Project::factory()->createOne();
    $before = projectRows();
    Gate::before(fn (): bool => false);
    actingAs(projectEditor($role));

    projectRequest($method, route($name, projectRouteTarget($target, $project)), PROJECT_INPUT)->assertForbidden();

    expect(projectRows())->toBe($before);
})->with('project routes')->with(PROJECT_SCREEN_ROLES);

test('登録はクライアントの有無によらず create、編集はその案件の update で判定する', function () {
    // create と update は同じロールに許すので、片方だけを拒否して、振り分けと渡す案件を確かめる
    $project = Project::factory()->createOne();
    $other = Project::factory()->createOne();
    $before = projectRows();
    actingAs(projectEditor());

    // その案件の update だけを拒否する: 登録とほかの案件の編集は通る
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof Project && $arguments[0]->is($project) ? false : null);
    get(route('agent.clients.projects.create', $project->client_id))->assertOk();
    get(route('agent.clients.projects.edit', $project))->assertForbidden();
    put(route('agent.clients.projects.update', $project), [...PROJECT_INPUT, ...OpenedRows::field($project)])->assertForbidden();
    expect(projectRows())->toBe($before);
    put(route('agent.clients.projects.update', $other), [...PROJECT_INPUT, ...OpenedRows::field($other)])->assertRedirect(route('agent.clients.projects.show', $other));
    post(route('agent.clients.projects.store', $project->client_id), PROJECT_INPUT)->assertRedirect();
    expect(Project::query()->count())->toBe(3);
});

test('登録は create を拒否すると 403 で、編集は通る', function () {
    $project = Project::factory()->createOne();
    actingAs(projectEditor());

    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'create' ? false : null);
    get(route('agent.clients.projects.create', $project->client_id))->assertForbidden();
    post(route('agent.clients.projects.store', $project->client_id), PROJECT_INPUT)->assertForbidden();
    expect(Project::query()->count())->toBe(1);
    get(route('agent.clients.projects.edit', $project))->assertOk();
    put(route('agent.clients.projects.update', $project), [...PROJECT_INPUT, ...OpenedRows::field($project)])->assertRedirect(route('agent.clients.projects.show', $project));
});

test('案件の画面を未ログインで開くと、ログイン画面へ送られ、行は増えず変わらない', function (string $method, string $name, string $target) {
    $project = Project::factory()->createOne();
    $before = projectRows();

    projectRequest($method, route($name, projectRouteTarget($target, $project)), PROJECT_INPUT)->assertRedirect('/login');

    expect(projectRows())->toBe($before);
})->with('project routes');

test('範囲外のロールには、クライアント・案件の id が有っても無くても 403 で、行は増えず変わらない（id の有無を漏らさない）', function (string $method, string $name, string $target, UserRole $role) {
    // ロールの制限が、ルートのモデルの結び付けより先にかかる（bootstrap/app.php のミドルウェアの優先順。access-control-and-roles.md「6.4」）
    $project = Project::factory()->createOne();
    $existing = projectRouteTarget($target, $project);
    $before = projectRows();
    actingAs(projectEditor($role));

    projectRequest($method, route($name, $existing), PROJECT_INPUT)->assertForbidden();
    projectRequest($method, route($name, projectRouteId($target, $project) + 1000), PROJECT_INPUT)->assertForbidden();

    expect(projectRows())->toBe($before);
})->with('project routes')->with(PROJECT_OTHER_ROLES);

test('存在しないクライアント・案件の画面は、オーナーとエージェントには 404 で、行は増えず変わらない', function (string $method, string $name, string $target, UserRole $role) {
    $project = Project::factory()->createOne();
    $before = projectRows();
    actingAs(projectEditor($role));

    projectRequest($method, route($name, projectRouteId($target, $project) + 1000), PROJECT_INPUT)->assertNotFound();

    expect(projectRows())->toBe($before);
})->with('project routes')->with(PROJECT_SCREEN_ROLES);

test('存在しないクライアント・案件の画面を未ログインで開くと、ログイン画面へ送られる', function (string $method, string $name, string $target) {
    $project = Project::factory()->createOne();

    projectRequest($method, route($name, projectRouteId($target, $project) + 1000), PROJECT_INPUT)->assertRedirect('/login');
})->with('project routes');

test('クライアントの詳細から登録すると、そのクライアントに結ばれ、詳細へ移って通知表示と全項目が出て、クライアントの詳細の一覧に出る', function (UserRole $role) {
    $client = Client::factory()->createOne(['name' => '株式会社テスト']);
    $other = Client::factory()->createOne();
    actingAs(projectEditor($role));

    // クライアントの詳細に登録へのリンクがある
    get(route('agent.clients.show', $client))->assertOk()
        ->assertSee('href="'.route('agent.clients.projects.create', $client).'"', false);

    // 本文の client_id（別のクライアント）は使わない
    $response = post(route('agent.clients.projects.store', $client), [...PROJECT_INPUT, 'client_id' => $other->id]);

    $project = Project::query()->sole();
    $response->assertRedirect(route('agent.clients.projects.show', $project));
    expect($project->client_id)->toBe($client->id)
        ->and(projectSaved($project))->toBe(PROJECT_SAVED);

    $show = get(route('agent.clients.projects.show', $project))->assertOk()
        ->assertSee('<p role="status" class="alert alert-success">案件を登録しました。</p>', false)
        ->assertSeeInOrder([
            'クライアント', '株式会社テスト',
            '案件名', e(PROJECT_INPUT['title']),
            '状態', '稼働中',
            '概要', e(PROJECT_INPUT['description']),
            '必要スキル', e(PROJECT_INPUT['skills']),
            '単価レンジ（月額・税抜）', '600,000円〜800,000円',
            '勤務地', '東京都港区',
            '稼働率', '80%',
            '商流', e(PROJECT_INPUT['commercial_flow']),
        ], false)
        ->assertSee('href="'.route('agent.clients.show', $client).'"', false);
    PageHeading::assertOne((string) $show->getContent(), PROJECT_INPUT['title']);
    expect((string) $show->getContent())->not->toContain('<b>');

    // 通知は1回だけ
    get(route('agent.clients.projects.show', $project))->assertOk()->assertDontSee('role="status"', false);

    $clientShow = (string) get(route('agent.clients.show', $client))->assertOk()->getContent();
    expect($clientShow)->toMatch('#<td><a href="'.preg_quote(route('agent.clients.projects.show', $project), '#').'" class="link">'
        .preg_quote(e(PROJECT_INPUT['title']), '#').'</a>\s*</td>\s*<td>稼働中</td>#');
    get(route('agent.clients.show', $other))->assertOk()
        ->assertDontSee(e(PROJECT_INPUT['title']), false)
        ->assertSee('案件はまだ登録されていません。');
})->with(PROJECT_SCREEN_ROLES);

test('状態の表記は、詳細とクライアントの詳細の一覧で、稼働前・稼働中・終了', function (ProjectStatus $state, string $label) {
    $project = Project::factory()->createOne(['title' => '状態を見る案件', 'status' => $state]);
    actingAs(projectEditor());

    get(route('agent.clients.projects.show', $project))->assertOk()->assertSeeInOrder(['状態', $label]);
    expect((string) get(route('agent.clients.show', $project->client_id))->assertOk()->getContent())
        ->toMatch('#状態を見る案件</a>\s*</td>\s*<td>'.$label.'</td>#');
})->with([
    '稼働前' => [ProjectStatus::BeforeStart, '稼働前'],
    '稼働中' => [ProjectStatus::Active, '稼働中'],
    '終了' => [ProjectStatus::Ended, '終了'],
]);

test('案件名と状態のほかは空でも登録でき、詳細に「未登録」と出る', function () {
    $client = Client::factory()->createOne();
    actingAs(projectEditor());

    post(route('agent.clients.projects.store', $client), [
        'title' => '最小の案件', 'description' => '', 'skills' => '', 'rate_min' => '', 'rate_max' => '',
        'location' => '', 'utilization_rate' => '', 'commercial_flow' => '', 'status' => 'before_start',
    ])->assertRedirect();

    $project = Project::query()->sole();
    expect(projectSaved($project))->toBe([
        'title' => '最小の案件', 'description' => null, 'skills' => null, 'rate_min' => null, 'rate_max' => null,
        'location' => null, 'utilization_rate' => null, 'commercial_flow' => null, 'status' => ProjectStatus::BeforeStart,
    ]);
    get(route('agent.clients.projects.show', $project))->assertOk()->assertSeeInOrder([
        '状態', '稼働前', '概要', '未登録', '必要スキル', '未登録', '単価レンジ（月額・税抜）', '未登録', '勤務地', '未登録', '稼働率', '未登録', '商流', '未登録',
    ]);
});

test('単価レンジの片方だけなら、その側だけを出す', function (?int $min, ?int $max, string $expected) {
    $project = Project::factory()->createOne(['rate_min' => $min, 'rate_max' => $max]);
    actingAs(projectEditor());

    get(route('agent.clients.projects.show', $project))->assertOk()->assertSeeInOrder(['単価レンジ（月額・税抜）', $expected]);
})->with([
    '下限だけ' => [500000, null, '500,000円〜'],
    '上限だけ' => [null, 700000, '〜700,000円'],
]);

test('編集の画面は今の値を出し、保存すると値が変わって詳細へ移る。クライアントは変わらない', function (UserRole $role) {
    $client = Client::factory()->createOne();
    $project = Project::factory()->for($client)->createOne([
        'title' => '元の案件名', 'description' => '元の概要', 'skills' => '元のスキル', 'rate_min' => 500000, 'rate_max' => 700000,
        'location' => '元の勤務地', 'utilization_rate' => 60, 'commercial_flow' => '元の商流', 'status' => ProjectStatus::BeforeStart,
    ]);
    $other = Project::factory()->createOne();
    $otherBefore = $other->only(PROJECT_COLUMNS);
    $anotherClient = Client::factory()->createOne();
    actingAs(projectEditor($role));

    get(route('agent.clients.projects.edit', $project))->assertOk()
        ->assertSee('value="元の案件名"', false)
        ->assertSee('>元の概要</textarea>', false)
        ->assertSee('>元のスキル</textarea>', false)
        ->assertSee('value="500000"', false)
        ->assertSee('value="700000"', false)
        ->assertSee('value="元の勤務地"', false)
        ->assertSee('value="60"', false)
        ->assertSee('value="元の商流"', false)
        ->assertSee('<option value="before_start" selected>稼働前</option>', false)
        ->assertDontSee('<option value="" selected', false);

    // 本文の client_id（別のクライアント）は使わない
    put(route('agent.clients.projects.update', $project), [...OpenedRows::field($project), ...PROJECT_INPUT, 'client_id' => $anotherClient->id])
        ->assertRedirect(route('agent.clients.projects.show', $project));

    $project->refresh();
    expect(projectSaved($project))->toBe(PROJECT_SAVED)
        ->and($project->client_id)->toBe($client->id)
        ->and($other->refresh()->only(PROJECT_COLUMNS))->toBe($otherBefore);
    get(route('agent.clients.projects.show', $project))->assertOk()->assertSee('変更を保存しました。');
})->with(PROJECT_SCREEN_ROLES);

test('登録の画面は、状態を選んでいない', function () {
    $client = Client::factory()->createOne();
    actingAs(projectEditor());

    get(route('agent.clients.projects.create', $client))->assertOk()
        ->assertSee('<option value="" selected>選んでください</option>', false)
        ->assertSee('<option value="before_start" >稼働前</option>', false);
});

// 誤りの入力（欄・値・誤りの文）
dataset('invalid project input', [
    '案件名が空' => ['title', '', '案件名を入力してください。'],
    '案件名が256文字' => ['title', str_repeat('あ', 256), '案件名は 255 文字以内で入力してください。'],
    '概要が16001文字' => ['description', str_repeat('あ', 16001), '概要は 16000 文字以内で入力してください。'],
    '必要スキルが16001文字' => ['skills', str_repeat('あ', 16001), '必要スキルは 16000 文字以内で入力してください。'],
    '勤務地が256文字' => ['location', str_repeat('あ', 256), '勤務地は 255 文字以内で入力してください。'],
    '単価レンジの下限が上限より大きい' => ['rate_min', '800001', '単価レンジの下限は、上限以下で入力してください。'],
    '単価レンジの下限が 4294967296' => ['rate_min', '4294967296', '単価レンジの下限は 4294967295 以下で入力してください。'],
    '単価レンジの上限が 4294967296' => ['rate_max', '4294967296', '単価レンジの上限は 4294967295 以下で入力してください。'],
    '単価レンジの下限が負' => ['rate_min', '-1', '単価レンジの下限は 0 以上で入力してください。'],
    '単価レンジの下限が数でない' => ['rate_min', 'abc', '単価レンジの下限は整数で入力してください。'],
    '単価レンジの上限が小数' => ['rate_max', '800000.5', '単価レンジの上限は整数で入力してください。'],
    '稼働率が0' => ['utilization_rate', '0', '稼働率は 1 以上で入力してください。'],
    '稼働率が256' => ['utilization_rate', '256', '稼働率は 255 以下で入力してください。'],
    '稼働率が数でない' => ['utilization_rate', '八十', '稼働率は整数で入力してください。'],
    '状態が3つ以外' => ['status', 'recruiting', '状態は選択肢から選んでください。'],
    '状態が空' => ['status', '', '状態を選んでください。'],
]);

test('誤りの入力で登録すると、誤りの文が出て、行は増えない', function (string $field, mixed $value, string $message) {
    $client = Client::factory()->createOne();
    actingAs(projectEditor());

    $response = from(route('agent.clients.projects.create', $client))->followingRedirects()
        ->post(route('agent.clients.projects.store', $client), [...PROJECT_INPUT, $field => $value]);

    $response->assertOk()->assertSee($message);
    expect((string) $response->getContent())->toContain('aria-invalid="true" aria-describedby="error-'.$field.'"')
        ->and(Project::query()->count())->toBe(0);
})->with('invalid project input');

test('誤りの入力で編集すると、誤りの文が出て、値は変わらない', function (string $field, mixed $value, string $message) {
    $project = Project::factory()->createOne();
    $before = projectRows();
    actingAs(projectEditor());

    $response = from(route('agent.clients.projects.edit', $project))->followingRedirects()
        ->put(route('agent.clients.projects.update', $project), [...OpenedRows::field($project), ...PROJECT_INPUT, $field => $value]);

    $response->assertOk()->assertSee($message);
    expect((string) $response->getContent())->toContain('aria-invalid="true" aria-describedby="error-'.$field.'"')
        ->and(projectRows())->toBe($before);
})->with('invalid project input');

test('単価レンジの下限が上限より大きいと、下限と上限の両方の欄に誤りの印と文が付く', function () {
    $client = Client::factory()->createOne();
    actingAs(projectEditor());

    $html = (string) from(route('agent.clients.projects.create', $client))->followingRedirects()
        ->post(route('agent.clients.projects.store', $client), [...PROJECT_INPUT, 'rate_min' => '800001', 'rate_max' => '800000'])
        ->assertOk()->getContent();

    foreach (['rate_min', 'rate_max'] as $field) {
        expect($html)->toContain('aria-invalid="true" aria-describedby="error-'.$field.'"')
            ->and($html)->toContain('<p id="error-'.$field.'" role="alert" class="alert alert-error">'.ProjectRequest::RATE_RANGE_MESSAGE.'</p>');
    }
    expect(Project::query()->count())->toBe(0);
});

// 本文から省いた欄（任意の欄も、キーが無ければ誤り。省いた列が今の値のまま残るのを防ぐ）
dataset('omitted project field', [
    '概要' => ['description', '概要の欄がありません。'],
    '必要スキル' => ['skills', '必要スキルの欄がありません。'],
    '単価レンジの下限' => ['rate_min', '単価レンジの下限の欄がありません。'],
    '単価レンジの上限' => ['rate_max', '単価レンジの上限の欄がありません。'],
    '勤務地' => ['location', '勤務地の欄がありません。'],
    '稼働率' => ['utilization_rate', '稼働率の欄がありません。'],
    '商流' => ['commercial_flow', '商流の欄がありません。'],
]);

test('任意の欄のキーを本文から省くと、登録でも編集でも誤りの文が出て、行は増えず変わらない', function (string $field, string $message) {
    $client = Client::factory()->createOne();
    $project = Project::factory()->createOne();
    $before = projectRows();
    $input = PROJECT_INPUT;
    unset($input[$field]);
    actingAs(projectEditor());

    from(route('agent.clients.projects.create', $client))->followingRedirects()
        ->post(route('agent.clients.projects.store', $client), $input)
        ->assertOk()->assertSee($message);
    from(route('agent.clients.projects.edit', $project))->followingRedirects()
        ->put(route('agent.clients.projects.update', $project), [...$input, ...OpenedRows::field($project)])
        ->assertOk()->assertSee($message);

    expect(projectRows())->toBe($before);
})->with('omitted project field');

test('単価レンジの片方を省いた編集で、保存済みの片方と逆転する値を送っても、保存されない', function (string $omitted, array $sent) {
    /** @var array<string, string> $sent */
    $project = Project::factory()->createOne(['rate_min' => 500000, 'rate_max' => 700000]);
    $before = projectRows();
    actingAs(projectEditor());

    put(route('agent.clients.projects.update', $project), [
        ...OpenedRows::field($project),
        'title' => '変えた案件名', 'description' => null, 'skills' => null, 'location' => null, 'utilization_rate' => null, 'commercial_flow' => null,
        'status' => 'active', ...$sent,
    ])->assertSessionHasErrors($omitted);

    expect(projectRows())->toBe($before);
})->with([
    '上限を省いて下限 900000' => ['rate_max', ['rate_min' => '900000']],
    '下限を省いて上限 400000' => ['rate_min', ['rate_max' => '400000']],
]);

test('単価レンジの下限と上限の比べは、片方に誤りがあれば出さず、その欄の誤りの文だけを出す', function () {
    $client = Client::factory()->createOne();
    actingAs(projectEditor());

    from(route('agent.clients.projects.create', $client))->followingRedirects()
        ->post(route('agent.clients.projects.store', $client), [...PROJECT_INPUT, 'rate_min' => '900000', 'rate_max' => 'abc'])
        ->assertOk()
        ->assertSee('単価レンジの上限は整数で入力してください。')
        ->assertDontSee(ProjectRequest::RATE_RANGE_MESSAGE);
    expect(Project::query()->count())->toBe(0);
});

test('誤りの後の登録の画面は、直前の入力を出し、選んだ状態を選んだまま', function () {
    $client = Client::factory()->createOne();
    actingAs(projectEditor());

    from(route('agent.clients.projects.create', $client))->followingRedirects()
        ->post(route('agent.clients.projects.store', $client), [...PROJECT_INPUT, 'title' => '', 'status' => 'ended'])
        ->assertOk()
        ->assertSee('value="600000"', false)
        ->assertSee('<option value="ended" selected>終了</option>', false)
        ->assertDontSee('<option value="" selected', false);
});

// 保存できる値（project-contract-lifecycle.md「3」の境界と、列の上限）
dataset('valid project boundary', [
    '稼働率1' => [['utilization_rate' => '1'], ['utilization_rate' => 1]],
    '稼働率101（100 を超えてよい）' => [['utilization_rate' => '101'], ['utilization_rate' => 101]],
    '稼働率255（列の上限）' => [['utilization_rate' => '255'], ['utilization_rate' => 255]],
    '下限と上限が同じ単価レンジ' => [['rate_min' => '700000', 'rate_max' => '700000'], ['rate_min' => 700000, 'rate_max' => 700000]],
    '単価レンジ 4294967295' => [['rate_min' => '4294967295', 'rate_max' => '4294967295'], ['rate_min' => 4294967295, 'rate_max' => 4294967295]],
    '単価レンジの下限0' => [['rate_min' => '0'], ['rate_min' => 0]],
    '単価レンジの上限だけ（下限より小さい値でも比べない）' => [['rate_min' => '', 'rate_max' => '1'], ['rate_min' => null, 'rate_max' => 1]],
    '単価レンジの下限だけ' => [['rate_min' => '4294967295', 'rate_max' => ''], ['rate_min' => 4294967295, 'rate_max' => null]],
    '上限ちょうどの長さ' => [
        ['title' => str_repeat('あ', 255), 'location' => str_repeat('😀', 255), 'description' => str_repeat('😀', 16000), 'skills' => str_repeat('😀', 16000)],
        ['title' => str_repeat('あ', 255), 'location' => str_repeat('😀', 255), 'description' => str_repeat('😀', 16000), 'skills' => str_repeat('😀', 16000)],
    ],
]);

test('境界の値は、登録でも編集でも保存できる', function (array $input, array $saved) {
    /** @var array<string, string> $input */
    /** @var array<string, mixed> $saved */
    $client = Client::factory()->createOne();
    actingAs(projectEditor());

    post(route('agent.clients.projects.store', $client), [...PROJECT_INPUT, ...$input])->assertSessionHasNoErrors()->assertRedirect();
    $created = Project::query()->sole();
    expect($created->only(array_keys($saved)))->toBe($saved);

    $project = Project::factory()->createOne();
    put(route('agent.clients.projects.update', $project), [...OpenedRows::field($project), ...PROJECT_INPUT, ...$input])->assertSessionHasNoErrors()->assertRedirect();
    expect($project->refresh()->only(array_keys($saved)))->toBe($saved);
})->with('valid project boundary');

test('すべての状態を、登録でも編集でも選べる', function (ProjectStatus $state) {
    $client = Client::factory()->createOne();
    actingAs(projectEditor());

    post(route('agent.clients.projects.store', $client), [...PROJECT_INPUT, 'status' => $state->value])->assertSessionHasNoErrors();
    expect(Project::query()->sole()->status)->toBe($state);

    $project = Project::factory()->createOne(['status' => ProjectStatus::BeforeStart]);
    put(route('agent.clients.projects.update', $project), [...OpenedRows::field($project), ...PROJECT_INPUT, 'status' => $state->value])->assertSessionHasNoErrors();
    expect($project->refresh()->status)->toBe($state);
})->with(ProjectStatus::cases());

/**
 * 画面の中の、action が $action のフォーム（ただ1つ）の、隠し入力の名前と値。レイアウトのログアウトのフォームは数えない
 *
 * @param  TestResponse<Response>  $response
 * @return array<string, string>
 */
function projectFormHiddenInputs(TestResponse $response, string $action): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $forms = $xpath->query('//form[@method="POST"][@action="'.$action.'"]');
    expect($forms === false ? 0 : $forms->length)->toBe(1);

    $inputs = [];
    foreach ($xpath->query('//form[@action="'.$action.'"]//input[@type="hidden"]') ?: [] as $input) {
        if ($input instanceof DOMElement) {
            $inputs[$input->getAttribute('name')] = $input->getAttribute('value');
        }
    }

    return $inputs;
}

test('登録の画面は、CSRF のトークンを付けて、そのクライアントの登録のルートへ POST で送るフォームを出す', function () {
    $client = Client::factory()->createOne();
    actingAs(projectEditor());

    $inputs = projectFormHiddenInputs(get(route('agent.clients.projects.create', $client))->assertOk(), route('agent.clients.projects.store', $client));

    // client_id を隠し入力で送らない（ルートで決まる）
    expect($inputs)->toBe(['_token' => session()->token()]);
});

test('編集の画面は、CSRF のトークンと PUT の指定を付けて、その案件の編集のルートへ送るフォームを出す', function () {
    $project = Project::factory()->createOne();
    actingAs(projectEditor());

    $inputs = projectFormHiddenInputs(get(route('agent.clients.projects.edit', $project))->assertOk(), route('agent.clients.projects.update', $project));

    expect($inputs)->toBe(['_token' => session()->token(), '_method' => 'PUT', ...OpenedRows::field($project)]);
});

test('登録と編集で、本文の id・日時は使わない', function () {
    $client = Client::factory()->createOne();
    $other = Project::factory()->createOne(['title' => '別の案件']);
    actingAs(projectEditor());

    post(route('agent.clients.projects.store', $client), [...PROJECT_INPUT, 'id' => $other->id, 'created_at' => '2000-01-01 00:00:00'])->assertRedirect();

    $created = Project::query()->whereKeyNot($other->id)->sole();
    expect($created->created_at?->year)->not->toBe(2000)
        ->and($other->refresh()->title)->toBe('別の案件');

    put(route('agent.clients.projects.update', $created), [...OpenedRows::field($created), ...PROJECT_INPUT, 'id' => $other->id])->assertRedirect(route('agent.clients.projects.show', $created));
    expect($other->refresh()->title)->toBe('別の案件');
});

test('ProjectRequest を、案件かクライアントの一方だけを結び付けるルートの外で使うと、登録の判定に落とさず例外にする', function (string $uri) {
    Route::put($uri, fn (ProjectRequest $request): string => 'ok')->middleware(['web', 'auth']);
    actingAs(projectEditor());
    $project = Project::factory()->createOne();

    $response = put(str_replace(['{project}', '{client}'], [(string) $project->id, (string) $project->client_id], $uri), PROJECT_INPUT);

    $response->assertInternalServerError();
    expect($response->exception)->toBeInstanceOf(LogicException::class)
        ->and($response->exception?->getMessage())->toBe('ProjectRequest を、案件かクライアントの一方だけを結び付けるルートの外で使っている');
})->with([
    '{project} が文字列のまま' => ['/project-request-probe/{project}'],
    '{client} が文字列のまま' => ['/project-request-probe-client/{client}'],
    'どちらも無い' => ['/project-request-probe-none'],
]);
