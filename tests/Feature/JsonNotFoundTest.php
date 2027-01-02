<?php

use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\InterviewNote;
use App\Models\InterviewSupplement;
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
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\EngineerLeadFiles;
use Tests\Support\PageHeading;
use Tests\Support\RouteAccess;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\json;

// JSON の 404 から、その番号のものがあるかと、モデルのクラス名が分からないこと（access-control-and-roles.md「6.4」。直す場所は bootstrap/app.php）。
// ルートの表（RouteAccess）の、番号を受けるルートをすべて回す。画面（HTML）の 404 は ErrorScreenTest

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['app.debug' => false]);
    Storage::fake(EngineerLeadFile::DISK);
});

/** 無い番号と、無い uuid */
const JSON_NOT_FOUND_MISSING = ['invitation' => '00000000-0000-4000-8000-000000000000', 'month' => '2027-01', '' => '999999'];

/** 1つに決めた本文 */
const JSON_NOT_FOUND_BODY = "{\n    \"message\": \"Not Found\"\n}";

/**
 * もう無い招待を、404 でなく理由を付けて送る先（ExecPlan 023 U2、024 U2、030 U2）。招待の uuid を受けるルートを全部並べる。
 * 担当者の招待のルートは、担当者がいるときの行き先（いなければ 404）
 */
const JSON_NOT_FOUND_REDIRECTS = [
    'GET|HEAD /agent/client-contacts/{clientContact}/invitations/{invitation}/reissue' => 'agent.clients.show',
    'POST /agent/client-contacts/{clientContact}/invitations/{invitation}/reissue' => 'agent.clients.show',
    'DELETE /agent/client-contacts/{clientContact}/invitations/{invitation}' => 'agent.clients.show',
    'GET|HEAD /agent/engineers/invitations/{invitation}/reissue' => 'agent.engineers.index',
    'POST /agent/engineers/invitations/{invitation}/reissue' => 'agent.engineers.index',
    'DELETE /agent/engineers/invitations/{invitation}' => 'agent.engineers.index',
    'GET|HEAD /owner/agents/invitations/{invitation}/reissue' => 'owner.agents.index',
    'POST /owner/agents/invitations/{invitation}/reissue' => 'owner.agents.index',
    'DELETE /owner/agents/invitations/{invitation}' => 'owner.agents.index',
];

/**
 * 番号を受けるルート（キーは RouteAccess の表のもの）。ロールの制限のあるものだけ。ほかで { を含むのは、登録リンク（guest。どの値も同じ HTML の画面。
 * UnusableInvitationException）・面談の補足を書くリンク（同じ形。UnusableInterviewSupplementLinkException）・再設定リンク（guest。どの値でも同じ 200 の画面。PasswordResetTest）と、Livewire のファイル（公開。DB を見ない）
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
 * （招待はエンジニアのもの。担当者のルートへは visibleTo() が担当者の招待を、オーナーだけのルートへはエージェントの招待を入れる）。wrongInvitations は、その担当者のルートに合わない招待
 *
 * @return array{users: array<string, User>, hidden: array<string, list<array<string, int|string>>>, visible: array<string, int|string>, contactInvitation: string, agentInvitation: string, wrongInvitations: array<string, string>}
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
            // ほかの人の、面談の補足
            'interviewSupplement' => InterviewSupplement::factory()->createOne()->id,
        ];
    };
    $others = $belongings(Contract::factory()->createOne());
    $agentClient = $belongings(Contract::factory()->for($mine)->createOne(['contract_party_type' => ContractPartyType::AgentClient]));

    $invited = ClientContact::factory()->createOne();
    $contactInvitation = fn (ClientContact $contact): string => Invitation::factory()->forContact($contact)->createOne()->uuid;
    $engineerInvitation = Invitation::factory()->createOne()->uuid;
    $agentInvitation = Invitation::factory()->forAgent()->createOne()->uuid;
    // 面談メモの本文は、書いた人とオーナーが消せる
    $lead = EngineerLead::factory()->createOne();
    $note = InterviewNote::factory()->for($lead)->for($users[UserRole::Agent->value], 'author')->createOne();
    // ファイルの無い見込みの取り出しは 404 になるので、添えておく（次のテストで見る）
    EngineerLeadFiles::attach($lead);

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
            'engineerLead' => $lead->id,
            'interviewNote' => $note->id,
            // リンクから届いた文の本文は、エージェントとオーナーが消せる
            'interviewSupplement' => InterviewSupplement::factory()->for($lead)->fromLink()->createOne()->id,
            'agent' => User::factory()->agent()->createOne()->id,
            'user' => User::factory()->agent()->createOne()->id,
            'clientContact' => $invited->id,
            'invitation' => $engineerInvitation,
            // 書き出しの種類。番号でなく語だが、ある種類と無い種類で、同じ 403・404 になることを見る
            'type' => 'contracts',
        ],
        'contactInvitation' => $contactInvitation($invited),
        'agentInvitation' => $agentInvitation,
        'wrongInvitations' => [
            '同じ会社の別の担当者' => $contactInvitation(ClientContact::factory()->createOne(['client_id' => $invited->client_id])),
            '別の会社の担当者' => $contactInvitation(ClientContact::factory()->createOne()),
            'エンジニア' => $engineerInvitation,
            'エージェント' => $agentInvitation,
        ],
    ];
}

/**
 * このルートで、エージェントとオーナーが開いてよい番号
 *
 * @param  array{visible: array<string, int|string>, contactInvitation: string, agentInvitation: string, ...}  $data
 * @return array<string, int|string>
 */
function visibleTo(string $key, array $data): array
{
    return match (true) {
        str_contains($key, '{clientContact}') => [...$data['visible'], 'invitation' => $data['contactInvitation']],
        str_contains($key, ' /owner/') => [...$data['visible'], 'invitation' => $data['agentInvitation']],
        default => $data['visible'],
    };
}

/**
 * エージェントとオーナーのルートか（オーナーだけのルートを含む）
 */
function isForAgency(string $key): bool
{
    return preg_match('# /(agent|owner)/#', $key) === 1;
}

/**
 * エージェントとオーナーに見せない番号のあるルートか（ほかのエージェント用のルートは、どの番号も開いてよい。招待の取り違えは、別のテストで見る）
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
            // 無い招待を一覧へ送るルートは、次のテストで見る
            if (isset(JSON_NOT_FOUND_REDIRECTS[$key]) && ! str_contains($key, '{clientContact}')) {
                continue;
            }
            $missing = answered(askJson($user, $key));
            if ([$missing[0], $missing[1]] !== [404, JSON_NOT_FOUND_BODY]) {
                $differences[] = "{$role->value} {$key} 無い番号: {$missing[0]} {$missing[1]}";
            }
            if (isForAgency($key) && ! hidesFromAgency($key)) {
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
    $comparable = array_values(array_filter(array_keys(numberedRoutes()), fn (string $key): bool => ! isForAgency($key) || hidesFromAgency($key)));
    expect($differences)->toBe([])
        ->and($comparable)->not->toBeEmpty()
        ->and(array_keys($compared))->toBe($comparable);
});

test('もう無い招待は、JSON を求めても、ルートごとの一覧か詳細へ送る', function () {
    $data = numberedData();
    $clientId = ClientContact::query()->findOrFail($data['visible']['clientContact'])->client_id;
    $withInvitation = array_values(array_filter(array_keys(numberedRoutes()), fn (string $key): bool => str_contains($key, '{invitation}')));
    expect(array_keys(JSON_NOT_FOUND_REDIRECTS))->toEqualCanonicalizing($withInvitation);

    foreach (JSON_NOT_FOUND_REDIRECTS as $key => $route) {
        foreach (numberedRoutes()[$key]->roles as $role) {
            askJson($data['users'][$role->value], $key, [...$data['visible'], 'invitation' => JSON_NOT_FOUND_MISSING['invitation']])
                ->assertRedirect(route($route, $route === 'agent.clients.show' ? $clientId : []));
        }
    }
});

test('別の担当者の招待・別の種類の招待を渡した再発行と取り消しは、無い番号と同じ JSON の 404 で、招待は変わらない', function () {
    $data = numberedData();
    $before = DB::table('invitations')->orderBy('id')->get()->toJson();
    $differences = [];
    $keys = array_filter(array_keys(JSON_NOT_FOUND_REDIRECTS), fn (string $key): bool => ! str_starts_with($key, 'GET|HEAD '));

    foreach ($keys as $key) {
        $wrong = match (true) {
            str_contains($key, '{clientContact}') => $data['wrongInvitations'],
            str_contains($key, ' /owner/') => ['担当者' => $data['contactInvitation'], 'エンジニア' => $data['visible']['invitation']],
            default => ['担当者' => $data['contactInvitation'], 'エージェント' => $data['agentInvitation']],
        };
        foreach (numberedRoutes()[$key]->roles as $role) {
            $user = $data['users'][$role->value];
            // エンジニアとエージェントの招待のルートは、無い番号が 404 にならないので、ほかのルートの 404 と比べる
            $missing = answered(askJson($user, str_contains($key, '{clientContact}') ? $key : 'GET|HEAD /agent/clients/{client}'));
            foreach ($wrong as $whose => $uuid) {
                $answered = answered(askJson($user, $key, [...$data['visible'], 'invitation' => $uuid]));
                if ($answered !== $missing || $answered[0] !== 404) {
                    $differences[] = "{$role->value} {$key} {$whose}の招待: {$answered[0]} {$answered[1]} / 無い番号: {$missing[0]} {$missing[1]}";
                }
            }
        }
    }

    expect($differences)->toBe([])
        ->and($keys)->toHaveCount(6)
        ->and(DB::table('invitations')->orderBy('id')->get()->toJson())->toBe($before);
});

test('別の見込みエンジニアの面談メモは、無い番号と同じ JSON の 404 で、消えない', function () {
    $data = numberedData();
    $others = InterviewNote::factory()->for($data['users'][UserRole::Agent->value], 'author')->createOne();
    $keys = array_values(array_filter(array_keys(numberedRoutes()), fn (string $key): bool => str_contains($key, '{interviewNote}')));
    $differences = [];

    foreach ($keys as $key) {
        foreach ([UserRole::Agent, UserRole::Owner] as $role) {
            $user = $data['users'][$role->value];
            $missing = answered(askJson($user, $key));
            $answered = answered(askJson($user, $key, [...$data['visible'], 'interviewNote' => $others->id]));
            if ($answered !== $missing || $answered[0] !== 404) {
                $differences[] = "{$role->value} {$key}: {$answered[0]} {$answered[1]} / 無い番号: {$missing[0]} {$missing[1]}";
            }
        }
    }

    expect($differences)->toBe([])
        ->and($keys)->toHaveCount(2)
        ->and($others->refresh()->isErased())->toBeFalse();
});

test('ファイルの無い見込みエンジニアの取り出しは、無い番号と同じ JSON の 404', function (UserRole $role) {
    $key = 'GET|HEAD /agent/engineer-leads/{engineerLead}/file';
    $user = numberedData()['users'][$role->value];
    $missing = answered(askJson($user, $key));

    expect($missing[0])->toBe(404)
        ->and(answered(askJson($user, $key, ['engineerLead' => EngineerLead::factory()->createOne()->id])))->toBe($missing);
})->with([[UserRole::Agent], [UserRole::Owner]]);

test('エージェントでない人の id を渡した、無効にする・有効に戻す操作は、無い番号と同じ JSON の 404 で、誰も変わらない', function () {
    $data = numberedData();
    $before = DB::table('users')->orderBy('id')->get()->toJson();
    $keys = array_values(array_filter(array_keys(numberedRoutes()), fn (string $key): bool => str_contains($key, '{agent}')));
    $differences = [];

    foreach ($keys as $key) {
        $missing = answered(askJson($data['users'][UserRole::Owner->value], $key));
        foreach ([UserRole::Owner, UserRole::Engineer, UserRole::ClientContact] as $role) {
            $answered = answered(askJson($data['users'][UserRole::Owner->value], $key, ['agent' => $data['users'][$role->value]->id]));
            if ($answered !== $missing || $answered[0] !== 404) {
                $differences[] = "{$key} {$role->value}: {$answered[0]} {$answered[1]} / 無い番号: {$missing[0]} {$missing[1]}";
            }
        }
    }

    expect($differences)->toBe([])
        ->and($keys)->toHaveCount(2)
        ->and(DB::table('users')->orderBy('id')->get()->toJson())->toBe($before);
});

test('番号を受けるエージェント用のほかのルートは、どの番号も開いてよいので、ある番号は 404 にならない（404 なら、上のテストの開いてよくない番号に足す）', function () {
    $data = numberedData();
    $notFound = [];

    foreach (numberedRoutes() as $key => $access) {
        foreach ($access->roles as $role) {
            if (! isForAgency($key) || hidesFromAgency($key)) {
                continue;
            }
            // 送信で消えたり変わったりしたものを、次のルートへ持ち越さない
            DB::beginTransaction();
            if (askJson($data['users'][$role->value], $key, visibleTo($key, $data))->getStatusCode() === 404) {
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
            $existing = answered(askJson($data['users'][$role->value], $key, visibleTo($key, $data)));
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
