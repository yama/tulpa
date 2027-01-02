<?php

use App\Actions\InvitationRules;
use App\Actions\InviteAgent;
use App\Actions\InviteClientContact;
use App\Actions\InviteEngineer;
use App\Actions\RegisterInvitedAgent;
use App\Actions\RegisterInvitedClientContact;
use App\Actions\RegisterInvitedEngineer;
use App\Enums\InvitationType;
use App\Enums\UserRole;
use App\Exceptions\LinkNotIssuableException;
use App\Http\Controllers\Owner\AgentInvitationController;
use App\Http\Middleware\EnsureContactIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use App\Policies\InvitationPolicy;
use App\Services\LinkIssuance;
use App\View\InvitationDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\InviteForm;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;
use Tests\Support\PolicyProbe;
use Tests\Support\RouteAccess;
use Tests\Support\SessionClient;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withSession;

// オーナーがエージェントを招待し、本人が登録してエージェントとしてログインする（ExecPlan 030 U1。access-control-and-roles.md「6.7」「6.12」、
// open-questions.md「2.17」）。マイグレーションの適用と取り消しは AgentInvitationMigrationTest。
// 「今」は 2027-01-05 10:00:00（日本時間）

uses(RefreshDatabase::class);

const AGENT_INVITE_PATH = '/owner/agents/invitations/create';

const AGENT_INVITE_INPUT = ['name' => '高橋 三郎', 'email' => 'saburo@example.com'];

const AGENT_INVITE_TOKEN = 'AgentAgentAgentAgentAgentAgentAgentAgent';

const AGENT_INVITE_LINK = '/invitations/'.AGENT_INVITE_TOKEN;

const AGENT_INVITE_PASSWORD = 'himitsu-no-aikotoba';

const AGENT_INVITE_REGISTRATION = ['name' => '高橋 さぶろう', 'password' => AGENT_INVITE_PASSWORD, 'password_confirmation' => AGENT_INVITE_PASSWORD];

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', 'Asia/Tokyo')));

function agentInviteLogin(UserRole $role = UserRole::Owner): User
{
    $user = User::factory()->createOne(['role' => $role]);
    actingAs($user);

    return $user;
}

/**
 * 招待の入力の画面を開き、そこから送る
 *
 * @param  array<string, mixed>  $input
 * @return TestResponse<Response>
 */
function agentInvitePost(array $input = AGENT_INVITE_INPUT, string $path = AGENT_INVITE_PATH): TestResponse
{
    return post($path, [...$input, ...InviteForm::key(get($path)->assertOk())]);
}

/**
 * 応答の画面に出た登録リンクのパス（1つだけ）
 *
 * @param  TestResponse<Response>  $response
 */
function agentInviteIssuedPath(TestResponse $response): string
{
    expect(preg_match_all('~>http[^<\s]*(/invitations/[^<\s]+)</p>~', (string) $response->assertOk()->getContent(), $matches))->toBe(1);

    return $matches[1][0] ?? '';
}

/**
 * 例の招待（リンクの値は AGENT_INVITE_TOKEN）
 *
 * @param  array<string, mixed>  $attributes
 */
function agentInvitation(array $attributes = []): Invitation
{
    return Invitation::factory()->forAgent()->withToken(AGENT_INVITE_TOKEN)->createOne([...AGENT_INVITE_INPUT, ...$attributes])->refresh();
}

/**
 * 招待と、招待に関わる人の行のすべて（変わっていないことを見る）
 */
function agentInviteRows(): string
{
    return json_encode(array_map(
        fn (string $table) => DB::table($table)->orderBy('id')->get(),
        ['invitations', 'client_contacts', 'users', 'engineers', 'engineer_leads'],
    ), JSON_THROW_ON_ERROR);
}

/**
 * 使えないリンクの画面であることを確かめ、本文（CSRF の値を除く）を返す
 *
 * @param  TestResponse<Response>  $response
 */
function agentInviteUnusable(TestResponse $response): string
{
    $response->assertNotFound()->assertSee('この登録リンクは使えません')
        ->assertDontSee('高橋')->assertDontSee('saburo')
        ->assertHeader('Referrer-Policy', 'same-origin');
    expect($response->headers->all('Cache-Control'))->toBe(['no-store, private']);

    return (string) preg_replace('/data-csrf="[^"]*"/', 'data-csrf', (string) $response->getContent());
}

/**
 * 画面の誤りが1つだけで、その欄の、その文であること
 */
function assertAgentInviteError(string $path, string $field, string $message): string
{
    $html = (string) get($path)->assertOk()->getContent();
    expect($html)->toMatch('/<p id="error-'.$field.'" role="alert"[^>]*>'.preg_quote($message, '/').'</')
        ->and(substr_count($html, 'role="alert"'))->toBe(1);

    return $html;
}

/**
 * 本番の環境にする。CSRF の検査は環境が testing のときだけ外れるので、セッションに印を入れ、送信にも付ける
 *
 * @return array{_token: string}
 */
function agentInviteEnvironment(string $environment, string $url): array
{
    app()->detectEnvironment(fn (): string => $environment);
    config(['app.url' => $url]);
    withSession(['_token' => 'agent-invite-csrf-token']);

    return ['_token' => 'agent-invite-csrf-token'];
}

test('正常系の通し: オーナーが招待し、本人が氏名を直して登録してログインすると、エージェントの入口に着き、クライアントの一覧を開けて、招待の画面は 403 になる', function () {
    $owner = new SessionClient('10.0.0.1');
    $owner->post('/login', ['email' => User::factory()->owner()->createOne()->email, 'password' => 'password'])->assertRedirect('/');
    $owner->get('/agent')->assertOk()->assertSee('href="'.url('/owner/agents').'"', false);
    $form = $owner->get(AGENT_INVITE_PATH)->assertOk()->assertSee(InvitationDisplay::AGENT_SCOPE);
    PageHeading::assertOne((string) $form->getContent(), 'エージェントの招待');

    $issued = $owner->post(AGENT_INVITE_PATH, [...AGENT_INVITE_INPUT, ...InviteForm::key($form)])->assertOk()
        ->assertSee('高橋 三郎')->assertSee('saburo@example.com')->assertSee('2027-01-12 10:00')
        ->assertSee('登録した人は、エージェントとして、すべてのクライアント・案件・契約・エンジニアを見て、扱えます。')
        ->assertSee('見失ったときは、エージェントの一覧の「招待中」から再発行できます。');
    PageHeading::assertOne((string) $issued->getContent(), '登録リンクを作りました');
    $path = agentInviteIssuedPath($issued);
    $invitation = Invitation::query()->sole();
    expect($invitation->only(['type', 'name', 'email', 'engineer_lead_id', 'client_contact_id', 'version']))
        ->toBe(['type' => InvitationType::Agent, ...AGENT_INVITE_INPUT, 'engineer_lead_id' => null, 'client_contact_id' => null, 'version' => 1])
        ->and($invitation->token_hash)->toBe(InvitationRules::hash(Str::afterLast($path, '/')));

    $guest = new SessionClient('10.0.0.2');
    $html = (string) $guest->get($path)->assertOk()->getContent();
    expect(preg_match('/<input\s[^>]*name="name"[^>]*>/', $html, $name))->toBe(1)
        ->and($name[0] ?? '')->toContain('value="高橋 三郎"')
        ->and(preg_match('/<input\s[^>]*value="saburo@example\.com"[^>]*>/', $html, $email))->toBe(1)
        ->and($email[0] ?? '')->toContain(' readonly')
        ->and($email[0] ?? '')->not->toContain('name=');
    $guest->post($path, AGENT_INVITE_REGISTRATION)->assertRedirect('/login');
    expect($guest->isAuthenticated())->toBeFalse();
    $guest->post('/login', ['email' => 'saburo@example.com', 'password' => AGENT_INVITE_PASSWORD])->assertRedirect('/');
    $guest->get('/')->assertRedirect('/agent');
    $guest->get('/agent')->assertOk();
    $guest->get('/agent/clients')->assertOk();
    $guest->get(AGENT_INVITE_PATH)->assertForbidden();

    $user = User::query()->where('email', 'saburo@example.com')->sole();
    expect($user->role)->toBe(UserRole::Agent)
        ->and($user->name)->toBe('高橋 さぶろう')
        ->and($user->email_verified_at)->toBeNull()
        ->and(User::query()->count())->toBe(2)
        ->and(Engineer::query()->count())->toBe(0)
        ->and(ClientContact::query()->count())->toBe(0)
        ->and(Invitation::query()->count())->toBe(0);
    agentInviteUnusable((new SessionClient('10.0.0.3'))->get($path));
});

test('招待の画面と送信は、オーナーだけが開け、ほかのロールは入力の誤りより先に 403、未ログインはログイン画面へ送り、招待は増えない', function () {
    get(AGENT_INVITE_PATH)->assertRedirect('/login');
    post(AGENT_INVITE_PATH, AGENT_INVITE_INPUT)->assertRedirect('/login');

    foreach ([UserRole::Agent, UserRole::Engineer, UserRole::ClientContact] as $role) {
        agentInviteLogin($role);
        get(AGENT_INVITE_PATH)->assertForbidden();
        post(AGENT_INVITE_PATH, AGENT_INVITE_INPUT)->assertForbidden();
        post(AGENT_INVITE_PATH)->assertForbidden();
    }
    expect(Invitation::query()->count())->toBe(0);

    agentInviteLogin();
    agentInvitePost()->assertOk();
    expect(Invitation::query()->count())->toBe(1);
});

test('ルートのロールの制限が無くても、画面と送信のそれぞれが、Policy でオーナーのほかを 403 にする', function (UserRole $role) {
    withoutMiddleware(EnsureUserHasRole::class);
    agentInviteLogin($role);

    get(AGENT_INVITE_PATH)->assertForbidden();
    post(AGENT_INVITE_PATH, AGENT_INVITE_INPUT)->assertForbidden();

    expect(Invitation::query()->count())->toBe(0);
})->with([UserRole::Agent, UserRole::Engineer, UserRole::ClientContact]);

test('Policy が拒否すると、オーナーでも、画面も送信も 403', function () {
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'create' && $arguments === [Invitation::class, InvitationType::Agent] ? false : null);
    agentInviteLogin();

    get(AGENT_INVITE_PATH)->assertForbidden();
    post(AGENT_INVITE_PATH, AGENT_INVITE_INPUT)->assertForbidden();
});

test('招待の画面への入口は、オーナーにだけ出る', function (UserRole $role) {
    agentInviteLogin($role);

    $html = (string) get(route($role->homeRouteName()))->assertOk()->getContent();

    expect(str_contains($html, '/owner/'))->toBe($role === UserRole::Owner);
})->with(UserRole::cases());

test('ログイン済みの人が登録リンクを開く・送ると、自分の入口へ送られ、招待は使われない', function (UserRole $role) {
    agentInvitation();
    agentInviteLogin($role);
    $before = agentInviteRows();

    get(AGENT_INVITE_LINK)->assertRedirect('/');
    post(AGENT_INVITE_LINK, AGENT_INVITE_REGISTRATION)->assertRedirect('/');
    get('/')->assertRedirect(route($role->homeRouteName()));

    expect(agentInviteRows())->toBe($before);
})->with(UserRole::cases());

test('Policy は、エージェントの招待の作成・再発行・取り消しをオーナーだけに、エンジニアと担当者の招待はオーナーとエージェントに許し、ほかは 403', function (UserRole $role, InvitationType $type) {
    $user = User::factory()->createOne(['role' => $role]);
    $invitation = match ($type) {
        InvitationType::Engineer => Invitation::factory()->createOne(),
        InvitationType::ClientContact => Invitation::factory()->forContact(ClientContact::factory()->createOne())->createOne(),
        InvitationType::Agent => agentInvitation(),
    };
    $allowed = $type === InvitationType::Agent ? [UserRole::Owner] : [UserRole::Owner, UserRole::Agent];
    $expected = in_array($role, $allowed, true) ? 200 : 403;

    expect(PolicyProbe::status($user, 'create', [Invitation::class, $type]))->toBe($expected)
        ->and(PolicyProbe::status($user, 'update', $invitation))->toBe($expected)
        ->and(PolicyProbe::status($user, 'delete', $invitation))->toBe($expected);
    // Gate を通さず、直接呼んでも同じ
    $policy = new InvitationPolicy;
    expect([$policy->create($user, $type), $policy->update($user, $invitation), $policy->delete($user, $invitation)])
        ->toBe(array_fill(0, 3, $expected === 200));
})->with(UserRole::cases())->with(InvitationType::cases());

test('招待の作成の判定に種類を渡し忘れると、通さずに例外になる', function () {
    $owner = User::factory()->owner()->createOne();

    expect(fn () => Gate::forUser($owner)->allows('create', Invitation::class))->toThrow(ArgumentCountError::class);
});

test('招待の送信にロール・種類・見込み・担当者・期限などを足しても使わず、エージェントの招待になる', function () {
    $lead = EngineerLead::factory()->createOne();
    $contact = ClientContact::factory()->createOne();
    agentInviteLogin();
    $extra = [
        'role' => 'owner', 'type' => 'engineer', 'engineer_lead_id' => $lead->id, 'client_contact_id' => $contact->id, 'client_id' => $contact->client_id,
        'expires_at' => '2099-01-01 00:00:00', 'token_hash' => str_repeat('0', 64), 'version' => 9, 'uuid' => 'x',
    ];
    $key = InviteForm::key(get(AGENT_INVITE_PATH)->assertOk());

    $path = agentInviteIssuedPath(post(AGENT_INVITE_PATH.'?'.http_build_query($extra), [...AGENT_INVITE_INPUT, ...$key, ...$extra]));

    $invitation = Invitation::query()->sole();
    expect($invitation->only(['type', 'engineer_lead_id', 'client_contact_id', 'version']))
        ->toBe(['type' => InvitationType::Agent, 'engineer_lead_id' => null, 'client_contact_id' => null, 'version' => 1])
        ->and($invitation->expires_at->toDateTimeString())->toBe('2027-01-12 10:00:00')
        ->and($invitation->token_hash)->toBe(InvitationRules::hash(Str::afterLast($path, '/')));
});

test('登録の要求にロール・種類・メールアドレス・見込み・担当者を足しても、招待のメールアドレスのエージェントとして登録され、ほかの行は変わらない', function () {
    agentInvitation();
    $lead = EngineerLead::factory()->createOne()->refresh();
    $contact = ClientContact::factory()->createOne()->refresh();
    $before = [$lead->getAttributes(), $contact->getAttributes()];
    $extra = [
        'role' => 'owner', 'type' => 'engineer', 'email' => 'other@example.com', 'engineer_lead_id' => $lead->id, 'client_contact_id' => $contact->id,
        'client_id' => $contact->client_id, 'user_id' => 999, 'id' => 999, 'email_verified_at' => '2027-01-01 00:00:00', 'token' => 'x',
    ];

    post(AGENT_INVITE_LINK.'?'.http_build_query($extra), [...AGENT_INVITE_REGISTRATION, ...$extra])->assertRedirect('/login');

    $user = User::query()->sole();
    expect($user->role)->toBe(UserRole::Agent)
        ->and($user->email)->toBe('saburo@example.com')
        ->and($user->email_verified_at)->toBeNull()
        ->and(Hash::check(AGENT_INVITE_PASSWORD, $user->password))->toBeTrue()
        ->and(Engineer::query()->count())->toBe(0)
        ->and([$lead->refresh()->getAttributes(), $contact->refresh()->getAttributes()])->toBe($before);
});

test('エージェントが、エンジニアと担当者の招待の送信に種類とロールを足しても、招待の種類も、登録した人のロールも変わらない', function (string $kind, string $role) {
    $client = Client::factory()->createOne();
    $lead = EngineerLead::factory()->createOne();
    $contact = ClientContact::factory()->for($client)->createOne();
    [$path, $type, $registered] = match ($kind) {
        'エンジニア' => ['/agent/engineers/invitations/create', InvitationType::Engineer, UserRole::Engineer],
        '見込み' => ["/agent/engineer-leads/{$lead->id}/invitations/create", InvitationType::Engineer, UserRole::Engineer],
        '担当者' => ["/agent/clients/{$client->id}/contacts/invitations/create", InvitationType::ClientContact, UserRole::ClientContact],
        '担当者の招待のし直し' => ["/agent/client-contacts/{$contact->id}/invitations/create", InvitationType::ClientContact, UserRole::ClientContact],
        default => throw new RuntimeException("知らない場合: {$kind}"),
    };
    agentInviteLogin(UserRole::Agent);

    $link = agentInviteIssuedPath(agentInvitePost([...AGENT_INVITE_INPUT, 'type' => 'agent', 'role' => $role], $path));
    expect(Invitation::query()->sole()->type)->toBe($type);
    (new SessionClient)->post($link, [...AGENT_INVITE_REGISTRATION, 'type' => 'agent', 'role' => $role])->assertRedirect('/login');

    expect(User::query()->where('email', 'saburo@example.com')->sole()->role)->toBe($registered);
})->with(['エンジニア', '見込み', '担当者', '担当者の招待のし直し'])->with(['agent', 'owner']);

test('エージェントの招待の uuid を、エンジニア用と担当者用の再発行・取り消しに渡すと 404 で、招待は変わらず、登録リンクは出ない', function (UserRole $role) {
    $uuid = agentInvitation()->uuid;
    $contact = ClientContact::factory()->createOne();
    agentInviteLogin($role);
    $before = agentInviteRows();

    foreach (["/agent/engineers/invitations/{$uuid}", "/agent/client-contacts/{$contact->id}/invitations/{$uuid}"] as $url) {
        foreach ([post("{$url}/reissue", ['version' => 1]), delete($url)] as $response) {
            $response->assertNotFound()->assertDontSee('/invitations/')->assertDontSee('saburo');
        }
        // 開き直しの URL は、一覧か詳細へ送るだけ
        get("{$url}/reissue")->assertRedirect()->assertDontSee('saburo');
    }

    expect(agentInviteRows())->toBe($before);
})->with([UserRole::Agent, UserRole::Owner]);

test('エンジニアの一覧とクライアントの詳細に、エージェントの招待は出ない', function (UserRole $role) {
    agentInvitation();
    $contact = ClientContact::factory()->createOne();
    agentInviteLogin($role);

    get('/agent/engineers')->assertOk()->assertSee('招待中の人はいません。')->assertDontSee('高橋 三郎')->assertDontSee('saburo');
    get("/agent/clients/{$contact->client_id}")->assertOk()->assertSee($contact->name)->assertDontSee('高橋 三郎')->assertDontSee('saburo');
})->with([UserRole::Agent, UserRole::Owner]);

test('招待の種類は、エンジニア・クライアント担当者・エージェントのほかを DB が受け付けない', function (string $type) {
    $id = agentInvitation()->id;
    $row = (array) DB::table('invitations')->where('id', $id)->first();
    unset($row['id']);

    expect(fn () => DB::table('invitations')->where('id', $id)->update(['type' => $type]))->toThrow(QueryException::class, 'invitations_type_check');
    DB::table('invitations')->where('id', $id)->delete();
    expect(fn () => DB::table('invitations')->insert([...$row, 'type' => $type]))->toThrow(QueryException::class, 'invitations_type_check');
    DB::table('invitations')->insert($row);
})->with(['owner', 'AGENT', 'agent ', '']);

test('エージェントの招待に、見込みエンジニアか担当者の行が付く組を、DB が受け付けない', function (bool $withContact, bool $withLead) {
    $id = agentInvitation()->id;
    $columns = [
        'client_contact_id' => $withContact ? ClientContact::factory()->createOne()->id : null,
        'engineer_lead_id' => $withLead ? EngineerLead::factory()->createOne()->id : null,
    ];

    expect(fn () => DB::table('invitations')->where('id', $id)->update($columns))->toThrow(QueryException::class, 'invitations_target_check');
})->with(['担当者' => [true, false], '見込み' => [false, true], '両方' => [true, true]]);

test('どの種類の招待から登録しても、オーナーのユーザーは増えない', function (InvitationType $type) {
    $factory = Invitation::factory()->withToken(AGENT_INVITE_TOKEN);
    match ($type) {
        InvitationType::Engineer => $factory->createOne(),
        InvitationType::ClientContact => $factory->forContact(ClientContact::factory()->createOne())->createOne(),
        InvitationType::Agent => $factory->forAgent()->createOne(),
    };

    post(AGENT_INVITE_LINK, [...AGENT_INVITE_REGISTRATION, 'role' => 'owner', 'type' => 'owner'])->assertRedirect('/login');

    expect(User::query()->sole()->role)->toBe($type->role())
        ->and(User::query()->sole()->role)->not->toBe(UserRole::Owner);
})->with(InvitationType::cases());

test('登録の操作は、違う種類の招待を受け付けず、何も変えない', function () {
    agentInvitation();
    Invitation::factory()->withToken('EngineerEngineerEngineerEngineerEngineer')->createOne();
    $before = agentInviteRows();

    foreach ([RegisterInvitedEngineer::class => 'engineer', RegisterInvitedClientContact::class => 'client_contact'] as $action => $type) {
        expect(fn () => app($action)->handle(AGENT_INVITE_TOKEN, '名前', AGENT_INVITE_PASSWORD))->toThrow(LogicException::class, "種類が {$type} でない");
    }
    expect(fn () => app(RegisterInvitedAgent::class)->handle('EngineerEngineerEngineerEngineerEngineer', '名前', AGENT_INVITE_PASSWORD))
        ->toThrow(LogicException::class, '種類が agent でない')
        ->and(agentInviteRows())->toBe($before);
});

test('登録済みか招待中のメールアドレスは、大文字と前後の空白が違っても、理由を出して招待を増やさず、登録済みの人も変わらない', function (string $existing, string $email) {
    $address = ['email' => 'saburo@example.com'];
    $expired = [...$address, 'expires_at' => now()->subDay()];
    $contact = ClientContact::factory()->createOne($address);
    [, $reason] = match ($existing) {
        'オーナー自身' => [User::factory()->owner()->createOne($address), InviteEngineer::REGISTERED],
        'エージェント' => [User::factory()->agent()->createOne($address), InviteEngineer::REGISTERED],
        'エンジニア' => [User::factory()->engineer()->createOne($address), InviteEngineer::REGISTERED],
        'クライアント担当者' => [User::factory()->clientContact()->createOne($address), InviteEngineer::REGISTERED],
        '招待中のエンジニア' => [Invitation::factory()->createOne($address), InviteEngineer::INVITED],
        '期限の切れたエンジニア' => [Invitation::factory()->createOne($expired), InviteEngineer::INVITED],
        '招待中の担当者' => [Invitation::factory()->forContact($contact)->createOne(), InviteClientContact::INVITED],
        '招待中のエージェント' => [agentInvitation(), InviteAgent::INVITED],
        '期限の切れたエージェント' => [agentInvitation($expired), InviteAgent::INVITED],
        default => throw new RuntimeException("知らない場合: {$existing}"),
    };
    actingAs($existing === 'オーナー自身' ? User::query()->sole() : User::factory()->owner()->createOne());
    $before = agentInviteRows();

    agentInvitePost(['name' => '別の 三郎', 'email' => $email])->assertRedirect(AGENT_INVITE_PATH);
    $html = assertAgentInviteError(AGENT_INVITE_PATH, 'email', $reason);

    expect($html)->toContain('value="別の 三郎"')
        ->and(agentInviteRows())->toBe($before);
})->with([
    'オーナー自身', 'エージェント', 'エンジニア', 'クライアント担当者', '招待中のエンジニア', '期限の切れたエンジニア', '招待中の担当者', '招待中のエージェント', '期限の切れたエージェント',
])->with(['saburo@example.com', 'SABURO@example.com', ' saburo@example.com ']);

test('氏名とメールアドレスの形が合わなければ、理由を日本語で出して招待を増やさない', function (array $input, string $field, string $message) {
    /** @var array<string, mixed> $input */
    agentInviteLogin();

    agentInvitePost([...AGENT_INVITE_INPUT, ...$input])->assertRedirect(AGENT_INVITE_PATH);
    assertAgentInviteError(AGENT_INVITE_PATH, $field, $message);

    expect(Invitation::query()->count())->toBe(0);
})->with([
    '全角を含むメールアドレス' => [['email' => 'ｓaburo@example.com'], 'email', 'メールアドレスには、空白や全角の文字を含まない半角の英数字と記号だけを使えます。'],
    '途中に空白のあるメールアドレス' => [['email' => 'sabu ro@example.com'], 'email', 'メールアドレスには、空白や全角の文字を含まない半角の英数字と記号だけを使えます。'],
    '空のメールアドレス' => [['email' => ''], 'email', 'メールアドレスを入力してください。'],
    '空白だけのメールアドレス' => [['email' => '  '], 'email', 'メールアドレスを入力してください。'],
    '形の違うメールアドレス' => [['email' => 'saburo@'], 'email', 'メールアドレスの形が正しくありません。'],
    '256文字のメールアドレス' => [['email' => str_repeat('a', 244).'@example.com'], 'email', 'メールアドレスは 255 文字以内で入力してください。'],
    '空の氏名' => [['name' => ''], 'name', '氏名を入力してください。'],
    '256文字の氏名' => [['name' => str_repeat('あ', 256)], 'name', '氏名は 255 文字以内で入力してください。'],
    '文字列でない氏名' => [['name' => ['高橋']], 'name', '氏名は文字列で入力してください。'],
]);

test('存在の確認の後に同じメールアドレスの招待が割り込んでも、500 でなく招待中という理由で断り、割り込んだ招待は変わらない', function () {
    agentInviteLogin();
    $hash = null;
    DB::listen(function (QueryExecuted $query) use (&$hash): void {
        if ($hash === null && str_contains($query->sql, 'from `invitations`')) {
            $hash = '';
            $hash = Invitation::factory()->forAgent()->createOne(['email' => 'SABURO@example.com'])->token_hash;
        }
    });

    agentInvitePost()->assertRedirect(AGENT_INVITE_PATH);
    assertAgentInviteError(AGENT_INVITE_PATH, 'email', InviteAgent::INVITED);

    expect(Invitation::query()->sole()->token_hash)->toBe($hash);
});

test('エージェントが、登録済みか招待中のエージェントと同じメールアドレスを、エンジニアか担当者として招待すると、理由が出て招待は増えず、オーナーの画面への案内は出ない', function (string $kind, bool $isRegistered) {
    $client = Client::factory()->createOne();
    $lead = EngineerLead::factory()->createOne();
    $contact = ClientContact::factory()->for($client)->createOne();
    $isRegistered ? User::factory()->agent()->createOne(['email' => 'saburo@example.com']) : agentInvitation();
    $path = match ($kind) {
        'エンジニア' => '/agent/engineers/invitations/create',
        '見込み' => "/agent/engineer-leads/{$lead->id}/invitations/create",
        '担当者' => "/agent/clients/{$client->id}/contacts/invitations/create",
        '担当者の招待のし直し' => "/agent/client-contacts/{$contact->id}/invitations/create",
        default => throw new RuntimeException("知らない場合: {$kind}"),
    };
    agentInviteLogin(UserRole::Agent);
    $before = agentInviteRows();

    agentInvitePost(['name' => '別の 三郎', 'email' => 'SABURO@example.com'], $path)->assertRedirect($path);
    $html = assertAgentInviteError($path, 'email', $isRegistered ? InviteEngineer::REGISTERED : InviteAgent::INVITED);

    expect($html)->not->toContain('/owner')
        ->and($html)->not->toContain('オーナー')
        ->and(agentInviteRows())->toBe($before);
})->with(['エンジニア', '見込み', '担当者', '担当者の招待のし直し'])->with(['登録済み' => [true], '招待中' => [false]]);

test('見込みエンジニアと、未招待のクライアント担当者と同じメールアドレスでも招待でき、登録しても、それらの行は変わらない', function () {
    $lead = EngineerLead::factory()->createOne(['email' => 'saburo@example.com'])->refresh();
    $contact = ClientContact::factory()->createOne(['email' => 'saburo@example.com'])->refresh();
    $before = [$lead->getAttributes(), $contact->getAttributes()];
    agentInviteLogin();

    $path = agentInviteIssuedPath(agentInvitePost());
    (new SessionClient)->post($path, AGENT_INVITE_REGISTRATION)->assertRedirect('/login');

    expect(User::query()->where('email', 'saburo@example.com')->sole()->role)->toBe(UserRole::Agent)
        ->and([$lead->refresh()->getAttributes(), $contact->refresh()->getAttributes()])->toBe($before)
        ->and(Engineer::query()->count())->toBe(0);
});

test('招待の後に同じメールアドレスの User ができていたら、使えないリンクの画面になり、その User は変わらず、メールアドレスを含まない警告がログに残る', function () {
    agentInvitation();
    User::factory()->engineerRoleOnly()->createOne(['email' => 'SABURO@example.com']);
    $before = agentInviteRows();

    [$response, $log] = TraceLog::capture(fn (): TestResponse => post(AGENT_INVITE_LINK, AGENT_INVITE_REGISTRATION));

    agentInviteUnusable($response);
    expect(agentInviteRows())->toBe($before)
        ->and($log)->toContain('招待のメールアドレスのユーザーが既にいる')
        ->and(strtolower($log))->not->toContain('saburo')
        ->and($log)->not->toContain('$2y$')
        ->and($log)->not->toContain(AGENT_INVITE_TOKEN);
});

test('期限の1秒前までは登録でき、期限の時刻からは、開くことも送ることもできない。使えない画面は、存在しない値と、使用済みのエンジニアの招待のものと同じ', function () {
    agentInvitation();
    Invitation::factory()->withToken('EngineerEngineerEngineerEngineerEngineer')->createOne();
    post('/invitations/EngineerEngineerEngineerEngineerEngineer', AGENT_INVITE_REGISTRATION)->assertRedirect('/login');

    travelTo(CarbonImmutable::parse('2027-01-12 10:00:00', 'Asia/Tokyo'));
    // 登録が済んだという通知を先に出しておく。Livewire の CSS は、テストの中の最初の画面にだけ違う形で入る
    get('/login')->assertOk();
    $screens = [
        agentInviteUnusable(get(AGENT_INVITE_LINK)), agentInviteUnusable(post(AGENT_INVITE_LINK, AGENT_INVITE_REGISTRATION)),
        agentInviteUnusable(post(AGENT_INVITE_LINK, ['password' => 'short'])),
        agentInviteUnusable(get('/invitations/'.str_repeat('0', 40))), agentInviteUnusable(get('/invitations/EngineerEngineerEngineerEngineerEngineer')),
    ];
    expect(array_unique($screens))->toHaveCount(1)
        ->and(User::query()->count())->toBe(1);

    travelTo(CarbonImmutable::parse('2027-01-12 09:59:59', 'Asia/Tokyo'));
    post(AGENT_INVITE_LINK, AGENT_INVITE_REGISTRATION)->assertRedirect('/login');
    agentInviteUnusable(get(AGENT_INVITE_LINK));
    expect(User::query()->where('role', 'agent')->count())->toBe(1);
});

test('同じ IP からは、エージェントのリンクもエンジニアのリンクも合わせて1分に30回まで。1分たつと開ける', function () {
    agentInvitation();
    Invitation::factory()->withToken('EngineerEngineerEngineerEngineerEngineer')->createOne();
    $client = new SessionClient('10.0.0.1');

    foreach (range(1, 10) as $ignored) {
        $client->get(AGENT_INVITE_LINK)->assertOk();
        $client->get('/invitations/EngineerEngineerEngineerEngineerEngineer')->assertOk();
        $client->post(AGENT_INVITE_LINK, ['name' => ''])->assertRedirect(AGENT_INVITE_LINK);
    }
    $client->get(AGENT_INVITE_LINK)->assertTooManyRequests()->assertDontSee('高橋')->assertDontSee(AGENT_INVITE_TOKEN);
    $client->post(AGENT_INVITE_LINK, AGENT_INVITE_REGISTRATION)->assertTooManyRequests();
    (new SessionClient('10.0.0.2'))->get(AGENT_INVITE_LINK)->assertOk();

    travelTo(now()->addMinute());
    $client->post(AGENT_INVITE_LINK, AGENT_INVITE_REGISTRATION)->assertRedirect('/login');
});

test('登録の画面は、本文もヘッダーも、エンジニアの招待と同じで、エージェントの招待とは出さない', function () {
    $screens = [];
    foreach ([Invitation::factory()->forAgent(), Invitation::factory()] as $factory) {
        $factory->withToken(AGENT_INVITE_TOKEN)->createOne(AGENT_INVITE_INPUT);
        // Livewire の CSS は、テストの中の最初の画面にだけ違う形で入るので、比べる前に1つ開いておく
        get('/login')->assertOk();
        $response = get(AGENT_INVITE_LINK)->assertOk()->assertHeader('Referrer-Policy', 'same-origin')->assertSee('<title>登録 - Tulpa</title>', false);
        expect($response->headers->all('Cache-Control'))->toBe(['no-store, private']);
        $screens[] = preg_replace(['/data-csrf="[^"]*"/', '/name="_token" value="[^"]*"/'], '', (string) $response->getContent());
        Invitation::query()->delete();
    }

    expect($screens[0])->toBe($screens[1])
        ->and((string) $screens[0])->toContain('高橋 三郎');
});

test('発行の後、招待の表にも、オーナーのセッションにも、アプリのログにも、リンクの元の値が無く、ログには氏名とメールアドレスも無い。応答は no-store', function () {
    $owner = new SessionClient;
    $owner->post('/login', ['email' => User::factory()->owner()->createOne()->email, 'password' => 'password'])->assertRedirect('/');
    $key = InviteForm::key($owner->get(AGENT_INVITE_PATH)->assertOk());

    [$response, $log] = TraceLog::capture(function () use ($owner, $key): TestResponse {
        $response = $owner->post(AGENT_INVITE_PATH, [...AGENT_INVITE_INPUT, ...$key]);
        // ログを捕まえていることを、同じ間に書いた行で確かめる
        logger()->info('捕まえた');

        return $response;
    });
    $token = Str::afterLast(agentInviteIssuedPath($response), '/');
    $sessions = [$owner->storedSession()];
    // 次の画面を開いても残らない
    $owner->get('/agent')->assertOk()->assertDontSee($token);
    $sessions[] = $owner->storedSession();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($log)->toContain('捕まえた')
        ->and($log)->not->toContain($token)
        ->and($log)->not->toContain('saburo')
        ->and($log)->not->toContain('高橋')
        ->and(agentInviteRows())->toContain('saburo@example.com')
        ->and(agentInviteRows())->not->toContain($token);
    foreach ($sessions as $session) {
        expect($session)->toContain('_token')
            ->and($session)->not->toContain($token);
    }
});

test('発行の途中で例外が起きても、招待は残らず、ログとトレースにリンクの元の値が無い', function () {
    agentInviteLogin();
    $random = [];
    Str::createRandomStringsUsing(function (int $length) use (&$random): string {
        return $random[] = substr(bin2hex(random_bytes(max(1, $length))), 0, $length);
    });
    $hash = null;
    Event::listen('eloquent.creating: '.Invitation::class, function (Invitation $invitation) use (&$hash): never {
        $hash = $invitation->token_hash;
        throw new RuntimeException('作成の途中の失敗（テスト）');
    });

    try {
        [$response, $log] = TraceLog::capture(fn (): TestResponse => agentInvitePost());
    } finally {
        Str::createRandomStringsNormally();
    }

    $response->assertServerError();
    $token = array_values(array_filter($random, fn (string $value): bool => InvitationRules::hash($value) === $hash));
    expect($token)->toHaveCount(1)
        ->and(Invitation::query()->count())->toBe(0)
        // 引数が残る設定で動いたこと（メールアドレスは先頭15バイトが残る）も見る
        ->and($log)->toContain('InviteAgent->handle(')->toContain("'saburo@example.")
        ->and($log)->not->toContain(substr($token[0] ?? '', 0, 12));
});

test('登録の途中で例外が起きると、User も残らず、招待は使われていないまま残り、ログとトレースにパスワードとリンクの元の値が無い。その後に登録できる', function () {
    agentInvitation();
    $before = agentInviteRows();
    $users = null;
    Event::listen('eloquent.deleting: '.Invitation::class, function () use (&$users): never {
        $users = User::query()->count();
        throw new RuntimeException('消す途中の失敗（テスト）');
    });

    [$response, $log] = TraceLog::capture(fn (): TestResponse => post(AGENT_INVITE_LINK, [...AGENT_INVITE_REGISTRATION, 'name' => 'Saburo T']));

    $response->assertServerError();
    expect($users)->toBe(1)
        ->and(agentInviteRows())->toBe($before)
        // 引数が残る設定で動いたことと、値が伏せられたこと。トレースは文字列の先頭だけを残すので、先頭で探す
        ->and($log)->toContain("RegisterInvitedAgent->handle(Object(SensitiveParameterValue), 'Saburo T', Object(SensitiveParameterValue))")
        ->and($log)->not->toContain('himitsu')
        ->and($log)->not->toContain('AgentAgent')
        ->and($log)->not->toContain('$2y$');

    Event::forget('eloquent.deleting: '.Invitation::class);
    post(AGENT_INVITE_LINK, AGENT_INVITE_REGISTRATION)->assertRedirect('/login');
});

test('パスワードか氏名が条件に合わなければ、ユーザーは増えず、セッションにも戻った画面にもパスワードが残らない', function (array $input, string $message) {
    /** @var array<string, string> $input */
    agentInvitation();
    $before = agentInviteRows();
    $client = new SessionClient;

    $client->post(AGENT_INVITE_LINK, [...AGENT_INVITE_REGISTRATION, ...$input])->assertRedirect(AGENT_INVITE_LINK);
    expect($client->storedSession())->toContain('_token')
        ->and($client->storedSession())->not->toContain($input['password'] ?? AGENT_INVITE_PASSWORD);
    $client->get(AGENT_INVITE_LINK)->assertOk()->assertSee($message)->assertDontSee($input['password'] ?? AGENT_INVITE_PASSWORD);

    expect(agentInviteRows())->toBe($before);
})->with([
    '11文字のパスワード' => [['password' => 'elevenchars', 'password_confirmation' => 'elevenchars'], 'パスワードは 12 文字以上で入力してください。'],
    '確認と不一致' => [['password_confirmation' => 'chigau-aikotoba'], 'パスワードが確認の入力と一致しません。'],
    '空の氏名' => [['name' => ''], '氏名を入力してください。'],
]);

test('登録は、招待の行を主キーでロックしてから、User を作り、招待を消す', function () {
    $invitation = agentInvitation();
    $queries = [];
    Event::listen(TransactionBeginning::class, function () use (&$queries): void {
        $queries = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });

    post(AGENT_INVITE_LINK, AGENT_INVITE_REGISTRATION)->assertRedirect('/login');

    $sql = array_column($queries, 0);
    expect($sql)->toHaveCount(3)
        ->and($sql[0] ?? '')->toContain('from `invitations`')->toContain('for update')
        ->and($queries[0][1] ?? null)->toBe([$invitation->id])
        ->and($sql[1] ?? '')->toContain('insert into `users`')
        ->and($sql[2] ?? '')->toContain('delete from `invitations`');
});

test('発行の応答の画面を再読み込みしても、招待は増えず、出たリンクで登録できる', function () {
    agentInviteLogin();
    $sent = [...AGENT_INVITE_INPUT, ...InviteForm::key(get(AGENT_INVITE_PATH))];
    $path = agentInviteIssuedPath(post(AGENT_INVITE_PATH, $sent));
    $before = agentInviteRows();

    post(AGENT_INVITE_PATH, $sent)->assertRedirect(AGENT_INVITE_PATH);
    get(AGENT_INVITE_PATH)->assertSee(AgentInvitationController::RESENT);
    // 印の無い送信も同じ
    post(AGENT_INVITE_PATH, ['name' => '別の人', 'email' => 'other@example.com'])->assertRedirect(AGENT_INVITE_PATH);

    expect(agentInviteRows())->toBe($before);
    (new SessionClient('10.0.0.2'))->post($path, AGENT_INVITE_REGISTRATION)->assertRedirect('/login');
});

test('招待できたときは、次の画面に、送り直しの誤りも前の入力も出ない', function () {
    agentInviteLogin();
    agentInvitePost()->assertOk();

    get(AGENT_INVITE_PATH)->assertOk()->assertDontSee('role="alert"', false)->assertDontSee('高橋 三郎');
});

test('エンジニアの招待で断られた入力は、エージェントの招待の画面に出ない', function () {
    agentInviteLogin();
    $path = '/agent/engineers/invitations/create';
    agentInvitePost(['name' => '別の人', 'email' => 'x'], $path)->assertRedirect($path);

    get(AGENT_INVITE_PATH)->assertOk()->assertDontSee('別の人')->assertDontSee('role="alert"', false);
});

test('<b> と " を含む氏名が、発行・登録・入力の誤りの画面で、文字として出る', function () {
    $name = '<b>三郎</b> "引用"';
    agentInviteLogin();

    agentInvitePost(['name' => $name, 'email' => 'x'])->assertRedirect(AGENT_INVITE_PATH);
    get(AGENT_INVITE_PATH)->assertOk()->assertSee('value="'.e($name).'"', false)->assertDontSee('<b>', false);
    $issued = agentInvitePost([...AGENT_INVITE_INPUT, 'name' => $name])->assertSee($name)->assertDontSee('<b>', false);
    (new SessionClient)->get(agentInviteIssuedPath($issued))->assertOk()->assertSee('value="'.e($name).'"', false)->assertDontSee('<b>', false);
});

test('本番で APP_URL が http:// なら、開くと入力欄の代わりに理由が出て、送っても操作を呼んでも招待を作らない', function () {
    agentInviteLogin();
    $key = InviteForm::key(get(AGENT_INVITE_PATH)->assertOk());
    $csrf = agentInviteEnvironment('production', 'http://tulpa.example.com');

    get(AGENT_INVITE_PATH)->assertDontSee('name="email"', false)->assertDontSee('登録リンクを作る');
    post(AGENT_INVITE_PATH, [...AGENT_INVITE_INPUT, ...$key, ...$csrf])->assertRedirect(AGENT_INVITE_PATH);
    $html = (string) get(AGENT_INVITE_PATH)->assertOk()->getContent();
    // エンジニアの招待と同じ理由と直し方
    expect(substr_count($html, 'role="alert"'))->toBe(1)
        ->and($html)->toContain(LinkIssuance::REFUSAL)
        ->and((string) get('/agent/engineers/invitations/create')->getContent())->toContain(LinkIssuance::REFUSAL)
        ->and(fn () => app(InviteAgent::class)->handle(...AGENT_INVITE_INPUT))->toThrow(LinkNotIssuableException::class, LinkIssuance::REFUSAL)
        ->and(Invitation::query()->count())->toBe(0);
});

test('本番の https:// と、本番でない http:// では、登録リンクが出る', function (string $environment, string $url, ?string $root) {
    agentInviteLogin();
    $csrf = agentInviteEnvironment($environment, $url);

    agentInvitePost([...AGENT_INVITE_INPUT, ...$csrf])->assertOk()->assertSee('>'.($root ?? url('')).'/invitations/', false);

    expect(Invitation::query()->sole()->type)->toBe(InvitationType::Agent);
})->with([
    '本番' => ['production', 'https://tulpa.example.com', 'https://tulpa.example.com'],
    // 本番でなければ、開いている URL から作る
    '本番でない' => ['local', 'http://localhost', null],
]);

test('出せない設定でも、オーナーのほかには、理由を見せずに 403', function (UserRole $role) {
    agentInviteLogin($role);
    $csrf = agentInviteEnvironment('production', 'http://tulpa.example.com');

    foreach ([get(AGENT_INVITE_PATH), post(AGENT_INVITE_PATH, [...AGENT_INVITE_INPUT, ...$csrf])] as $response) {
        $response->assertForbidden()->assertDontSee(LinkIssuance::REFUSAL);
    }
})->with([UserRole::Agent, UserRole::Engineer, UserRole::ClientContact]);

test('/owner で始まるルートは、どれも表でオーナーだけの行になり、無効の担当者を止める判定がかかっている', function () {
    $routes = array_filter(Route::getRoutes()->getRoutes(), fn (Illuminate\Routing\Route $route): bool => str_starts_with($route->uri(), 'owner'));
    $table = RouteAccess::table();

    expect($routes)->toHaveCount(16);
    foreach ($routes as $route) {
        expect($table[RouteAccess::key($route)]->roles)->toBe([UserRole::Owner])
            ->and(app('router')->gatherRouteMiddleware($route))->toContain(EnsureContactIsActive::class)
            ->toContain(EnsureUserHasRole::any(UserRole::Owner));
    }
});

test('招待と登録は、招待とユーザーの表を、要る列だけで読む', function () {
    agentInviteLogin();
    $path = agentInviteIssuedPath(NarrowSelect::assertNarrow(fn () => agentInvitePost()->assertOk(), ['users', 'invitations']));
    auth()->logout();

    NarrowSelect::assertNarrow(fn () => post($path, AGENT_INVITE_REGISTRATION)->assertRedirect('/login'), ['invitations']);
});
