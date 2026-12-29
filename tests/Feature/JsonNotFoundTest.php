<?php

use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\Models\WorkReportFile;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\PageHeading;
use Tests\Support\RouteAccess;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\json;

// JSON の 404 から、その番号のものがあるかと、モデルのクラス名が分からないこと（access-control-and-roles.md「6.4」。直す場所は bootstrap/app.php）。
// ルートの表（RouteAccess）の、番号を受けるルートをすべて回す。画面（HTML）の 404 は ErrorScreenTest

uses(RefreshDatabase::class);

beforeEach(fn () => config(['app.debug' => false]));

/** 無い番号と、無い uuid */
const JSON_NOT_FOUND_MISSING = ['invitation' => '00000000-0000-4000-8000-000000000000', 'month' => '2027-01', '' => '999999'];

/** 1つに決めた本文 */
const JSON_NOT_FOUND_BODY = "{\n    \"message\": \"Not Found\"\n}";

/** 無い番号を、404 でなく理由を付けて一覧へ送るルート（ExecPlan 023 U2）。どの招待も、開けるロールの人は開いてよい */
const JSON_NOT_FOUND_REDIRECTS = [
    'GET|HEAD /agent/engineers/invitations/{invitation}/reissue',
    'POST /agent/engineers/invitations/{invitation}/reissue',
    'DELETE /agent/engineers/invitations/{invitation}',
];

/**
 * 番号を受けるルート（キーは RouteAccess の表のもの）。ロールの制限のあるものだけ。ほかで { を含むのは、登録リンク（guest。どの値も同じ HTML の画面。
 * UnusableInvitationException）と、Livewire のファイル（公開。DB を見ない）
 *
 * @return array<string, RouteAccess>
 */
function numberedRoutes(): array
{
    return array_filter(RouteAccess::table(), fn (RouteAccess $access, string $key): bool => str_contains($key, '{') && $access->roles !== [], ARRAY_FILTER_USE_BOTH);
}

/**
 * JSON を求めて送る。{…} に $values を入れる。$values を渡さなければ、どれにも無い番号を入れる。
 * 渡したのに足りない名前があれば失敗にする（黙って無い番号を入れると、無い番号どうしを比べて必ず一致する）
 *
 * @param  array<string, int|string>  $values
 * @return TestResponse<Response>
 */
function askJson(User $user, string $key, array $values = []): TestResponse
{
    [$methods, $uri] = explode(' ', $key, 2);
    preg_match_all('/\{(\w+)\}/', $uri, $names);
    $lacking = array_diff($names[1], ['month'], array_keys($values));
    if ($values !== [] && $lacking !== []) {
        throw new LogicException("{$key}: numberedData() に ".implode('・', $lacking).' の番号が無い');
    }
    $uri = (string) preg_replace_callback('/\{(\w+)\}/', fn (array $match): string => (string) ($values[$match[1]] ?? JSON_NOT_FOUND_MISSING[$match[1]] ?? JSON_NOT_FOUND_MISSING['']), $uri);

    // 前の要求で読んだ関連を持ち越さない
    actingAs($user->fresh() ?? $user);

    return json(explode('|', $methods)[0], $uri);
}

/**
 * 状態・本文・ヘッダー（Date と Set-Cookie を除く）
 *
 * @param  TestResponse<Response>  $response
 * @return array{int, string|false, array<string, mixed>}
 */
function answered(TestResponse $response): array
{
    $headers = $response->headers->all();
    unset($headers['date'], $headers['set-cookie']);
    ksort($headers);

    return [$response->getStatusCode(), $response->getContent(), $headers];
}

/**
 * 回すときの登場人物と、番号のあるもの。
 * hidden は、そのロールの人が開いてよくない番号の組（ルートの { } の名前 => 番号）。visible は、エージェントとオーナーが開いてよい番号
 *
 * @return array{users: array<string, User>, hidden: array<string, list<array<string, int|string>>>, visible: array<string, int|string>}
 */
function numberedData(): array
{
    $me = User::factory()->engineer()->createOne();
    $mine = Engineer::query()->whereBelongsTo($me)->sole();
    $contact = ClientContact::factory()->for(User::factory()->clientContact())->createOne();
    $users = [
        UserRole::Engineer->value => $me,
        UserRole::ClientContact->value => $contact->user()->sole(),
        UserRole::Agent->value => User::factory()->agent()->createOne(),
        UserRole::Owner->value => User::factory()->owner()->createOne(),
    ];

    // 他人の契約（クライアント担当者から見ると、他社のもの）と、自分の名前の入った agent_client の契約
    $belongings = function (Contract $contract): array {
        $file = WorkReportFile::factory()->createOne();
        $report = WorkReport::factory()->for($contract)->createOne(['work_report_file_id' => $file->id]);
        WorkReportEvent::factory()->for($report)->createOne(['work_report_file_id' => $file->id]);

        return [
            'contract' => $contract->id,
            'workRecord' => WorkRecord::factory()->for($contract)->createOne()->id,
            'workReport' => $report->id,
            'file' => $file->id,
        ];
    };
    $others = $belongings(Contract::factory()->createOne());
    $agentClient = $belongings(Contract::factory()->for($mine)->createOne(['contract_party_type' => ContractPartyType::AgentClient]));

    return [
        'users' => $users,
        'hidden' => [
            UserRole::Engineer->value => [$others, $agentClient],
            UserRole::ClientContact->value => [$others],
            // エージェントに見せないのは、agent_client の契約の稼働報告と、別の契約の報告のファイル
            UserRole::Agent->value => [$agentClient, ['contract' => $others['contract'], 'file' => $agentClient['file']]],
            UserRole::Owner->value => [$agentClient, ['contract' => $others['contract'], 'file' => $agentClient['file']]],
        ],
        'visible' => [
            ...$others,
            'client' => Client::factory()->createOne()->id,
            'project' => Project::factory()->createOne()->id,
            'engineer' => Engineer::factory()->createOne()->id,
            'engineerLead' => EngineerLead::factory()->createOne()->id,
            'invitation' => Invitation::factory()->createOne()->uuid,
        ],
    ];
}

/**
 * エージェントとオーナーに見せない番号のあるルートか（ほかのエージェント用のルートは、どの番号も開いてよい）
 */
function hidesFromAgency(string $key): bool
{
    return str_contains($key, '/work-reports/');
}

test('番号を受けるどのルートでも、無い番号と、開いてよくない番号の JSON の 404 は、状態・本文・ヘッダーが同じ', function () {
    $data = numberedData();
    $differences = [];
    $compared = [];

    foreach (numberedRoutes() as $key => $access) {
        foreach ($access->roles as $role) {
            $user = $data['users'][$role->value];
            $response = askJson($user, $key);
            if (in_array($key, JSON_NOT_FOUND_REDIRECTS, true)) {
                $response->assertRedirect(route('agent.engineers.index'));

                continue;
            }
            $missing = answered($response);
            if ([$missing[0], $missing[1]] !== [404, JSON_NOT_FOUND_BODY]) {
                $differences[] = "{$role->value} {$key} 無い番号: {$missing[0]} {$missing[1]}";
            }
            if (str_contains($key, ' /agent/') && ! hidesFromAgency($key)) {
                continue;
            }
            foreach ($data['hidden'][$role->value] as $values) {
                // ファイルだけが違う組は、ファイルを受けるルートだけに使う
                if (count($values) === 2 && ! str_contains($key, '{file}')) {
                    continue;
                }
                $hidden = answered(askJson($user, $key, $values));
                $compared[$key] = true;
                if ($hidden !== $missing) {
                    $differences[] = "{$role->value} {$key} 開いてよくない番号: {$hidden[0]} {$hidden[1]} / 無い番号: {$missing[0]} {$missing[1]}";
                }
            }
        }
    }

    // 開いてよくない番号のありうるルートを、1つも飛ばさずに比べた
    $comparable = array_values(array_filter(array_keys(numberedRoutes()), fn (string $key): bool => ! str_contains($key, ' /agent/') || hidesFromAgency($key)));
    expect($differences)->toBe([])
        ->and($comparable)->not->toBeEmpty()
        ->and(array_keys($compared))->toBe($comparable);
});

test('番号を受けるエージェント用のほかのルートは、どの番号も開いてよいので、ある番号は 404 にならない（404 なら、上のテストの開いてよくない番号に足す）', function () {
    $data = numberedData();
    $notFound = [];

    foreach (numberedRoutes() as $key => $access) {
        foreach ($access->roles as $role) {
            if (! str_contains($key, ' /agent/') || hidesFromAgency($key)) {
                continue;
            }
            // 送信で消えたり変わったりしたものを、次のルートへ持ち越さない
            DB::beginTransaction();
            if (askJson($data['users'][$role->value], $key, $data['visible'])->getStatusCode() === 404) {
                $notFound[] = "{$role->value} {$key}";
            }
            DB::rollBack();
        }
    }

    expect($notFound)->toBe([]);
});

test('ロールの範囲外の人には、番号を受けるどのルートも、ある番号でも無い番号でも、同じ 403 を JSON で返す', function () {
    $data = numberedData();
    $differences = [];

    foreach (numberedRoutes() as $key => $access) {
        foreach (UserRole::cases() as $role) {
            if ($access->allows($role)) {
                continue;
            }
            $existing = answered(askJson($data['users'][$role->value], $key, $data['visible']));
            $missing = answered(askJson($data['users'][$role->value], $key));
            if ($existing[0] !== 403 || $existing !== $missing) {
                $differences[] = "{$role->value} {$key}: {$existing[0]} {$existing[1]} / {$missing[0]} {$missing[1]}";
            }
        }
    }

    expect($differences)->toBe([]);
});

test('無い URL も、文を付けた 404 も、JSON では同じ本文になり、例外のヘッダーは残る', function () {
    Route::get('/extra', fn () => throw new NotFoundHttpException('内部の文', headers: ['X-Extra' => 'kept']));

    Route::get('/hidden', fn () => AccessResponse::denyAsNotFound('ほかの会社のもの')->authorize());

    json('GET', '/hidden')->assertNotFound()->assertContent(JSON_NOT_FOUND_BODY);
    json('GET', '/no-such-page')->assertNotFound()->assertContent(JSON_NOT_FOUND_BODY);
    json('GET', '/extra')->assertNotFound()->assertContent(JSON_NOT_FOUND_BODY)->assertHeader('X-Extra', 'kept');
});

test('404 のほかの JSON のエラーは、文を変えない', function (int $status) {
    Route::get('/extra', fn () => abort($status, '見せてよい文', ['Retry-After' => '60']));

    json('GET', '/extra')->assertStatus($status)->assertExactJson(['message' => '見せてよい文'])->assertHeader('Retry-After', '60');
})->with([403, 419, 422, 429, 503]);

test('JSON を求めない要求は、Livewire の通信でも、画面の 404 のまま', function (array $headers) {
    /** @var array<string, string> $headers */
    $response = get('/no-such-page', $headers)->assertNotFound()->assertHeader('Content-Type', 'text/html; charset=utf-8');

    PageHeading::assertOne((string) $response->getContent(), 'ページが見つかりません');
})->with([
    '画面' => [[]],
    'Livewire' => [['X-Livewire' => '1', 'Accept' => '*/*', 'Content-Type' => 'application/json']],
]);

test('APP_DEBUG が有効なら、開発のための例外の名前と文を JSON に出す', function () {
    config(['app.debug' => true]);
    $id = JSON_NOT_FOUND_MISSING[''];

    askJson(User::factory()->agent()->createOne(), 'GET|HEAD /agent/clients/{client}')->assertNotFound()
        ->assertJsonPath('exception', NotFoundHttpException::class)
        ->assertJsonPath('message', 'No query results for model ['.Client::class."] {$id}");
});
