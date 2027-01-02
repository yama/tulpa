<?php

use App\Actions\ActivateClientContact;
use App\Actions\ChangeAgentActivation;
use App\Actions\DeactivateClientContact;
use App\Actions\InviteAgent;
use App\Actions\InviteClientContact;
use App\Actions\InviteEngineer;
use App\Enums\UserRole;
use App\Enums\WorkReportEventType;
use App\Enums\WorkReportStatus;
use App\Exceptions\InvitationRefusedException;
use App\Http\Controllers\Owner\AgentDeactivationController;
use App\Http\Middleware\EnsureContactIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Requests\LoginRequest;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\InterviewSupplement;
use App\Models\Invitation;
use App\Models\User;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\Models\WorkReportFile;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\InviteForm;
use Tests\Support\LivewireProbe;
use Tests\Support\NarrowSelect;
use Tests\Support\ProductionBoot;
use Tests\Support\ResetLink;
use Tests\Support\RouteAccess;
use Tests\Support\SessionClient;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travel;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withHeader;
use function Pest\Laravel\withoutMiddleware;

// オーナーがエージェントを無効にする・有効に戻すことと、無効の人がログインも操作もできないこと（ExecPlan 032 U1。access-control-and-roles.md「6.14」、
// open-questions.md「2.19」）。クライアント担当者の分は ClientContactDeactivationTest、かけ忘れの検査は RouteAccessTest、
// 適用と取り消しは AgentActiveMigrationTest、JSON の 404 は JsonNotFoundTest。
// A は「高橋 三郎」、B は「小林 四郎」。どちらも登録済みのエージェント。「今」は 2027-03-01 10:00:00（日本時間）

uses(RefreshDatabase::class);

const INACTIVE_LIST = '/owner/agents';

const INACTIVE_TOKEN = 'InactiveInactiveInactiveInactiveInactive';

const INACTIVE_REGISTRATION = ['name' => '佐藤 次郎', 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba'];

const INACTIVE_FAILED = 'メールアドレスかパスワードが正しくありません。';

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-03-01 10:00:00', 'Asia/Tokyo')));

function inactiveA(): User
{
    return User::factory()->agent()->createOne(['name' => '高橋 三郎', 'email' => 'saburo@example.com'])->refresh();
}

function inactiveB(): User
{
    return User::factory()->agent()->createOne(['name' => '小林 四郎', 'email' => 'shiro@example.com'])->refresh();
}

/**
 * ログインした利用者（クッキーだけでつなぐ）
 */
function inactiveLogin(string $email, string $ip = '10.0.0.1', string $password = 'password'): SessionClient
{
    $client = new SessionClient($ip);
    $client->post('/login', ['email' => $email, 'password' => $password])->assertRedirect('/');

    return $client;
}

function inactiveOwner(): SessionClient
{
    return inactiveLogin(User::factory()->owner()->createOne()->email, '10.0.0.9');
}

function inactivePath(User|int $agent): string
{
    return INACTIVE_LIST.'/'.($agent instanceof User ? $agent->id : $agent).'/deactivation';
}

function deactivateAgent(User $agent): void
{
    app(ChangeAgentActivation::class)->handle($agent, isActive: false);
}

function activateAgent(User $agent): void
{
    app(ChangeAgentActivation::class)->handle($agent, isActive: true);
}

/**
 * 表の行のすべて（変わっていないことを見る）
 */
function inactiveRows(string ...$tables): string
{
    return json_encode(array_map(fn (string $table) => DB::table($table)->orderBy('id')->get(), $tables), JSON_THROW_ON_ERROR);
}

/**
 * 業務のデータと人の、すべての表の行（送信が何も変えないことを見る）。users は、ログアウトのたびに変わる列を除く
 */
function inactiveEverything(): string
{
    $tables = array_values(array_diff(Schema::getTableListing(schemaQualified: false), ['cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations', 'password_reset_tokens', 'sessions', 'users']));
    expect($tables)->toContain('engineer_leads')->toContain('work_reports')->toContain('invitations')->toContain('interview_notes');

    return inactiveRows(...$tables).DB::table('users')->orderBy('id')->get(['id', 'name', 'email', 'role', 'password', 'is_active'])->toJson();
}

/**
 * 画面の、その送り先のフォームの隠し欄（_token を除く）
 *
 * @param  TestResponse<Response>  $page
 * @return array<string, string>
 */
function inactiveHidden(TestResponse $page, string $path): array
{
    expect(preg_match('~action="[^"]*'.preg_quote($path, '~').'"[^>]*>(.*?)</form>~s', (string) $page->assertOk()->getContent(), $form))->toBe(1);
    preg_match_all('/<input type="hidden" name="((?!_token)[^"]+)" value="([^"]*)"/', $form[1] ?? '', $hidden);

    return array_combine($hidden[1], $hidden[2]);
}

/**
 * 一覧の、登録済みのエージェントの部分
 */
function inactiveRegistered(string $html): string
{
    expect(preg_match('~<h2[^>]*>登録済みのエージェント</h2>(.*?)</section>~s', $html, $matches))->toBe(1);

    return $matches[1] ?? '';
}

test('正常系の通し: オーナーが一覧で A を無効にすると、ログイン中の A はログイン画面へ移り、ログインできない。有効に戻すと、同じパスワードで入れる。A のほかの値は変わらない', function () {
    $a = inactiveA();
    $kept = ['name', 'email', 'role', 'password'];
    $before = $a->only($kept);
    $client = inactiveLogin('saburo@example.com');
    $client->get('/agent')->assertOk();
    $owner = inactiveOwner();

    $html = inactiveRegistered((string) $owner->get(INACTIVE_LIST)->assertOk()->getContent());
    expect($html)->toContain('高橋 三郎')->toContain('>利用中</dd>')->toContain('action="'.url(inactivePath($a)).'"')
        ->toContain('aria-label="無効にする（高橋 三郎）"')
        ->and($html)->not->toContain('>無効</dd>')
        ->and($html)->not->toContain('有効に戻す');
    $owner->post(inactivePath($a), inactiveHidden($owner->get(INACTIVE_LIST), inactivePath($a)))->assertRedirect(INACTIVE_LIST);
    $page = (string) $owner->get(INACTIVE_LIST)->assertOk()->assertSee(AgentDeactivationController::DEACTIVATED)->getContent();
    $html = inactiveRegistered($page);
    expect($html)->toContain('>無効</dd>')->toContain('aria-label="有効に戻す（高橋 三郎）"')
        ->and($html)->not->toContain('利用中')
        ->and($html)->not->toContain('無効にする');

    $client->get('/agent')->assertRedirect('/login');
    $client->get('/login')->assertOk()->assertDontSee('無効');
    $client->post('/login', ['email' => 'saburo@example.com', 'password' => 'password'])->assertRedirect('/login');
    $client->get('/login')->assertSee(INACTIVE_FAILED);
    expect($client->isAuthenticated())->toBeFalse();

    $hidden = inactiveHidden($owner->get(INACTIVE_LIST), inactivePath($a));
    expect($hidden)->toBe(['_method' => 'DELETE']);
    $owner->post(inactivePath($a), $hidden)->assertRedirect(INACTIVE_LIST);
    $page = (string) $owner->get(INACTIVE_LIST)->assertSee(AgentDeactivationController::ACTIVATED)->getContent();
    expect(inactiveRegistered($page))->toContain('>利用中</dd>');
    $client->post('/login', ['email' => 'saburo@example.com', 'password' => 'password'])->assertRedirect('/');
    $client->get('/')->assertRedirect('/agent');
    $client->get('/agent')->assertOk();
    expect($a->refresh()->only($kept))->toBe($before);
});

test('できるのはオーナーだけ。エージェント（自分が対象でも）・エンジニア・クライアント担当者は、id の有無によらず 403、未ログインはログイン画面へ送り、誰も変わらない', function (bool $policyOnly) {
    $a = inactiveA();
    $users = [$a, inactiveB(), User::factory()->engineer()->createOne(), User::factory()->clientContact()->createOne()];
    $owner = User::factory()->owner()->createOne();
    $before = inactiveRows('users');
    $ids = [$a->id, $owner->id, $users[2]->id, ...($policyOnly ? [] : [999_999])];

    foreach ($ids as $id) {
        post(inactivePath($id))->assertRedirect('/login');
        delete(inactivePath($id))->assertRedirect('/login');
    }
    if ($policyOnly) {
        // ルートのロールの制限が外れても、Policy が止める
        withoutMiddleware(EnsureUserHasRole::class);
    }
    foreach ($users as $user) {
        actingAs($user);
        foreach ($ids as $id) {
            post(inactivePath($id))->assertForbidden();
            delete(inactivePath($id))->assertForbidden();
        }
    }

    expect(inactiveRows('users'))->toBe($before);
})->with(['ルートと Policy' => [false], 'Policy だけ' => [true]]);

test('オーナーが、自分・ほかのオーナー・エンジニア・クライアント担当者・存在しない id を送ると 404 で、誰も変わらない。一覧にオーナーの操作は出ない', function () {
    actingAs($owner = User::factory()->owner()->createOne());
    $others = [$owner, User::factory()->owner()->createOne(), User::factory()->engineer()->createOne(), User::factory()->clientContact()->createOne()];
    $before = inactiveRows('users');

    foreach ([...array_map(fn (User $user): int => $user->id, $others), 999_999] as $id) {
        post(inactivePath($id))->assertNotFound();
        delete(inactivePath($id))->assertNotFound();
    }
    post(INACTIVE_LIST.'/99999999999999999999/deactivation')->assertNotFound();
    post(INACTIVE_LIST.'/abc/deactivation')->assertNotFound();

    expect(inactiveRows('users'))->toBe($before);
    get(INACTIVE_LIST)->assertOk()->assertDontSee('/deactivation')->assertDontSee($owner->email);
});

test('Policy が拒否すると、オーナーでも 403 で、変わらない', function () {
    $a = inactiveA();
    actingAs(User::factory()->owner()->createOne());
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'changeActivation' ? false : null);

    post(inactivePath($a))->assertForbidden();
    delete(inactivePath($a))->assertForbidden();
    expect($a->refresh()->isDeactivated())->toBeFalse();
});

test('操作を直接呼んでも、エージェントでない人は断り、変わらない', function (UserRole $role) {
    $user = User::factory()->createOne(['role' => $role]);
    $before = inactiveRows('users');

    foreach ([true, false] as $isActive) {
        expect(fn () => app(ChangeAgentActivation::class)->handle($user, $isActive))->toThrow(LogicException::class, 'エージェントでない');
    }
    expect(inactiveRows('users'))->toBe($before);
})->with([UserRole::Owner, UserRole::Engineer, UserRole::ClientContact]);

test('SQL でエージェントのほかを無効にすることと、無効のエージェントのロールを変えることは、DB が拒む。有効に戻した後は、ロールを変えられる', function (UserRole $role) {
    $other = User::factory()->createOne(['role' => $role]);
    $a = inactiveA();
    deactivateAgent($a);

    foreach ([
        fn () => DB::table('users')->where('id', $other->id)->update(['is_active' => 0]),
        fn () => DB::table('users')->where('id', $a->id)->update(['role' => $role->value]),
        fn () => DB::table('users')->insert(['name' => 'x', 'email' => 'x@example.com', 'password' => 'x', 'role' => $role->value, 'is_active' => 0]),
    ] as $write) {
        expect($write)->toThrow(QueryException::class, 'users_deactivation_check');
    }
    expect($other->refresh()->is_active)->toBeTrue()
        ->and($a->refresh()->role)->toBe(UserRole::Agent);

    activateAgent($a);
    expect(DB::table('users')->where('id', $a->id)->update(['role' => $role->value]))->toBe(1);
})->with([UserRole::Owner, UserRole::Engineer, UserRole::ClientContact]);

/**
 * ログインの要る全ルートの、送る形（メソッド・URI）。{ } には、ある番号と、無い番号を入れる
 *
 * @param  array<string, int|string>  $values
 * @return list<array{string, string}>
 */
function inactiveRequests(array $values): array
{
    $requests = [];
    foreach (RouteAccess::table() as $key => $access) {
        if (! in_array($access->kind, [RouteAccess::authenticated()->kind, RouteAccess::roles(UserRole::Agent)->kind], true)) {
            continue;
        }
        [$methods, $uri] = explode(' ', $key, 2);
        foreach (str_contains($uri, '{') ? [$values, []] : [$values] as $filled) {
            $path = (string) preg_replace_callback('/\{(\w+)\}/', fn (array $match): string => (string) ($filled[$match[1]] ?? match ($match[1]) {
                'month' => '2027-02',
                'invitation' => '00000000-0000-4000-8000-000000000000',
                default => $filled === [] ? '999999' : throw new LogicException("{$match[1]} の番号が無い"),
            }), $uri);
            $requests[] = [explode('|', $methods)[0], $path];
        }
    }

    return $requests;
}

test('ログイン中に無効になった A は、ログインの要る全ルートで、id の有無によらずログイン画面へ移り、送信は何も変えず、有効に戻しても、そのセッションではログイン中にならない', function () {
    $a = inactiveA();
    $b = inactiveB();
    $lead = EngineerLead::factory()->createOne(['assigned_agent_id' => $a->id]);
    $contact = ClientContact::factory()->createOne();
    $file = WorkReportFile::factory()->createOne();
    $contract = Contract::factory()->createOne(['start_date' => '2026-10-01', 'end_date' => '2027-06-30']);
    $report = WorkReport::factory()->for($contract)->createOne(['target_month' => '2027-02-01', 'work_report_file_id' => $file->id]);
    // ログアウトはログインの要るルートではないが（ExecPlan 037 U3）、無効になった人には同じに見える
    $requests = [['POST', '/logout'], ...inactiveRequests([
        'client' => $contact->client_id, 'clientContact' => $contact->id, 'project' => $contract->project_id, 'contract' => $contract->id, 'engineer' => $contract->engineer_id,
        'engineerLead' => $lead->id, 'interviewNote' => InterviewNote::factory()->for($lead)->for($a, 'author')->createOne()->id,
        'interviewSupplement' => InterviewSupplement::factory()->for($lead)->createOne()->id,
        'invitation' => Invitation::factory()->createOne()->uuid, 'agent' => $b->id, 'user' => $b->id, 'workReport' => $report->id, 'workRecord' => 1, 'file' => $file->id,
        // 書き出しの種類（番号でなく語）
        'type' => 'contracts',
    ])];
    $input = ['assigned_agent_id' => (string) $b->id, 'name' => '佐藤 次郎', 'email' => 'jiro@example.com', 'address' => '', 'notes' => '', 'content' => '本文', 'comment' => '差戻しの理由', 'version' => '1'];
    $passed = [];

    foreach ($requests as [$method, $path]) {
        $client = inactiveLogin('saburo@example.com');
        $session = $client->sessionId();
        deactivateAgent($a);
        $before = inactiveEverything();

        $response = $method === 'GET' ? $client->get($path) : $client->post($path, [...$input, '_method' => $method]);

        $isStopped = $response->isRedirect(url('/login')) && inactiveEverything() === $before
            && $client->sessionId() !== $session && ! str_contains($client->storedSession(), 'login_web')
            && app('session.store')->getHandler()->read($session) === '';
        activateAgent($a);
        // 有効に戻しても、新しいセッションではログイン中でない
        if (! $isStopped || $client->isAuthenticated()) {
            $passed[] = "{$method} {$path}: {$response->getStatusCode()}";
        }
    }

    expect($passed)->toBe([])
        ->and(count($requests))->toBeGreaterThan(120)
        ->and($requests)->toContain(['GET', '/'], ['POST', '/logout'], ['GET', '/owner/agents'], ['GET', '/engineer'], ['GET', '/agent/clients/999999'], ['PUT', "/agent/engineer-leads/{$lead->id}/assignee"]);
});

test('別々のブラウザの2つのログインが、どちらも止まる', function () {
    $a = inactiveA();
    $clients = [inactiveLogin('saburo@example.com'), inactiveLogin('saburo@example.com', '10.0.0.2')];
    deactivateAgent($a);

    foreach ($clients as $client) {
        $client->get('/agent/clients')->assertRedirect('/login');
    }
    activateAgent($a);
    foreach ($clients as $client) {
        $client->get('/agent/clients')->assertRedirect('/login');
    }
});

test('ログイン中に無効になった A がログイン画面・登録リンク・再設定の画面を開いても、転送は繰り返されず、2回でログイン画面に着く', function (string $path) {
    $a = inactiveA();
    $client = inactiveLogin('saburo@example.com');
    deactivateAgent($a);

    $client->get($path)->assertRedirect('/');
    $client->get('/')->assertRedirect('/login');
    $client->get('/login')->assertOk()->assertDontSee('無効');
})->with(['/login', '/invitations/'.INACTIVE_TOKEN, '/reset-password/'.str_repeat('0123456789abcdef', 4)]);

/**
 * ログインの失敗の応答と、続けて開いた画面から、毎回変わる値と入力したメールアドレスを除いたもの
 *
 * @return array{int, array<string, mixed>, string}
 */
function inactiveFailure(string $ip, string $email, string $password): array
{
    $client = new SessionClient($ip);
    $response = $client->post('/login', ['email' => $email, 'password' => $password]);
    $headers = $response->headers->all();
    $headers['set-cookie'] = array_map(fn (mixed $cookie): string => explode('=', is_string($cookie) ? $cookie : '')[0], $headers['set-cookie'] ?? []);
    unset($headers['date']);
    $page = (string) $client->get('/login')->getContent();
    $page = (string) preg_replace(['/data-csrf="[^"]*"/', '/name="_token" value="[^"]*"/', '/content="[A-Za-z0-9]{40}"/'], '', str_replace($email, '', $page));

    return [$response->getStatusCode(), $headers, $page];
}

test('無効の A のログインは、パスワードが正しくても、パスワードの誤りと未登録のメールアドレスと、応答・ヘッダー・画面が同じ', function () {
    User::factory()->deactivatedAgent()->createOne(['email' => 'saburo@example.com']);
    inactiveB();
    get('/login');

    $deactivated = inactiveFailure('10.0.0.1', 'saburo@example.com', 'password');

    expect($deactivated[0])->toBe(302)
        ->and($deactivated[2])->toContain(INACTIVE_FAILED)
        ->and($deactivated[2])->not->toContain('無効')
        ->and(inactiveFailure('10.0.0.2', 'saburo@example.com', 'wrong-password'))->toBe($deactivated)
        ->and(inactiveFailure('10.0.0.3', 'shiro@example.com', 'wrong-password'))->toBe($deactivated)
        ->and(inactiveFailure('10.0.0.4', 'nobody@example.com', 'password'))->toBe($deactivated);
});

test('無効の A のログインは、正しいパスワードでも、失敗と同じ待ち（Timebox）を最後まで取る', function () {
    User::factory()->deactivatedAgent()->createOne(['email' => 'saburo@example.com']);
    config(['auth.timebox_duration' => 400_000]);
    app('auth')->forgetGuards();

    foreach (['password', 'wrong-password'] as $password) {
        $start = hrtime(true);
        (new SessionClient)->post('/login', ['email' => 'saburo@example.com', 'password' => $password]);
        expect((hrtime(true) - $start) / 1e9)->toBeGreaterThanOrEqual(0.4);
    }
});

test('無効の A の正しいパスワードも失敗として数え、5回で1分待たされる', function () {
    $a = inactiveA();
    deactivateAgent($a);
    $client = new SessionClient('10.0.0.1');
    $credentials = ['email' => 'saburo@example.com', 'password' => 'password'];

    foreach (range(1, LoginRequest::MAX_ATTEMPTS) as $count) {
        $client->post('/login', $credentials)->assertRedirect('/login');
        // 5回目で、回数は待ちに置き換わる
        expect(app(RateLimiter::class)->attempts(LoginRequest::throttleKey('saburo@example.com', '10.0.0.1')))->toBe($count === LoginRequest::MAX_ATTEMPTS ? 0 : $count);
        $client->get('/login')->assertSee(INACTIVE_FAILED);
    }
    activateAgent($a);

    $client->post('/login', $credentials)->assertRedirect('/login');
    $client->get('/login')->assertSee('ログインの失敗が続いたため、しばらくログインできません。');
    travel(1)->minute();
    $client->post('/login', $credentials)->assertRedirect('/');
});

test('A を無効にしても、B・オーナー・エンジニア・クライアント担当者は、画面を続けて使え、ログインし直せる', function (string $who, string $entry) {
    $a = inactiveA();
    match ($who) {
        'shiro' => inactiveB(),
        'owner' => User::factory()->owner()->createOne(['email' => 'owner@example.com']),
        'engineer' => User::factory()->engineer()->createOne(['email' => 'engineer@example.com']),
        'contact' => ClientContact::factory()->for(User::factory()->clientContact()->state(['email' => 'contact@example.com']))->createOne(),
        'none' => User::factory()->clientContact()->createOne(['email' => 'none@example.com']),
        default => throw new RuntimeException("知らない人: {$who}"),
    };
    $client = inactiveLogin("{$who}@example.com");
    $client->get($entry)->assertOk();

    deactivateAgent($a);

    $client->get($entry)->assertOk();
    inactiveLogin("{$who}@example.com", '10.0.0.2')->get($entry)->assertOk();
})->with([['shiro', '/agent'], ['owner', '/agent'], ['engineer', '/engineer'], ['contact', '/client'], ['none', '/client']]);

test('エージェント用のルートの Livewire の更新の通信は、無効にした後は 401 で、セッションも捨てる。Livewire に登録しないと通る（登録を確かめている対照）', function (bool $registered) {
    $a = inactiveA();
    $payload = LivewireProbe::incrementPayload(LivewireProbe::snapshotOnRouteLike('agent.dashboard', $a));
    $client = inactiveLogin('saburo@example.com');
    $client->postJson(EndpointResolver::updatePath(), $payload, ['X-Livewire' => 'true'])->assertOk();
    $session = $client->sessionId();
    // 同じルートの続きの更新では、かけ直しを省く覚えが残る。本番では要求ごとに消える
    Livewire::flushState();
    deactivateAgent($a);

    $original = Livewire::getPersistentMiddleware();
    if (! $registered) {
        Livewire::setPersistentMiddleware(array_values(array_filter($original, fn (mixed $middleware): bool => $middleware !== EnsureContactIsActive::class)));
    }
    try {
        $response = $client->postJson(EndpointResolver::updatePath(), $payload, ['X-Livewire' => 'true']);
    } finally {
        Livewire::setPersistentMiddleware($original);
    }

    if (! $registered) {
        $response->assertOk();
        expect($client->sessionId())->toBe($session);

        return;
    }
    $response->assertUnauthorized()->assertDontSee('無効');
    expect($client->sessionId())->not->toBe($session)
        ->and(app('session.store')->getHandler()->read($session))->toBe('');
    activateAgent($a);
    expect($client->isAuthenticated())->toBeFalse();
})->with(['登録あり' => true, '登録なし' => false]);

test('JSON を求める要求も、無効の A には、未ログインと同じ 401 で、データを返さず、セッションを捨てる', function (string $method, string $path) {
    $a = inactiveA();
    Client::factory()->createOne(['name' => '株式会社見本']);
    $client = inactiveLogin('saburo@example.com');
    withHeader('Accept', 'application/json');
    $send = fn (SessionClient $client): TestResponse => $method === 'GET' ? $client->get($path) : $client->post($path, ['name' => '新しい会社', 'address' => '', 'notes' => '']);
    $session = $client->sessionId();
    deactivateAgent($a);
    $clients = inactiveRows('clients');

    $response = $send($client)->assertUnauthorized()->assertDontSee('見本')->assertDontSee('無効')->assertDontSee('is_active');

    expect($response->getContent())->toBe($send(new SessionClient('10.0.0.2'))->assertUnauthorized()->getContent())
        ->and($client->sessionId())->not->toBe($session)
        ->and(app('session.store')->getHandler()->read($session))->toBe('')
        ->and(inactiveRows('clients'))->toBe($clients);
    activateAgent($a);
    expect($client->isAuthenticated())->toBeFalse();
})->with([['GET', '/agent/clients'], ['GET', '/agent/clients/999999'], ['POST', '/agent/clients'], ['GET', '/owner/agents']]);

test('本番で is_active を取り出していない（null になる）と、エージェントは有効な人でも無効と扱い、ほかのロールは止めない', function (UserRole $role) {
    $user = User::factory()->createOne(['role' => $role]);
    $partial = User::query()->select(['id', 'role'])->findOrFail($user->id);

    expect(ProductionBoot::run(fn (): array => [$partial->is_active, $partial->isDeactivated()]))->toBe([null, $role === UserRole::Agent])
        ->and($user->refresh()->isDeactivated())->toBeFalse();
})->with(UserRole::cases());

test('無効かは、DB が数を文字列で返す構成でも判定でき、作ったばかりのエージェントは有効', function () {
    $agent = fn (mixed $value): User => (new User)->setRawAttributes(['role' => 'agent', 'is_active' => $value]);

    expect($agent('0')->isDeactivated())->toBeTrue()
        ->and($agent(0)->isDeactivated())->toBeTrue()
        ->and($agent(null)->isDeactivated())->toBeTrue()
        ->and($agent('1')->isDeactivated())->toBeFalse()
        ->and($agent(1)->isDeactivated())->toBeFalse()
        ->and(User::factory()->agent()->createOne()->isDeactivated())->toBeFalse();
});

test('エージェントとオーナーのどのルートでも、認証・セッションの確認・無効の判定・ロールの制限・モデルの結び付けが、この順にかかる', function () {
    $router = app('router');
    $expected = [Authenticate::class, AuthenticateSession::class, EnsureContactIsActive::class, EnsureUserHasRole::class, SubstituteBindings::class];
    $checked = 0;
    foreach ($router->getRoutes()->getRoutes() as $route) {
        if (preg_match('#^(agent|owner)(/|$)#', $route->uri()) !== 1) {
            continue;
        }
        $checked++;
        $order = array_values(array_intersect(array_map(fn (string $name): string => explode(':', $name, 2)[0], array_filter($router->gatherRouteMiddleware($route), 'is_string')), $expected));
        expect($order)->toBe($expected, RouteAccess::key($route));
    }

    expect($checked)->toBeGreaterThan(60);
});

test('一括代入に is_active を渡すと例外になり、招待と登録の要求に is_active=0 を足しても、登録した人は有効になる', function () {
    $a = inactiveA();
    expect(fn () => $a->fill(['is_active' => false]))->toThrow(MassAssignmentException::class);
    ProductionBoot::run(fn () => $a->fill(['is_active' => false])->save());
    expect($a->refresh()->isDeactivated())->toBeFalse();

    actingAs(User::factory()->owner()->createOne());
    $form = '/owner/agents/invitations/create';
    $issued = post($form, ['name' => '佐藤 次郎', 'email' => 'jiro@example.com', 'is_active' => '0', ...InviteForm::key(get($form))])->assertOk();
    expect(preg_match('~>http[^<\s]*(/invitations/[^<\s]+)</p>~', (string) $issued->getContent(), $link))->toBe(1);
    $guest = new SessionClient('10.0.0.2');
    $guest->post($link[1] ?? '', [...INACTIVE_REGISTRATION, 'is_active' => '0'])->assertRedirect('/login');

    expect(User::query()->where('email', 'jiro@example.com')->sole()->isDeactivated())->toBeFalse();
    $guest->post('/login', ['email' => 'jiro@example.com', 'password' => INACTIVE_REGISTRATION['password']])->assertRedirect('/');
});

test('無効にする・有効に戻す操作を2回続けて送っても、500 にならず、送った操作のとおりになる', function () {
    $a = inactiveA();
    actingAs(User::factory()->owner()->createOne());

    foreach ([1, 2] as $time) {
        post(inactivePath($a))->assertRedirect(INACTIVE_LIST)->assertSessionHasNoErrors();
        expect($a->refresh()->isDeactivated())->toBeTrue("{$time} 回目");
    }
    foreach ([1, 2] as $time) {
        delete(inactivePath($a))->assertRedirect(INACTIVE_LIST)->assertSessionHasNoErrors();
        expect($a->refresh()->isDeactivated())->toBeFalse("{$time} 回目");
    }
});

test('A を読んだ後、ロックの前に別の操作が済んでも、後の操作のとおりになる。操作は、行を主キーでロックしてから書く', function (bool $isActive) {
    $a = inactiveA();
    $isActive ? deactivateAgent($a) : activateAgent($a);
    actingAs(User::factory()->owner()->createOne());
    $sql = [];
    $isDone = false;
    Event::listen(TransactionBeginning::class, function () use (&$isDone, &$sql, $a, $isActive): void {
        if (! $isDone) {
            $isDone = true;
            app(ChangeAgentActivation::class)->handle($a, $isActive);
            $sql = [];
        }
    });
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    ($isActive ? delete(inactivePath($a)) : post(inactivePath($a)))->assertRedirect(INACTIVE_LIST);

    expect($isDone)->toBeTrue()
        ->and($a->refresh()->isDeactivated())->toBe(! $isActive)
        ->and($sql[0] ?? '')->toContain('from `users` where `users`.`id` = ?')->toEndWith('for update');
})->with(['無効にする' => false, '有効に戻す' => true]);

test('有効なエージェントが A だけでも無効にでき、オーナーは、クライアントの登録・稼働報告の確認・見込みの担当の保存を続けられる', function () {
    $a = inactiveA();
    $report = WorkReport::factory()->for(Contract::factory()->createOne(['start_date' => '2026-10-01', 'end_date' => '2027-06-30']))->createOne(['target_month' => '2027-02-01']);
    $lead = EngineerLead::factory()->createOne();
    $owner = inactiveOwner();

    $owner->post(inactivePath($a))->assertRedirect(INACTIVE_LIST);
    expect(User::query()->where('role', UserRole::Agent)->get()->every(fn (User $user): bool => $user->isDeactivated()))->toBeTrue();

    $owner->post('/agent/clients', ['name' => '新しい会社', 'address' => '', 'notes' => ''])->assertRedirect();
    expect(Client::query()->where('name', '新しい会社')->exists())->toBeTrue();
    $confirm = "/agent/work-reports/{$report->id}/confirm";
    $owner->post($confirm, inactiveHidden($owner->get("/agent/contracts/{$report->contract_id}/work-reports/2027-02"), $confirm))->assertRedirect();
    expect($report->refresh()->status)->toBe(WorkReportStatus::Confirmed);
    $ownerId = User::query()->where('role', UserRole::Owner)->sole()->id;
    $owner->post("/agent/engineer-leads/{$lead->id}/assignee", ['_method' => 'PUT', 'assigned_agent_id' => (string) $ownerId])->assertRedirect("/agent/engineer-leads/{$lead->id}");
    expect($lead->refresh()->assigned_agent_id)->toBe($ownerId);
});

// 値を直に変えたとき。再設定の画面を通したときは、次のテスト
test('無効の間にパスワードが変わっても、新しいパスワードでログインできない。有効に戻すと、新しいパスワードで入れ、古いパスワードでは入れない', function () {
    $a = inactiveA();
    deactivateAgent($a);
    $a->refresh()->forceFill(['password' => 'atarashii-aikotoba'])->save();
    $client = new SessionClient('10.0.0.1');

    foreach (['atarashii-aikotoba', 'password'] as $password) {
        $client->post('/login', ['email' => 'saburo@example.com', 'password' => $password])->assertRedirect('/login');
    }
    activateAgent($a);
    $client->post('/login', ['email' => 'saburo@example.com', 'password' => 'password'])->assertRedirect('/login');
    expect($client->isAuthenticated())->toBeFalse();
    $client->post('/login', ['email' => 'saburo@example.com', 'password' => 'atarashii-aikotoba'])->assertRedirect('/');
});

test('[U3-2] 無効の間に再設定の画面で決め直しても、有効には戻らず、ログインの応答はパスワード違いと同じ。有効に戻すと、新しいパスワードで入れ、前のパスワードでは入れない', function (UserRole $role) {
    $user = User::factory()->createOne(['name' => '高橋 三郎', 'email' => 'saburo@example.com', 'role' => $role]);
    $contact = $role === UserRole::ClientContact ? ClientContact::factory()->for($user)->createOne()->refresh() : null;
    $change = fn (bool $isActive) => match (true) {
        $contact === null => app(ChangeAgentActivation::class)->handle($user, $isActive),
        $isActive => app(ActivateClientContact::class)->handle($contact),
        default => app(DeactivateClientContact::class)->handle($contact),
    };
    $change(false);
    $before = $user->refresh()->password;

    // 端末で出したリンクを開き、画面のフォームのとおりに送る
    $client = new SessionClient('10.0.0.1');
    $path = ResetLink::path('saburo@example.com');
    $html = (string) $client->get($path)->assertOk()->assertDontSee('無効')->getContent();
    expect($html)->toContain('action="'.url($path).'"')->toContain('name="email"')->toContain('name="password"')->toContain('name="password_confirmation"');
    $client->post($path, ['email' => 'saburo@example.com', 'password' => 'atarashii-aikotoba', 'password_confirmation' => 'atarashii-aikotoba'])->assertRedirect('/login');
    $client->get('/login')->assertOk()->assertSee('パスワードを決め直しました。')->assertDontSee('無効');
    expect($user->refresh()->password)->not->toBe($before)
        ->and($user->isDeactivated())->toBeTrue()
        ->and($client->isAuthenticated())->toBeFalse();

    $failed = inactiveFailure('10.0.0.2', 'saburo@example.com', 'atarashii-aikotoba');
    expect($failed[0])->toBe(302)
        ->and($failed[2])->toContain(INACTIVE_FAILED)
        ->and($failed[2])->not->toContain('無効')
        ->and(inactiveFailure('10.0.0.3', 'saburo@example.com', 'wrong-password'))->toBe($failed)
        ->and(inactiveFailure('10.0.0.4', 'saburo@example.com', 'password'))->toBe($failed);

    $change(true);
    expect(inactiveFailure('10.0.0.5', 'saburo@example.com', 'password'))->toBe($failed);
    $entry = $contact === null ? '/agent' : '/client';
    $loggedIn = inactiveLogin('saburo@example.com', '10.0.0.6', 'atarashii-aikotoba');
    $loggedIn->get('/')->assertRedirect($entry);
    $loggedIn->get($entry)->assertOk();
})->with([UserRole::Agent, UserRole::ClientContact]);

test('[U3-1] ログインの後にパスワードが変わった無効の人は、無効の判定より先に、パスワードの確認で切れる。画面でも Livewire の更新の通信でも、users の行は変わらない', function (UserRole $role) {
    // 無効の判定が先だと、そのログアウトが users の remember_token を書き換える（auth.session は、そのブラウザのログインだけを切る）
    $user = User::factory()->createOne(['email' => 'saburo@example.com', 'role' => $role, 'remember_token' => 'inactive-token']);
    $contact = $role === UserRole::ClientContact ? ClientContact::factory()->for($user)->createOne()->refresh() : null;
    [$route, $entry] = $contact === null ? ['agent.dashboard', '/agent'] : ['client.dashboard', '/client'];
    $payload = LivewireProbe::incrementPayload(LivewireProbe::snapshotOnRouteLike($route, $user->refresh()));
    $update = fn (SessionClient $client): TestResponse => $client->postJson(EndpointResolver::updatePath(), $payload, ['X-Livewire' => 'true']);
    [$opening, $updating] = [inactiveLogin('saburo@example.com'), inactiveLogin('saburo@example.com', '10.0.0.2')];
    $opening->get($entry)->assertOk();
    $update($updating)->assertOk();
    Livewire::flushState();

    $contact === null ? deactivateAgent($user) : app(DeactivateClientContact::class)->handle($contact);
    (new SessionClient('10.0.0.3'))->post(ResetLink::path('saburo@example.com'), ['email' => 'saburo@example.com', 'password' => 'atarashii-aikotoba', 'password_confirmation' => 'atarashii-aikotoba'])->assertRedirect('/login');
    $user->refresh()->forceFill(['remember_token' => 'inactive-token'])->save();
    $before = inactiveRows('users');

    $opening->get($entry)->assertRedirect('/login');
    $update($updating)->assertUnauthorized();
    expect(inactiveRows('users'))->toBe($before);
    foreach ([$opening, $updating] as $client) {
        expect($client->isAuthenticated())->toBeFalse();
    }
})->with([UserRole::Agent, UserRole::ClientContact]);

test('A が確認・差戻しした履歴と、書いた・消した面談メモには、無効にした後も氏名だけが出て、A の面談メモの本文を消せるのはオーナーだけになる', function () {
    $a = inactiveA();
    $b = inactiveB();
    $contract = Contract::factory()->createOne(['start_date' => '2026-10-01', 'end_date' => '2027-06-30']);
    foreach (['2027-01-01' => WorkReportEventType::Confirmed, '2027-02-01' => WorkReportEventType::Returned] as $month => $type) {
        $report = WorkReport::factory()->for($contract)->createOne(['target_month' => $month, 'status' => $type === WorkReportEventType::Confirmed ? WorkReportStatus::Confirmed : WorkReportStatus::Returned]);
        WorkReportEvent::factory()->for($report)->createOne(['type' => $type, 'acted_by_user_id' => $a->id, 'comment' => $type === WorkReportEventType::Returned ? '合計を確かめてください' : null]);
    }
    $lead = EngineerLead::factory()->createOne();
    $note = InterviewNote::factory()->for($lead)->for($a, 'author')->createOne(['content' => '設計の経験が長い']);
    InterviewNote::factory()->for($lead)->for($b, 'author')->erased()->createOne(['erased_by_user_id' => $a->id]);
    $tables = ['work_reports', 'work_report_events', 'interview_notes', 'engineer_leads'];
    $before = inactiveRows(...$tables);

    deactivateAgent($a);

    expect(inactiveRows(...$tables))->toBe($before);
    actingAs($b);
    foreach (['2027-01', '2027-02'] as $month) {
        get("/agent/contracts/{$contract->id}/work-reports/{$month}")->assertOk()->assertSee('高橋 三郎')->assertDontSee('（無効）');
    }
    $detail = "/agent/engineer-leads/{$lead->id}";
    $html = (string) get($detail)->assertOk()->assertSee('設計の経験が長い')->assertSee('高橋 三郎が')->assertDontSee('（無効）')->getContent();
    expect(substr_count($html, '高橋 三郎'))->toBeGreaterThanOrEqual(2);
    $erasure = "{$detail}/interview-notes/{$note->id}/erasure";
    delete($erasure)->assertForbidden();
    expect($note->refresh()->isErased())->toBeFalse();

    actingAs(User::factory()->owner()->createOne());
    delete($erasure)->assertRedirect($detail);
    expect($note->refresh()->isErased())->toBeTrue();
});

test('無効の A と同じメールアドレスの招待は、有効な人と同じ文で断られ、招待は増えない。無効であることは出ない', function () {
    $a = inactiveA();
    $client = Client::factory()->createOne();
    $invites = [
        fn () => app(InviteAgent::class)->handle('別の人', 'SABURO@example.com'),
        fn () => app(InviteEngineer::class)->handle('別の人', 'saburo@example.com'),
        fn () => app(InviteClientContact::class)->handle($client, '別の人', 'saburo@example.com'),
    ];
    $refusals = fn (): array => array_map(function (Closure $invite): string {
        try {
            $invite();
        } catch (InvitationRefusedException $refused) {
            return $refused->getMessage();
        }

        return '招待できた';
    }, $invites);
    $before = $refusals();
    deactivateAgent($a);
    expect($refusals())->toBe($before)
        ->and($before)->not->toContain('招待できた');

    foreach ([
        ['/owner/agents/invitations/create', User::factory()->owner()->createOne()],
        ['/agent/engineers/invitations/create', $b = inactiveB()],
        ["/agent/clients/{$client->id}/contacts/invitations/create", $b],
    ] as [$form, $user]) {
        actingAs($user);
        post($form, ['name' => '別の人', 'email' => 'saburo@example.com', ...InviteForm::key(get($form))])->assertRedirect($form);
        get($form)->assertOk()->assertSee('既に登録されています')->assertDontSee('無効');
    }
    expect(Invitation::query()->count())->toBe(0)
        ->and(ClientContact::query()->count())->toBe(0);
});

test('A が前に出したエンジニアの登録リンクは、A を無効にした後も使え、無効にした後の画面に、リンクは止まらないことと、招待中の人を確かめる場所が出る', function () {
    $a = inactiveA();
    $form = '/agent/engineers/invitations/create';
    $client = inactiveLogin('saburo@example.com');
    $issued = $client->post($form, ['name' => '佐藤 次郎', 'email' => 'jiro@example.com', ...InviteForm::key($client->get($form))])->assertOk();
    expect(preg_match('~>http[^<\s]*(/invitations/[^<\s]+)</p>~', (string) $issued->getContent(), $link))->toBe(1);
    $owner = inactiveOwner();

    $owner->post(inactivePath($a))->assertRedirect(INACTIVE_LIST);

    $owner->get(INACTIVE_LIST)->assertOk()->assertSee('この人が渡した登録リンクは止まりません。')
        ->assertSeeInOrder(['エンジニアの一覧', 'クライアントの詳細', 'エージェントの一覧の「招待中」']);
    (new SessionClient('10.0.0.2'))->post($link[1] ?? '', INACTIVE_REGISTRATION)->assertRedirect('/login');
    expect(Engineer::query()->sole()->user()->sole()->email)->toBe('jiro@example.com');
});

test('一覧は、無効の人が混ざって人数が増えても問い合わせの数が変わらず、users を全列で読まない。招待中の人には、無効にする操作が出ない', function () {
    $owner = User::factory()->owner()->createOne();
    Invitation::factory()->forAgent()->createOne(['name' => '招待中の人']);
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 10] as $added) {
        User::factory()->agent()->count($added)->create();
        User::factory()->deactivatedAgent()->count($added)->create();
        actingAs(User::query()->findOrFail($owner->id));
        $count = 0;
        $html = (string) NarrowSelect::assertNarrow(fn () => get(INACTIVE_LIST)->assertOk(), ['users'])->getContent();
        $counts[] = $count;
    }

    expect($counts[1])->toBe($counts[0])
        ->and(substr_count($html, '/deactivation"'))->toBe(22)
        ->and(substr_count(inactiveRegistered($html), '/deactivation"'))->toBe(22)
        ->and(substr_count($html, '>無効</dd>'))->toBe(11)
        ->and($html)->not->toContain('無効にする（招待中の人）');
});

test('<b> と " を含む氏名が、操作のボタンの名前でも、文字として出る', function () {
    $name = '<b>三郎</b> "引用"';
    User::factory()->agent()->createOne(['name' => $name]);
    User::factory()->deactivatedAgent()->createOne(['name' => $name]);
    actingAs(User::factory()->owner()->createOne());

    $html = (string) get(INACTIVE_LIST)->assertOk()->assertDontSee('<b>', false)->getContent();
    expect($html)->toContain('aria-label="'.e("無効にする（{$name}）").'"')->toContain('aria-label="'.e("有効に戻す（{$name}）").'"');
});
