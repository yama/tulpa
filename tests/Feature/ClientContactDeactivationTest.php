<?php

use App\Actions\ActivateClientContact;
use App\Actions\DeactivateClientContact;
use App\Actions\InvitationRules;
use App\Actions\InviteClientContact;
use App\Actions\RegisterInvitedClientContact;
use App\Actions\ReinviteClientContact;
use App\Actions\ReissueInvitation;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Enums\WorkReportEventType;
use App\Enums\WorkReportStatus;
use App\Exceptions\UnusableInvitationException;
use App\Http\Middleware\EnsureContactIsActive;
use App\Http\Requests\LoginRequest;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\InviteForm;
use Tests\Support\LivewireProbe;
use Tests\Support\NarrowSelect;
use Tests\Support\SessionClient;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travel;
use function Pest\Laravel\travelTo;

// クライアント担当者を無効にする・有効に戻すことと、無効の人がログインも操作もできないこと（ExecPlan 024 U3。access-control-and-roles.md「6.8」、
// open-questions.md「2.10」）。かけ忘れの検査は RouteAccessTest、ログインの規則の全体は LoginTest、適用と取り消しは ContactActiveMigrationTest。
// P と Q は会社 X、R は会社 Y の登録済みの担当者。会社 X の案件に、エンジニア E の提出済みの2026年12月の報告がある

uses(RefreshDatabase::class);

const STOPPED_TOKEN = 'StopStopStopStopStopStopStopStopStopStop';

const STOPPED_REGISTRATION = ['name' => '鈴木 一郎', 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba'];

const STOPPED_COMMENT = '合計を確かめてください';

const STOPPED_FAILED = 'メールアドレスかパスワードが正しくありません。';

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', 'Asia/Tokyo')));

/**
 * 登録済みの担当者の行。ログインのメールアドレスは {$name}@example.com、パスワードは 'password'
 */
function stoppedContact(Client $client, string $name = 'p'): ClientContact
{
    $user = User::factory()->clientContact()->createOne(['name' => "担当者{$name}", 'email' => "{$name}@example.com"]);

    return ClientContact::factory()->for($client)->for($user)->createOne(['name' => "担当者{$name}", 'email' => "{$name}@example.com"])->refresh();
}

/**
 * 招待中の鈴木 一郎（リンクの値は STOPPED_TOKEN）
 */
function stoppedInvited(?Client $client = null): ClientContact
{
    $contact = ClientContact::factory()->for($client ?? Client::factory()->createOne())->createOne(['name' => '鈴木 一郎', 'email' => 'ichiro@example.com']);
    Invitation::factory()->forContact($contact)->withToken(STOPPED_TOKEN)->createOne();

    return $contact->refresh();
}

function stoppedReport(Client $client, string $month = '2026-12-01'): WorkReport
{
    $contract = Contract::factory()->for(Project::factory()->for($client)->createOne(['title' => '案件A']))
        ->for(Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => 'エンジニアE'])))
        ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2026-10-01', 'end_date' => '2027-03-31']);

    return WorkReport::factory()->for($contract)->createOne(['target_month' => $month, 'total_minutes' => 600, 'submitted_at' => '2027-01-04 09:30:00']);
}

/**
 * ログインした利用者（クッキーだけでつなぐ）
 */
function stoppedLogin(string $email, string $ip = '10.0.0.1'): SessionClient
{
    $client = new SessionClient($ip);
    $client->post('/login', ['email' => $email, 'password' => 'password'])->assertRedirect('/');

    return $client;
}

function stoppedPath(ClientContact|int $contact): string
{
    return '/agent/client-contacts/'.($contact instanceof ClientContact ? $contact->id : $contact).'/deactivation';
}

function stoppedPage(ClientContact $contact): string
{
    return "/agent/clients/{$contact->client_id}";
}

/**
 * 画面の、その送り先のフォームの隠し欄（_token を除く）
 *
 * @param  TestResponse<Response>  $page
 * @return array<string, string>
 */
function stoppedHidden(TestResponse $page, string $path): array
{
    expect(preg_match('~action="[^"]*'.preg_quote($path, '~').'"[^>]*>(.*?)</form>~s', (string) $page->assertOk()->getContent(), $form))->toBe(1)
        ->and(preg_match_all('/<input type="hidden" name="((?!_token)[^"]+)" value="([^"]*)"/', $form[1] ?? '', $hidden))->toBeGreaterThan(0);

    return array_combine($hidden[1], $hidden[2]);
}

/**
 * 表の行のすべて（変わっていないことを見る）
 */
function stoppedRows(string ...$tables): string
{
    return json_encode(array_map(fn (string $table) => DB::table($table)->orderBy('id')->get(), $tables), JSON_THROW_ON_ERROR);
}

/**
 * 最初のトランザクションが始まった直後（ロックの前）に1回だけ割り込む
 */
function stoppedInterrupt(Closure $action): void
{
    $done = false;
    Event::listen(TransactionBeginning::class, function () use (&$done, $action): void {
        if (! $done) {
            $done = true;
            $action();
        }
    });
}

test('正常系の通し: P が登録して差し戻した後に無効にすると、P はログイン画面へ戻り、ログインできない。有効に戻すと、同じパスワードで前と同じ報告が見える', function () {
    $contact = stoppedInvited();
    $report = stoppedReport($contact->client()->sole());
    $p = new SessionClient('10.0.0.2');
    $p->post('/invitations/'.STOPPED_TOKEN, STOPPED_REGISTRATION)->assertRedirect('/login');
    $credentials = ['email' => 'ichiro@example.com', 'password' => STOPPED_REGISTRATION['password']];
    $p->post('/login', $credentials)->assertRedirect('/');
    $return = "/client/work-reports/{$report->id}/return";
    $p->post($return, [...stoppedHidden($p->get("/client/work-reports/{$report->id}"), $return), 'comment' => STOPPED_COMMENT])->assertRedirect();
    expect($report->refresh()->status)->toBe(WorkReportStatus::Returned);

    travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Tokyo'));
    $p->post('/login', $credentials)->assertRedirect('/');
    $agent = stoppedLogin(User::factory()->agent()->createOne()->email);
    $html = (string) $agent->get(stoppedPage($contact))->assertOk()->assertSeeInOrder(['鈴木 一郎', '利用中', '無効にする'])->assertDontSee('有効に戻す（')->getContent();
    expect($html)->toContain('action="'.url(stoppedPath($contact)).'"')->toContain('aria-label="無効にする（鈴木 一郎）"');
    $agent->post(stoppedPath($contact))->assertRedirect(stoppedPage($contact));
    $agent->get(stoppedPage($contact))->assertOk()->assertSee('担当者を無効にしました。')->assertSee('aria-label="有効に戻す（鈴木 一郎）"', false)
        ->assertSee('>無効</dd>', false)->assertDontSee('利用中');

    $p->get('/client')->assertRedirect('/login');
    $p->get('/login')->assertOk()->assertDontSee('無効');
    $p->post('/login', $credentials)->assertRedirect('/login');
    $p->get('/login')->assertSee(STOPPED_FAILED);
    expect($p->isAuthenticated())->toBeFalse();

    $agent->post(stoppedPath($contact), ['_method' => 'DELETE'])->assertRedirect(stoppedPage($contact));
    $agent->get(stoppedPage($contact))->assertSee('担当者を有効に戻しました。前と同じパスワードでログインできます。')->assertSee('利用中');
    $p->post('/login', $credentials)->assertRedirect('/');
    $p->get('/client')->assertOk()->assertSee('エンジニアE')->assertSee('2026年12月');
    $p->get("/client/work-reports/{$report->id}")->assertOk()->assertSee(STOPPED_COMMENT);
});

test('ログイン中に無効になった P は、どのルートでもログイン画面へ移る。報告と履歴は変わらず、有効に戻しても、そのセッションではログイン中にならない', function (string $method, string $path) {
    $contact = stoppedContact(Client::factory()->createOne());
    $report = stoppedReport($contact->client()->sole());
    $p = stoppedLogin('p@example.com');
    $p->get('/client')->assertOk();
    $before = $p->sessionId();
    $rows = stoppedRows('work_reports', 'work_report_events');
    app(DeactivateClientContact::class)->handle($contact);

    $path = str_replace('{id}', (string) $report->id, $path);
    $method === 'GET' ? $p->get($path)->assertRedirect('/login') : $p->post($path, ['comment' => STOPPED_COMMENT])->assertRedirect('/login');

    expect(stoppedRows('work_reports', 'work_report_events'))->toBe($rows)
        ->and($p->sessionId())->not->toBe($before)
        ->and($p->storedSession())->not->toContain('login_web');
    app(ActivateClientContact::class)->handle($contact);
    // 新しいセッションでも、捨てられた前のセッションの ID でも、ログイン中でない
    expect($p->isAuthenticated())->toBeFalse()
        ->and(app('session.store')->getHandler()->read($before))->toBe('');
    $p->get('/client')->assertRedirect('/login');
})->with([
    ['GET', '/'],
    ['GET', '/client'],
    ['GET', '/client/work-reports/{id}'],
    ['GET', '/client/work-reports/999999'],
    ['POST', '/client/work-reports/{id}/confirm'],
    ['POST', '/client/work-reports/{id}/return'],
    ['POST', '/logout'],
    // ほかのロールの画面も、403 でなくログイン画面へ
    ['GET', '/agent'],
    ['GET', '/engineer'],
]);

test('ログイン中に無効になった P がログイン画面か登録リンクを開いても、転送は繰り返されず、2回でログイン画面に着く', function (string $path) {
    $contact = stoppedContact(Client::factory()->createOne());
    $p = stoppedLogin('p@example.com');
    app(DeactivateClientContact::class)->handle($contact);

    $p->get($path)->assertRedirect('/');
    $p->get('/')->assertRedirect('/login');
    $p->get('/login')->assertOk()->assertDontSee('無効');
})->with(['/login', '/invitations/'.STOPPED_TOKEN]);

/**
 * ログインの失敗の応答と、続けて開いた画面から、毎回変わる値と入力したメールアドレスを除いたもの
 *
 * @return array{int, array<string, mixed>, string}
 */
function stoppedFailure(SessionClient $client, string $email, string $password): array
{
    $response = $client->post('/login', ['email' => $email, 'password' => $password]);
    $headers = $response->headers->all();
    $headers['set-cookie'] = array_map(fn (mixed $cookie): string => explode('=', is_string($cookie) ? $cookie : '')[0], $headers['set-cookie'] ?? []);
    unset($headers['date']);
    $page = (string) $client->get('/login')->getContent();
    $page = (string) preg_replace(['/data-csrf="[^"]*"/', '/name="_token" value="[^"]*"/', '/content="[A-Za-z0-9]{40}"/'], '', str_replace($email, '', $page));

    return [$response->getStatusCode(), $headers, $page];
}

test('無効の P のログインは、パスワードが正しくても、パスワードの誤りと未登録のメールアドレスと、応答・ヘッダー・画面が同じで、認証の保存も変わらない', function () {
    ClientContact::factory()->for(User::factory()->clientContact()->state(['email' => 'p@example.com']))->deactivated()->createOne();
    User::factory()->clientContact()->createOne(['email' => 'q@example.com']);
    get('/login');

    $deactivated = stoppedFailure(new SessionClient('10.0.0.1'), 'p@example.com', 'password');

    expect($deactivated[0])->toBe(302)
        ->and($deactivated[2])->toContain(STOPPED_FAILED)
        ->and($deactivated[2])->not->toContain('無効')
        ->and(stoppedFailure(new SessionClient('10.0.0.2'), 'p@example.com', 'wrong-password'))->toBe($deactivated)
        ->and(stoppedFailure(new SessionClient('10.0.0.3'), 'q@example.com', 'wrong-password'))->toBe($deactivated)
        ->and(stoppedFailure(new SessionClient('10.0.0.4'), 'n@example.com', 'password'))->toBe($deactivated);
});

test('無効の P のログインは、正しいパスワードでも、失敗と同じ待ち（Timebox）を最後まで取る。早く返ると、パスワードが合っていることが分かる', function () {
    ClientContact::factory()->for(User::factory()->clientContact()->state(['email' => 'p@example.com']))->deactivated()->createOne();
    config(['auth.timebox_duration' => 400_000]);
    app('auth')->forgetGuards();
    $seconds = function (string $email, string $password): float {
        $start = hrtime(true);
        (new SessionClient)->post('/login', ['email' => $email, 'password' => $password]);

        return (hrtime(true) - $start) / 1e9;
    };

    expect($seconds('p@example.com', 'password'))->toBeGreaterThanOrEqual(0.4)
        ->and($seconds('p@example.com', 'wrong-password'))->toBeGreaterThanOrEqual(0.4);
});

test('無効の P の正しいパスワードも失敗として数え、5回で1分待たされる。有効に戻しても待ちは残り、1分たつとログインできる', function () {
    $contact = stoppedContact(Client::factory()->createOne());
    app(DeactivateClientContact::class)->handle($contact);
    $p = new SessionClient('10.0.0.1');
    $key = LoginRequest::throttleKey('p@example.com', '10.0.0.1');

    foreach (range(1, LoginRequest::MAX_ATTEMPTS) as $count) {
        $p->post('/login', ['email' => 'p@example.com', 'password' => 'password'])->assertRedirect('/login');
        // 5回目で、回数は待ちに置き換わる
        expect(app(RateLimiter::class)->attempts($key))->toBe($count === LoginRequest::MAX_ATTEMPTS ? 0 : $count);
        $p->get('/login')->assertSee(STOPPED_FAILED);
    }
    app(ActivateClientContact::class)->handle($contact);

    $p->post('/login', ['email' => 'p@example.com', 'password' => 'password'])->assertRedirect('/login');
    $p->get('/login')->assertSee('ログインの失敗が続いたため、しばらくログインできません。');
    travel(1)->minute();
    $p->post('/login', ['email' => 'p@example.com', 'password' => 'password'])->assertRedirect('/');
});

test('Q・R・オーナー・エージェント・エンジニアと、ClientContact の無い担当者は、P を無効にしてもログインを続けられ、ログインし直せる', function (string $who) {
    $x = Client::factory()->createOne();
    $contact = stoppedContact($x);
    stoppedReport($x);
    match ($who) {
        'q' => stoppedContact($x, 'q'),
        'r' => stoppedContact(Client::factory()->createOne(), 'r'),
        'owner' => User::factory()->owner()->createOne(['email' => 'owner@example.com']),
        'agent' => User::factory()->agent()->createOne(['email' => 'agent@example.com']),
        'engineer' => User::factory()->engineer()->createOne(['email' => 'engineer@example.com']),
        'none' => User::factory()->clientContact()->createOne(['email' => 'none@example.com']),
        default => throw new RuntimeException("知らない人: {$who}"),
    };
    $entry = match ($who) {
        'owner', 'agent' => '/agent',
        'engineer' => '/engineer',
        default => '/client',
    };
    $open = function (SessionClient $client) use ($entry, $who): void {
        $page = $client->get($entry)->assertOk();
        // 空の一覧も、前と同じに出る
        $entry !== '/client' || ($who === 'q' ? $page->assertSee('エンジニアE') : $page->assertDontSee('エンジニアE'));
    };
    $client = stoppedLogin("{$who}@example.com");
    $open($client);

    app(DeactivateClientContact::class)->handle($contact);

    $open($client);
    $open(stoppedLogin("{$who}@example.com", '10.0.0.9'));
})->with(['q', 'r', 'owner', 'agent', 'engineer', 'none']);

test('無効の担当者の行に結ばれていても、担当者でないロールのログインと画面は止まらない', function (UserRole $role) {
    $user = User::factory()->createOne(['role' => $role, 'email' => 'other@example.com']);
    ClientContact::factory()->for($user)->deactivated()->createOne();

    $client = stoppedLogin('other@example.com');
    $client->get(route($role->homeRouteName()))->assertOk();
})->with([UserRole::Owner, UserRole::Agent, UserRole::Engineer]);

test('無効かの判定は、担当者のロールの要求でだけ、要る列だけを読む', function () {
    $contact = stoppedContact(Client::factory()->createOne());
    $asked = function (User $user, string $path): array {
        $sql = [];
        DB::listen(function (QueryExecuted $query) use (&$sql): void {
            $sql[] = $query->sql;
        });
        actingAs($user)->get($path)->assertOk();

        return array_values(preg_grep('/from `client_contacts`/', $sql) ?: []);
    };

    $user = $contact->user()->sole();
    expect($asked($user, '/client'))->toHaveCount(1)
        ->and($asked(User::factory()->agent()->createOne(), '/agent'))->toBe([])
        ->and($asked(User::factory()->engineer()->createOne(), '/engineer'))->toBe([]);
    NarrowSelect::assertNarrow(fn () => actingAs($user)->get('/client')->assertOk(), ['client_contacts']);
});

test('担当者用のルートの Livewire の更新の通信は、無効にした後は 401 で、セッションも捨てる。Livewire に登録しないと通る（登録を確かめている対照）', function (bool $registered) {
    $contact = stoppedContact(Client::factory()->createOne());
    $user = $contact->user()->sole();
    $payload = LivewireProbe::incrementPayload(LivewireProbe::snapshotOnRouteLike('client.dashboard', $user));
    // ここからは、フォームからログインした、クッキーでつながるセッションで送る
    $p = stoppedLogin('p@example.com');
    $p->postJson(EndpointResolver::updatePath(), $payload, ['X-Livewire' => 'true'])->assertOk();
    $before = $p->sessionId();
    // 同じルートの続きの更新では、かけ直しを省く覚えが残る。本番では要求ごとに消える
    Livewire::flushState();
    app(DeactivateClientContact::class)->handle($contact);

    $original = Livewire::getPersistentMiddleware();
    if (! $registered) {
        Livewire::setPersistentMiddleware(array_values(array_filter($original, fn (mixed $middleware): bool => $middleware !== EnsureContactIsActive::class)));
    }
    try {
        $response = $p->postJson(EndpointResolver::updatePath(), $payload, ['X-Livewire' => 'true']);
    } finally {
        Livewire::setPersistentMiddleware($original);
    }

    if (! $registered) {
        $response->assertOk();
        expect($p->sessionId())->toBe($before)
            ->and($p->storedSession())->toContain('login_web')
            ->and($p->isAuthenticated())->toBeTrue();

        return;
    }
    $response->assertUnauthorized()->assertDontSee('無効');
    expect($p->sessionId())->not->toBe($before)
        ->and($p->storedSession())->not->toContain('login_web')
        ->and(app('session.store')->getHandler()->read($before))->toBe('');
    app(ActivateClientContact::class)->handle($contact);
    // 有効に戻しても、新しいセッションではログイン中でない
    expect($p->isAuthenticated())->toBeFalse();
})->with(['登録あり' => true, '登録なし' => false]);

test('判定をかけ忘れたルートでも、無効の担当者には会社が無く、Policy も自社の報告を 404 にする', function () {
    $contact = stoppedContact(Client::factory()->createOne());
    $report = stoppedReport($contact->client()->sole());
    $status = fn (User $user, string $ability): ?int => Gate::forUser($user)->inspect($ability, WorkReport::query()->withClientNames()->findOrFail($report->id))->status();
    expect($contact->user()->sole()->contactClientId())->toBe($contact->client_id)
        ->and($status($contact->user()->sole(), 'viewSubmitted'))->toBeNull();

    app(DeactivateClientContact::class)->handle($contact);

    $user = $contact->user()->sole();
    expect($user->contactClientId())->toBeNull()
        ->and($status($user, 'viewSubmitted'))->toBe(404)
        ->and($status($user, 'review'))->toBe(404);
    Route::get('/forgotten', fn () => (string) json_encode(request()->user()?->contactClientId()))->middleware(['web', 'auth']);
    actingAs($user)->get('/forgotten')->assertOk()->assertSeeText('null');
});

test('P を無効にした後も、エージェントの履歴に P の氏名・日時・コメントが残り、Q には P のコメントが出て、E には P の氏名が出ない。確認済みの別の月も変わらない', function () {
    $x = Client::factory()->createOne();
    $contact = stoppedContact($x);
    stoppedContact($x, 'q');
    $report = stoppedReport($x);
    $contract = $report->contract()->sole();
    $user = $contact->user()->sole();
    $report->forceFill(['status' => WorkReportStatus::Returned])->save();
    WorkReportEvent::factory()->for($report)->createOne(['type' => WorkReportEventType::Returned, 'acted_by_user_id' => $user->id, 'comment' => STOPPED_COMMENT, 'occurred_at' => '2027-01-04 15:23:00']);
    $confirmed = WorkReport::factory()->for($contract)->createOne(['target_month' => '2026-11-01', 'total_minutes' => 300, 'submitted_at' => '2026-12-01 09:00:00', 'status' => WorkReportStatus::Confirmed]);
    WorkReportEvent::factory()->for($confirmed)->createOne(['type' => WorkReportEventType::Confirmed, 'acted_by_user_id' => $user->id, 'occurred_at' => '2026-12-02 11:00:00']);
    $tables = ['users', 'work_reports', 'work_report_events'];
    $before = stoppedRows(...$tables);

    app(DeactivateClientContact::class)->handle($contact);

    expect(stoppedRows(...$tables))->toBe($before);
    actingAs(User::factory()->agent()->createOne());
    get("/agent/contracts/{$contract->id}/work-reports/2026-12")->assertOk()->assertSee('担当者p')->assertSee(STOPPED_COMMENT)->assertSee('15:23');
    get("/agent/contracts/{$contract->id}/work-reports/2026-11")->assertOk()->assertSee('担当者p')->assertSee('確認済み');
    stoppedLogin('q@example.com')->get("/client/work-reports/{$report->id}")->assertOk()->assertSee(STOPPED_COMMENT)->assertDontSee('担当者p');
    actingAs($contract->engineer()->sole()->user()->sole())->get("/engineer/contracts/{$contract->id}/work-reports/2026-12")
        ->assertOk()->assertSee(STOPPED_COMMENT)->assertDontSee('担当者p');
});

test('会社の有効な担当者が1人もいなくなる無効化もでき、確認待ちの報告はエージェントが確認できる', function () {
    $contact = stoppedContact(Client::factory()->createOne());
    $report = stoppedReport($contact->client()->sole());
    $agent = stoppedLogin(User::factory()->agent()->createOne()->email);

    $agent->post(stoppedPath($contact))->assertRedirect(stoppedPage($contact));
    expect(ClientContact::query()->where('is_active', true)->count())->toBe(0);

    $confirm = "/agent/work-reports/{$report->id}/confirm";
    $page = $agent->get("/agent/contracts/{$report->contract_id}/work-reports/2026-12");
    $agent->post($confirm, stoppedHidden($page, $confirm))->assertRedirect();
    expect($report->refresh()->status)->toBe(WorkReportStatus::Confirmed);
});

test('招待中の人を無効にすると招待も消えてリンクは使えない。有効に戻すと「未招待」になり、前のリンクは使えないまま、招待し直して登録できる', function () {
    $contact = stoppedInvited();
    $other = Invitation::factory()->forContact(ClientContact::factory()->createOne(['client_id' => $contact->client_id]))->createOne();
    $agent = stoppedLogin(User::factory()->agent()->createOne()->email);
    $guest = new SessionClient('10.0.0.2');

    $agent->post(stoppedPath($contact))->assertRedirect(stoppedPage($contact));
    expect(Invitation::query()->sole()->id)->toBe($other->id);
    $agent->get(stoppedPage($contact))->assertSeeInOrder(['鈴木 一郎', '無効', '有効に戻す'])->assertDontSee('鈴木 一郎さんを招待する')->assertDontSee('再発行する（鈴木 一郎）');
    $guest->get('/invitations/'.STOPPED_TOKEN)->assertNotFound()->assertSee('この登録リンクは使えません');
    $guest->post('/invitations/'.STOPPED_TOKEN, STOPPED_REGISTRATION)->assertNotFound();

    $agent->post(stoppedPath($contact), ['_method' => 'DELETE'])->assertRedirect(stoppedPage($contact));
    $agent->get(stoppedPage($contact))->assertSee('担当者を有効に戻しました。登録してもらうには、招待してください。')->assertSeeInOrder(['鈴木 一郎', '未招待', '鈴木 一郎さんを招待する']);
    $guest->get('/invitations/'.STOPPED_TOKEN)->assertNotFound();

    $form = "/agent/client-contacts/{$contact->id}/invitations/create";
    $issued = $agent->post($form, ['name' => '鈴木 一郎', 'email' => 'ichiro@example.com', ...InviteForm::key($agent->get($form)->assertOk())])->assertOk();
    expect(preg_match('~>http[^<\s]*(/invitations/[^<\s]+)</p>~', (string) $issued->getContent(), $link))->toBe(1);
    $guest->post($link[1] ?? '', STOPPED_REGISTRATION)->assertRedirect('/login');
    expect($contact->refresh()->user_id)->not->toBeNull();
});

test('無効の人への招待と再発行、無効の担当者と同じメールアドレスの新しい招待は、理由を出して拒否し、何も変えない', function (string $operation, string $message) {
    $contact = stoppedInvited();
    $invitation = Invitation::query()->sole();
    $agent = stoppedLogin(User::factory()->agent()->createOne()->email);
    $new = "/agent/clients/{$contact->client_id}/contacts/invitations/create";
    $key = InviteForm::key($agent->get($new));
    app(DeactivateClientContact::class)->handle($contact);
    $before = stoppedRows('client_contacts', 'invitations');
    $input = ['name' => '鈴木 一郎', 'email' => 'ICHIRO@example.com', ...$key];

    [$response, $page] = match ($operation) {
        '招待' => [$agent->post("/agent/client-contacts/{$contact->id}/invitations/create", $input), stoppedPage($contact)],
        '再発行' => [$agent->post("/agent/client-contacts/{$contact->id}/invitations/{$invitation->uuid}/reissue", ['version' => '1']), stoppedPage($contact)],
        '新しい招待' => [$agent->post($new, $input), $new],
        default => throw new RuntimeException("知らない操作: {$operation}"),
    };

    $response->assertRedirect($page);
    $agent->get($page)->assertOk()->assertSee($message);
    expect(stoppedRows('client_contacts', 'invitations'))->toBe($before);
})->with([
    ['招待', ReinviteClientContact::DEACTIVATED],
    ['再発行', ReissueInvitation::CONTACT_DEACTIVATED],
    ['新しい招待', InviteClientContact::DEACTIVATED_CONTACT_EXISTS],
]);

test('同じ会社の別の担当者を、無効の担当者のメールアドレスに直して招待することも拒否する。登録済みの無効の人のメールアドレスも、新しい招待に使えない', function () {
    $contact = stoppedInvited();
    app(DeactivateClientContact::class)->handle($contact);
    $registered = stoppedContact($contact->client()->sole());
    app(DeactivateClientContact::class)->handle($registered);
    $other = ClientContact::factory()->createOne(['client_id' => $contact->client_id]);
    $before = stoppedRows('client_contacts', 'invitations');

    expect(fn () => app(ReinviteClientContact::class)->handle($other, '別の人', 'ichiro@example.com'))->toThrow(InviteClientContact::DEACTIVATED_CONTACT_EXISTS)
        ->and(fn () => app(InviteClientContact::class)->handle($contact->client()->sole(), '別の人', 'p@example.com'))->toThrow('既に登録されています')
        ->and(stoppedRows('client_contacts', 'invitations'))->toBe($before);
});

test('無効にする・有効に戻す操作を2回送っても、500 にならず状態は変わらない', function () {
    $contact = stoppedInvited();
    actingAs(User::factory()->agent()->createOne());

    foreach ([1, 2] as $time) {
        post(stoppedPath($contact))->assertRedirect(stoppedPage($contact))->assertSessionHas(Notice::SESSION_KEY);
        expect($contact->refresh()->is_active)->toBeFalse("{$time} 回目")
            ->and(Invitation::query()->count())->toBe(0);
    }
    foreach ([1, 2] as $time) {
        delete(stoppedPath($contact))->assertRedirect(stoppedPage($contact))->assertSessionHas(Notice::SESSION_KEY);
        expect($contact->refresh()->is_active)->toBeTrue("{$time} 回目")
            ->and($contact->only(['name', 'email', 'user_id']))->toBe(['name' => '鈴木 一郎', 'email' => 'ichiro@example.com', 'user_id' => null]);
    }
});

test('有効に戻すロックの前に登録が済むと、登録済みの人への案内を出す', function () {
    $contact = stoppedInvited();
    actingAs(User::factory()->agent()->createOne());
    stoppedInterrupt(fn () => ClientContact::query()->findOrFail($contact->id)->user()->associate(User::factory()->clientContact()->createOne())->save());

    delete(stoppedPath($contact))->assertRedirect(stoppedPage($contact))
        ->assertSessionHas(Notice::SESSION_KEY, '担当者を有効に戻しました。前と同じパスワードでログインできます。');
    expect($contact->refresh()->user_id)->not->toBeNull();
});

test('登録のロックの前に無効化が済むと、使えないリンクの画面になり、User を作らない', function () {
    $contact = stoppedInvited();
    $inserts = 0;
    DB::listen(function (QueryExecuted $query) use (&$inserts): void {
        $inserts += str_contains($query->sql, 'insert into `users`') ? 1 : 0;
    });
    stoppedInterrupt(fn () => app(DeactivateClientContact::class)->handle($contact));

    post('/invitations/'.STOPPED_TOKEN, STOPPED_REGISTRATION)->assertNotFound()->assertSee('この登録リンクは使えません');

    // 割り込みは登録のトランザクションの中で起きて一緒に巻き戻るので、件数でなく、書こうとしなかったことを見る
    expect($inserts)->toBe(0);
});

test('招待が残ったまま担当者の行だけが無効でも、リンクは開けず、登録もできない。ロックの前に無効になっても同じ', function (bool $beforeLock) {
    $contact = stoppedInvited();
    $deactivate = fn () => DB::table('client_contacts')->where('id', $contact->id)->update(['is_active' => false]);
    if ($beforeLock) {
        stoppedInterrupt($deactivate);
    } else {
        $deactivate();
        get('/invitations/'.STOPPED_TOKEN)->assertNotFound();
    }

    expect(fn () => app(RegisterInvitedClientContact::class)->handle(STOPPED_TOKEN, '鈴木 一郎', 'himitsu-no-aikotoba'))->toThrow(UnusableInvitationException::class)
        ->and(User::query()->count())->toBe(0);
})->with(['ロックの前' => true, '初めから' => false]);

test('招待が残ったまま無効になっていたら、再発行は無効という理由で断る', function () {
    $contact = stoppedInvited();
    DB::table('client_contacts')->update(['is_active' => false]);
    actingAs(User::factory()->agent()->createOne());

    expect(fn () => app(ReissueInvitation::class)->handle(Invitation::query()->sole(), 1))->toThrow(ReissueInvitation::CONTACT_DEACTIVATED)
        ->and(Invitation::query()->sole()->version)->toBe(1);
});

test('無効化のロックの前に登録が済むと、登録済みの「無効」になり、ログインできない', function () {
    $contact = stoppedInvited();
    stoppedInterrupt(fn () => app(RegisterInvitedClientContact::class)->handle(STOPPED_TOKEN, '鈴木 いちろう', 'himitsu-no-aikotoba'));

    app(DeactivateClientContact::class)->handle($contact);

    expect($contact->refresh()->user_id)->toBe(User::query()->sole()->id)
        ->and($contact->is_active)->toBeFalse()
        // 渡した古い値で上書きしない
        ->and($contact->name)->toBe('鈴木 いちろう');
    $p = new SessionClient;
    $p->post('/login', ['email' => 'ichiro@example.com', 'password' => 'himitsu-no-aikotoba'])->assertRedirect('/login');
    $p->get('/login')->assertSee(STOPPED_FAILED);
});

test('招待と無効化が重なっても、無効の人の招待は残らない', function (bool $deactivatesFirst) {
    $contact = ClientContact::factory()->createOne(['name' => '鈴木 一郎', 'email' => 'ichiro@example.com'])->refresh();
    $invite = fn () => app(ReinviteClientContact::class)->handle($contact, '鈴木 一郎', 'ichiro@example.com');
    $deactivate = fn () => app(DeactivateClientContact::class)->handle($contact);

    if (! $deactivatesFirst) {
        stoppedInterrupt($invite);
        $deactivate();
        expect(Invitation::query()->count())->toBe(0)
            ->and($contact->refresh()->is_active)->toBeFalse();

        return;
    }
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    stoppedInterrupt(function () use ($deactivate, &$sql): void {
        $deactivate();
        $sql = ['割り込みの後'];
    });
    expect($invite)->toThrow(ReinviteClientContact::DEACTIVATED)
        ->and($sql[0] ?? '')->toBe('割り込みの後')
        ->and(preg_grep('/^(insert into|update) `(invitations|client_contacts)`/', $sql))->toBe([]);
})->with(['無効化が先' => true, '招待が先' => false]);

test('無効化は、担当者の行を主キーでロックしてから、招待を主キーで消し、担当者の行を書く。有効化も、担当者の行のロックから始める', function (bool $deactivates) {
    $contact = stoppedInvited();
    $contact->forceFill(['is_active' => $deactivates])->save();
    $invitationId = Invitation::query()->sole()->id;
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });

    $deactivates ? app(DeactivateClientContact::class)->handle($contact) : app(ActivateClientContact::class)->handle($contact);

    $sql = array_column($queries, 0);
    expect($sql[0] ?? '')->toContain('from `client_contacts`')->toContain('where `client_contacts`.`id` = ?')->toContain('for update')
        ->and($queries[0][1] ?? null)->toBe([$contact->id])
        ->and($sql)->toHaveCount($deactivates ? 4 : 2)
        ->and(end($sql))->toStartWith('update `client_contacts`')
        // 会社の行は触らない（担当者を持ったまま会社を取りに行かない）
        ->and(preg_grep('/`clients`/', $sql))->toBe([]);
    if ($deactivates) {
        expect($sql[2] ?? '')->toBe('delete from `invitations` where `invitations`.`id` = ?')
            ->and($queries[2][1] ?? null)->toBe([$invitationId]);
    }
})->with(['無効化' => true, '有効化' => false]);

test('無効にする・有効に戻す操作は、エージェントとオーナーだけができ、存在しない担当者には 404', function (UserRole $role) {
    $contact = stoppedContact(Client::factory()->createOne());
    actingAs(User::factory()->createOne(['role' => $role]));

    post(stoppedPath($contact))->assertRedirect(stoppedPage($contact));
    expect($contact->refresh()->is_active)->toBeFalse();
    delete(stoppedPath($contact))->assertRedirect(stoppedPage($contact));
    expect($contact->refresh()->is_active)->toBeTrue();
    post(stoppedPath(999_999))->assertNotFound();
    delete(stoppedPath(999_999))->assertNotFound();
})->with([UserRole::Agent, UserRole::Owner]);

test('エンジニアと、本人と同じ会社を含むクライアント担当者には、担当者の id の有無によらず 403。未ログインはログイン画面へ送り、行は変わらない', function () {
    $x = Client::factory()->createOne();
    $contact = stoppedContact($x);
    $users = [User::factory()->engineer()->createOne(), $contact->user()->sole(), stoppedContact($x, 'q')->user()->sole(), stoppedContact(Client::factory()->createOne(), 'r')->user()->sole()];
    $before = stoppedRows('client_contacts');

    foreach ([$contact->id, 999_999] as $id) {
        post(stoppedPath($id))->assertRedirect('/login');
        delete(stoppedPath($id))->assertRedirect('/login');
    }
    foreach ($users as $user) {
        actingAs($user);
        foreach ([$contact->id, 999_999] as $id) {
            post(stoppedPath($id))->assertForbidden();
            delete(stoppedPath($id))->assertForbidden();
        }
    }

    expect(stoppedRows('client_contacts'))->toBe($before);
});

test('Policy が担当者の編集を拒否すると、エージェントでも 403 で、何も変わらない', function () {
    $contact = stoppedInvited();
    $before = stoppedRows('client_contacts', 'invitations');
    actingAs(User::factory()->agent()->createOne());
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof ClientContact ? false : null);

    post(stoppedPath($contact))->assertForbidden();
    delete(stoppedPath($contact))->assertForbidden();
    expect(stoppedRows('client_contacts', 'invitations'))->toBe($before);
});

test('招待・招待のし直し・登録の要求に is_active を足しても、変わらない', function () {
    $client = Client::factory()->createOne();
    actingAs(User::factory()->agent()->createOne());
    $new = "/agent/clients/{$client->id}/contacts/invitations/create";
    $input = ['name' => '鈴木 一郎', 'email' => 'ichiro@example.com', 'is_active' => '0'];

    post($new, [...$input, ...InviteForm::key(get($new))])->assertOk();
    $contact = ClientContact::query()->sole();
    expect($contact->is_active)->toBeTrue();
    app(DeactivateClientContact::class)->handle($contact);
    app(ActivateClientContact::class)->handle($contact);
    $again = "/agent/client-contacts/{$contact->id}/invitations/create";
    $issued = post($again, [...$input, ...InviteForm::key(get($again))])->assertOk();
    expect($contact->refresh()->is_active)->toBeTrue()
        ->and(preg_match('~>http[^<\s]*(/invitations/[^<\s]+)</p>~', (string) $issued->getContent(), $link))->toBe(1);
    (new SessionClient('10.0.0.2'))->post($link[1] ?? '', [...STOPPED_REGISTRATION, 'is_active' => '0'])->assertRedirect('/login');

    expect($contact->refresh()->is_active)->toBeTrue()
        ->and($contact->user_id)->not->toBeNull()
        ->and(fn () => $contact->fill(['is_active' => false]))->toThrow(MassAssignmentException::class);
});

test('無効かは、DB が数を文字列で返す構成でも判定できる。新しい担当者は有効', function () {
    expect((new ClientContact)->setRawAttributes(['is_active' => '0'])->is_active)->toBeFalse()
        ->and((new ClientContact)->setRawAttributes(['is_active' => '1'])->is_active)->toBeTrue()
        ->and((new ClientContact)->is_active)->toBeTrue();
});

test('無効化の後も、登録リンクの規則の外の招待（エンジニアの招待）は変わらない', function () {
    $contact = stoppedInvited();
    $engineer = Invitation::factory()->createOne()->refresh();
    $before = $engineer->getAttributes();

    app(DeactivateClientContact::class)->handle($contact);

    expect(Invitation::query()->sole()->getAttributes())->toBe($before)
        ->and(InvitationRules::contact($contact->id)?->is_active)->toBeFalse();
});
