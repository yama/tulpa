<?php

use App\Actions\CancelInvitation;
use App\Actions\InvitationRules;
use App\Actions\RegisterInvitedAgent;
use App\Actions\ReissueInvitation;
use App\Enums\UserRole;
use App\Http\Controllers\Owner\AgentInvitationController;
use App\Http\Middleware\EnsureUserHasRole;
use App\Models\ClientContact;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use App\Services\LinkIssuance;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\InviteForm;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;
use Tests\Support\PolicyProbe;
use Tests\Support\SessionClient;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withSession;

// オーナーが見るエージェントの一覧と、エージェントの招待の再発行・取り消し（ExecPlan 030 U2。access-control-and-roles.md「6.7」「6.12」）。
// 招待と登録は AgentInvitationTest。「今」は 2027-01-05 10:00:00（日本時間）

uses(RefreshDatabase::class);

const AGENT_LIST = '/owner/agents';

const AGENT_LIST_CREATE = '/owner/agents/invitations/create';

const AGENT_LIST_TOKEN = 'AgentListAgentListAgentListAgentListAgen';

const AGENT_LIST_INPUT = ['name' => '高橋 三郎', 'email' => 'saburo@example.com'];

const AGENT_LIST_REGISTRATION = ['name' => '高橋 さぶろう', 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba'];

const AGENT_LIST_GONE = 'この招待はもうありません。登録が済んだか、取り消されています。';

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', 'Asia/Tokyo')));

/**
 * @param  array<string, mixed>  $attributes
 */
function agentListInvitation(array $attributes = []): Invitation
{
    return Invitation::factory()->forAgent()->withToken(AGENT_LIST_TOKEN)->createOne([...AGENT_LIST_INPUT, ...$attributes])->refresh();
}

/**
 * オーナーでログインした利用者（クッキーだけでつなぐ。未ログインの本人と行き来するため）
 */
function agentListOwner(string $ip = '10.0.0.1'): SessionClient
{
    $client = new SessionClient($ip);
    $client->post('/login', ['email' => User::factory()->owner()->createOne()->email, 'password' => 'password'])->assertRedirect('/');

    return $client;
}

function agentListCancelPath(Invitation $invitation): string
{
    return "/owner/agents/invitations/{$invitation->uuid}";
}

function agentListReissuePath(Invitation $invitation): string
{
    return agentListCancelPath($invitation).'/reissue';
}

/**
 * 応答の画面に出た登録リンクのパス（1つだけ）
 *
 * @param  TestResponse<Response>  $response
 */
function agentListLink(TestResponse $response): string
{
    $html = (string) $response->assertOk()->getContent();
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(preg_match_all('~>http[^<\s]*(/invitations/[^<\s]+)</p>~', $html, $matches))->toBe(1);

    return $matches[1][0] ?? '';
}

/**
 * 一覧へ戻され、開くと、その理由だけが誤りとして出る
 *
 * @param  TestResponse<Response>  $response
 */
function assertAgentListRefused(TestResponse $response, SessionClient $client, string $message): void
{
    $response->assertRedirect(AGENT_LIST);
    $html = (string) $client->get(AGENT_LIST)->assertOk()->getContent();

    expect(substr_count($html, 'role="alert"'))->toBe(1)
        ->and($html)->toContain('role="alert" class="alert alert-error">'.$message.'</p>');
}

/**
 * 招待と、招待に関わる人の行のすべて（変わっていないことを見る）
 */
function agentListRows(): string
{
    return json_encode(array_map(
        fn (string $table) => DB::table($table)->orderBy('id')->get(),
        ['invitations', 'client_contacts', 'users', 'engineers', 'engineer_leads'],
    ), JSON_THROW_ON_ERROR);
}

/**
 * 一覧の、招待中と登録済みのそれぞれの部分
 *
 * @return array{string, string}
 */
function agentListSections(string $html): array
{
    expect(preg_match('~<h2[^>]*>招待中</h2>(.*?)</section>.*<h2[^>]*>登録済みのエージェント</h2>(.*?)</section>~s', $html, $matches))->toBe(1);

    return [$matches[1] ?? '', $matches[2] ?? ''];
}

test('正常系の通し: 期限切れの招待が一覧に出て、再発行した新しいリンクで登録でき、古いリンクは使えない。登録の後は招待中から消え、登録済みに出る', function () {
    agentListInvitation();
    travelTo(CarbonImmutable::parse('2027-01-13 09:00:00', 'Asia/Tokyo'));
    $owner = agentListOwner();

    $html = (string) $owner->get(AGENT_LIST)->assertOk()->getContent();
    PageHeading::assertOne($html, 'エージェント');
    [$invited, $registered] = agentListSections($html);
    expect($invited)->toContain('高橋 三郎')->toContain('saburo@example.com')->toContain('2027-01-12 10:00（期限切れ）')
        ->and($registered)->toContain('エージェントはまだ登録されていません。')
        ->and($html)->toContain('href="'.url(AGENT_LIST_CREATE).'"')
        ->and(preg_match('~action="[^"]*(/owner/agents/invitations/[^"]+/reissue)">.*?name="version" value="(\d+)"~s', $invited, $matches))->toBe(1);

    $issued = $owner->post($matches[1] ?? '', ['version' => $matches[2] ?? ''])->assertSee('2027-01-20 09:00')->assertSee('前に渡したリンクは、もう使えません。')
        ->assertSee('エージェントの一覧の「招待中」から再発行できます。')->assertSee('href="'.url(AGENT_LIST).'"', false);
    $path = agentListLink($issued);
    $guest = new SessionClient('10.0.0.2');
    $guest->get('/invitations/'.AGENT_LIST_TOKEN)->assertNotFound()->assertSee('この登録リンクは使えません');
    $guest->post($path, AGENT_LIST_REGISTRATION)->assertRedirect('/login');

    [$invited, $registered] = agentListSections((string) $owner->get(AGENT_LIST)->assertOk()->getContent());
    expect($invited)->toContain('招待中の人はいません。')
        ->and($invited)->not->toContain('saburo')
        ->and($registered)->toContain('高橋 さぶろう')->toContain('saburo@example.com')
        ->and($registered)->not->toContain('まだ登録されていません')
        ->and(Invitation::query()->count())->toBe(0)
        ->and(User::query()->where('email', 'saburo@example.com')->sole()->role)->toBe(UserRole::Agent);
});

test('期限の前に再発行しても、古いリンクはすぐ使えなくなり、送った値では、招待の人も種類も変わらない', function () {
    $invitation = agentListInvitation();
    $owner = agentListOwner();
    travelTo(CarbonImmutable::parse('2027-01-05 11:30:00', 'Asia/Tokyo'));

    $path = agentListLink($owner->post(agentListReissuePath($invitation), ['version' => '1', 'name' => '別の人', 'email' => 'other@example.com', 'type' => 'engineer', 'role' => 'owner']));

    (new SessionClient('10.0.0.2'))->get('/invitations/'.AGENT_LIST_TOKEN)->assertNotFound();
    $after = Invitation::query()->sole();
    $kept = ['id', 'uuid', 'type', 'name', 'email', 'engineer_lead_id', 'client_contact_id'];
    expect($after->only($kept))->toBe($invitation->only($kept))
        ->and($after->version)->toBe(2)
        ->and($after->expires_at->toDateTimeString())->toBe('2027-01-12 11:30:00')
        ->and($after->token_hash)->toBe(InvitationRules::hash(Str::afterLast($path, '/')));
});

test('取り消すと、一覧から消えてそのことが出て、リンクは使えなくなり、同じメールアドレスをもう一度招待できる。ほかの招待は変わらない', function () {
    $invitation = agentListInvitation();
    Invitation::factory()->forAgent()->createOne(['name' => '佐藤 次郎', 'email' => 'jiro@example.com']);
    $owner = agentListOwner();

    $owner->post(agentListCancelPath($invitation), ['_method' => 'DELETE'])->assertRedirect(AGENT_LIST);

    $owner->get(AGENT_LIST)->assertOk()->assertSee('招待を取り消しました。')->assertDontSee('saburo')->assertSee('jiro@example.com');
    (new SessionClient('10.0.0.2'))->get('/invitations/'.AGENT_LIST_TOKEN)->assertNotFound()->assertSee('この登録リンクは使えません');
    agentListLink($owner->post(AGENT_LIST_CREATE, [...AGENT_LIST_INPUT, ...InviteForm::key($owner->get(AGENT_LIST_CREATE))]));
    expect(Invitation::query()->pluck('email')->all())->toEqualCanonicalizing(['jiro@example.com', 'saburo@example.com']);
});

test('再発行の応答の再読み込みと、前から開いていた一覧からの再発行は、何も変えずに一覧へ戻して伝え、出たリンクで登録できる', function () {
    $invitation = agentListInvitation();
    $owner = agentListOwner();
    $other = agentListOwner('10.0.0.3');
    $path = agentListLink($owner->post(agentListReissuePath($invitation), ['version' => '1']));
    $rows = agentListRows();
    travelTo(CarbonImmutable::parse('2027-01-05 11:00:00', 'Asia/Tokyo'));

    foreach ([$owner, $other] as $client) {
        assertAgentListRefused($client->post(agentListReissuePath($invitation), ['version' => '1']), $client, ReissueInvitation::ALREADY_REISSUED);
    }
    // URL を開き直しても同じ
    $owner->get(agentListReissuePath($invitation))->assertRedirect(AGENT_LIST);

    expect(agentListRows())->toBe($rows);
    (new SessionClient('10.0.0.2'))->post($path, AGENT_LIST_REGISTRATION)->assertRedirect('/login');
});

test('版が無い・数でない・配列・先の番号の再発行は、何も変えずに断る', function (array $input) {
    /** @var array<string, string|list<string>> $input */
    $invitation = agentListInvitation();
    $owner = agentListOwner();
    $rows = agentListRows();

    assertAgentListRefused($owner->post(agentListReissuePath($invitation), $input), $owner, ReissueInvitation::ALREADY_REISSUED);

    expect(agentListRows())->toBe($rows);
})->with(['無い' => [[]], '数でない' => [['version' => '1x']], '配列' => [['version' => ['1']]], '先の番号' => [['version' => '2']]]);

test('招待の応答を再読み込みすると、招待中でも、取り消し・登録の後でも、招待も User も増えず、入力し直すことを伝える', function (string $state) {
    $owner = agentListOwner();
    $sent = [...AGENT_LIST_INPUT, ...InviteForm::key($owner->get(AGENT_LIST_CREATE))];
    $path = agentListLink($owner->post(AGENT_LIST_CREATE, $sent));
    match ($state) {
        '招待中' => null,
        '取り消し' => $owner->post(agentListCancelPath(Invitation::query()->sole()), ['_method' => 'DELETE'])->assertRedirect(AGENT_LIST),
        '登録済み' => (new SessionClient('10.0.0.2'))->post($path, AGENT_LIST_REGISTRATION)->assertRedirect('/login'),
        default => throw new RuntimeException("知らない場合: {$state}"),
    };
    $rows = agentListRows();

    $owner->post(AGENT_LIST_CREATE, $sent)->assertRedirect(AGENT_LIST_CREATE);

    $owner->get(AGENT_LIST_CREATE)->assertOk()->assertSee(AgentInvitationController::RESENT)->assertDontSee('saburo');
    expect(agentListRows())->toBe($rows);
    if ($state === '招待中') {
        (new SessionClient('10.0.0.2'))->get($path)->assertOk();
    }
})->with(['招待中', '取り消し', '登録済み']);

test('取り消して作り直した招待は、DB が id を使い回しても、前の画面からの再発行と取り消しでは変わらない', function (bool $reusesId) {
    $old = agentListInvitation();
    $owner = agentListOwner();
    $owner->post(agentListCancelPath($old), ['_method' => 'DELETE'])->assertRedirect(AGENT_LIST);
    $owner->get(AGENT_LIST)->assertOk();
    $path = agentListLink($owner->post(AGENT_LIST_CREATE, [...AGENT_LIST_INPUT, ...InviteForm::key($owner->get(AGENT_LIST_CREATE))]));
    if ($reusesId) {
        DB::table('invitations')->update(['id' => $old->id]);
    }
    $new = Invitation::query()->sole();
    // 版も同じ（1）なので、版だけでは見分けられない
    expect($new->version)->toBe($old->version)->and($new->id === $old->id)->toBe($reusesId);
    $rows = agentListRows();

    assertAgentListRefused($owner->post(agentListCancelPath($old), ['_method' => 'DELETE']), $owner, AGENT_LIST_GONE);
    assertAgentListRefused($owner->post(agentListReissuePath($old), ['version' => '1']), $owner, AGENT_LIST_GONE);

    expect(agentListRows())->toBe($rows);
    (new SessionClient('10.0.0.2'))->get($path)->assertOk();
})->with(['別の id' => [false], '同じ id' => [true]]);

test('登録か取り消しが先に済んだ招待への再発行と取り消しは、一覧へ戻って招待がもう無いことが出て、できた User は変わらない', function (bool $registered) {
    $invitation = agentListInvitation();
    $owner = agentListOwner();
    $registered
        ? (new SessionClient('10.0.0.2'))->post('/invitations/'.AGENT_LIST_TOKEN, AGENT_LIST_REGISTRATION)->assertRedirect('/login')
        : app(CancelInvitation::class)->handle($invitation);
    $rows = agentListRows();

    assertAgentListRefused($owner->post(agentListReissuePath($invitation), ['version' => '1']), $owner, AGENT_LIST_GONE);
    assertAgentListRefused($owner->post(agentListCancelPath($invitation), ['_method' => 'DELETE']), $owner, AGENT_LIST_GONE);

    expect(agentListRows())->toBe($rows)
        ->and(User::query()->where('role', 'agent')->count())->toBe($registered ? 1 : 0);
})->with(['登録' => [true], '取り消し' => [false]]);

test('探した後、ロックの前に登録・再発行が済むと、今の状態を伝えて一覧へ戻す', function (bool $reissues, bool $registered, string $message) {
    $invitation = agentListInvitation();
    $owner = agentListOwner();
    $done = false;
    Event::listen(TransactionBeginning::class, function () use (&$done, $registered, $invitation): void {
        if (! $done) {
            $done = true;
            $registered
                ? app(RegisterInvitedAgent::class)->handle(AGENT_LIST_TOKEN, '高橋 さぶろう', 'himitsu-no-aikotoba')
                : app(ReissueInvitation::class)->handle($invitation, 1);
        }
    });

    $response = $reissues
        ? $owner->post(agentListReissuePath($invitation), ['version' => '1'])
        : $owner->post(agentListCancelPath($invitation), ['_method' => 'DELETE']);

    assertAgentListRefused($response, $owner, $message);
    expect($done)->toBeTrue();
})->with([
    '再発行の前に登録' => [true, true, AGENT_LIST_GONE],
    '再発行の前に再発行' => [true, false, ReissueInvitation::ALREADY_REISSUED],
    '取り消しの前に登録' => [false, true, AGENT_LIST_GONE],
]);

test('一覧・再発行・取り消しは、オーナーのほかには、招待が有っても無くても同じ 403、未ログインはログイン画面へ送り、招待は変わらない', function (bool $policyOnly) {
    $invitation = agentListInvitation();
    $ofEngineer = Invitation::factory()->createOne();
    $urls = array_map(fn (string $uuid): string => AGENT_LIST."/invitations/{$uuid}", [$invitation->uuid, $ofEngineer->uuid, InvitationRules::newUuid()]);
    get(AGENT_LIST)->assertRedirect('/login');
    foreach ($urls as $url) {
        foreach ([post("{$url}/reissue", ['version' => 1]), get("{$url}/reissue"), delete($url)] as $response) {
            $response->assertRedirect('/login');
        }
    }
    if ($policyOnly) {
        // ルートのロールの制限が外れても、Policy が止める
        withoutMiddleware(EnsureUserHasRole::class);
    }

    foreach ([UserRole::Agent, UserRole::Engineer, UserRole::ClientContact] as $role) {
        actingAs(User::factory()->createOne(['role' => $role]));
        $rows = agentListRows();
        get(AGENT_LIST)->assertForbidden()->assertDontSee('saburo');
        foreach ($urls as $url) {
            foreach ([post("{$url}/reissue", ['version' => 1]), post("{$url}/reissue"), get("{$url}/reissue"), delete($url)] as $response) {
                $response->assertForbidden()->assertDontSee('saburo');
            }
        }
        expect(agentListRows())->toBe($rows);
    }
})->with(['ルートと Policy' => [false], 'Policy だけ' => [true]]);

test('一覧の判定 viewAgents は、オーナーだけに許す', function (UserRole $role) {
    expect(PolicyProbe::status(User::factory()->createOne(['role' => $role]), 'viewAgents', Invitation::class))->toBe($role === UserRole::Owner ? 200 : 403);
})->with(UserRole::cases());

test('Policy の viewAgents・update・delete が拒否すると、オーナーでも、一覧・再発行・取り消しがそれぞれ 403', function (string $denied) {
    $invitation = agentListInvitation();
    actingAs(User::factory()->owner()->createOne());
    $rows = agentListRows();
    Gate::before(fn (User $user, string $ability): ?bool => $ability === $denied ? false : null);

    $responses = match ($denied) {
        'viewAgents' => [get(AGENT_LIST), get(agentListReissuePath($invitation)), post(agentListReissuePath($invitation), ['version' => 1]), delete(agentListCancelPath($invitation))],
        'update' => [post(agentListReissuePath($invitation), ['version' => 1])],
        'delete' => [delete(agentListCancelPath($invitation))],
        default => throw new RuntimeException("知らない操作: {$denied}"),
    };

    foreach ($responses as $response) {
        $response->assertForbidden();
    }
    expect(agentListRows())->toBe($rows);
})->with(['viewAgents', 'update', 'delete']);

test('エンジニアか担当者の招待の uuid を、エージェント用の再発行・取り消しに渡すと 404 で、招待は変わらず、登録リンクは出ない', function (bool $isContact) {
    $factory = Invitation::factory();
    $invitation = ($isContact ? $factory->forContact(ClientContact::factory()->createOne()) : $factory)->createOne()->refresh();
    actingAs(User::factory()->owner()->createOne());
    $rows = agentListRows();

    foreach ([post(agentListReissuePath($invitation), ['version' => 1]), delete(agentListCancelPath($invitation))] as $response) {
        $response->assertNotFound()->assertDontSee('/invitations/')->assertDontSee($invitation->email);
    }

    expect(agentListRows())->toBe($rows);
})->with(['エンジニア' => [false], '担当者' => [true]]);

test('招待の後に同じメールアドレスの User ができていたら、再発行は登録済みという理由で断り、取り消しはできて、その User は変わらない', function (string $version) {
    $invitation = agentListInvitation();
    $owner = agentListOwner();
    $user = User::factory()->clientContact()->createOne(['email' => 'SABURO@example.com'])->refresh();
    $before = $user->getAttributes();
    $rows = agentListRows();

    assertAgentListRefused($owner->post(agentListReissuePath($invitation), ['version' => $version]), $owner, ReissueInvitation::REGISTERED);
    expect(agentListRows())->toBe($rows);

    $owner->post(agentListCancelPath($invitation), ['_method' => 'DELETE'])->assertRedirect(AGENT_LIST);
    $owner->get(AGENT_LIST)->assertSee('招待を取り消しました。');
    expect(Invitation::query()->count())->toBe(0)
        ->and($user->refresh()->getAttributes())->toBe($before);
})->with(['今の版' => ['1'], '古い版' => ['0']]);

test('本番で APP_URL が http:// なら、一覧に理由が出て再発行のボタンが無く、送っても招待を変えず、取り消しはできる', function () {
    $invitation = agentListInvitation();
    actingAs(User::factory()->owner()->createOne());
    app()->detectEnvironment(fn (): string => 'production');
    config(['app.url' => 'http://tulpa.example.com']);
    // CSRF の検査は環境が testing のときだけ外れる
    withSession(['_token' => 'agent-list-csrf-token']);
    $csrf = ['_token' => 'agent-list-csrf-token'];
    $rows = agentListRows();

    $html = (string) get(AGENT_LIST)->assertOk()->assertDontSee('再発行する')->assertSee('取り消す')->getContent();
    expect(substr_count($html, 'role="alert"'))->toBe(1)->and($html)->toContain(LinkIssuance::REFUSAL);
    post(agentListReissuePath($invitation), ['version' => 1, ...$csrf])->assertRedirect(AGENT_LIST);
    expect(agentListRows())->toBe($rows);

    delete(agentListCancelPath($invitation), $csrf)->assertRedirect(AGENT_LIST);
    get(AGENT_LIST)->assertSee('招待を取り消しました。');
    expect(Invitation::query()->count())->toBe(0);
});

test('一覧に出るのは、ロールがエージェントのユーザーと、エージェントの招待だけ', function () {
    agentListInvitation();
    $agent = User::factory()->agent()->createOne(['name' => '登録済みの担当', 'email' => 'registered@example.com']);
    actingAs(User::factory()->owner()->createOne(['name' => 'オーナーの人', 'email' => 'owner@example.com']));
    Engineer::factory()->createOne(['user_id' => User::factory()->engineerRoleOnly()->createOne(['email' => 'engineer@example.com'])->id]);
    User::factory()->clientContact()->createOne(['email' => 'contact@example.com']);
    Invitation::factory()->createOne(['email' => 'invited-engineer@example.com']);
    Invitation::factory()->forContact(ClientContact::factory()->createOne(['email' => 'invited-contact@example.com']))->createOne();
    EngineerLead::factory()->createOne(['email' => 'lead@example.com']);

    [$invited, $registered] = agentListSections((string) get(AGENT_LIST)->assertOk()->getContent());

    preg_match_all('/[\w-]+@example\.com/', $invited, $emails);
    expect($emails[0])->toBe(['saburo@example.com']);
    preg_match_all('/[\w-]+@example\.com/', $registered, $emails);
    expect($emails[0])->toBe(['registered@example.com'])
        ->and($registered)->toContain('登録済みの担当')
        // 登録済みの人への操作は、その人を無効にすることだけ（ExecPlan 032 U1）。招待の再発行と取り消しは出ない
        ->and(substr_count($registered, '<form'))->toBe(1)
        ->and($registered)->toContain('<form method="POST" action="'.url("/owner/agents/{$agent->id}/deactivation").'">');
});

test('一覧は、招待中と登録済みの人数が増えても問い合わせの数が変わらず、users と招待の表を全列で読まない', function () {
    $owner = User::factory()->owner()->createOne();
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 10] as $added) {
        Invitation::factory()->forAgent()->count($added)->create();
        User::factory()->agent()->count($added)->create();
        actingAs(User::query()->findOrFail($owner->id));
        $count = 0;
        NarrowSelect::assertNarrow(fn () => get(AGENT_LIST)->assertOk(), ['users', 'invitations']);
        $counts[] = $count;
    }

    expect($counts[1])->toBe($counts[0]);
});

test('再発行と取り消しは、users と招待の表を全列で読まない', function () {
    $invitation = agentListInvitation();
    actingAs(User::factory()->owner()->createOne());

    NarrowSelect::assertNarrow(fn () => post(agentListReissuePath($invitation), ['version' => 1])->assertOk(), ['users', 'invitations']);
    NarrowSelect::assertNarrow(fn () => delete(agentListCancelPath($invitation))->assertRedirect(AGENT_LIST), ['invitations']);
});

test('<b> と " を含む氏名が、一覧の招待中・登録済み・ボタンの名前と、再発行の画面で、文字として出る', function () {
    $name = '<b>三郎</b> "引用"';
    $invitation = agentListInvitation(['name' => $name]);
    User::factory()->agent()->createOne(['name' => $name]);
    actingAs(User::factory()->owner()->createOne());

    $html = (string) get(AGENT_LIST)->assertOk()->assertDontSee('<b>', false)->getContent();
    foreach (agentListSections($html) as $section) {
        expect($section)->toContain(e($name));
    }
    expect($html)->toContain('aria-label="'.e("再発行する（{$name}）").'"')->toContain('aria-label="'.e("取り消す（{$name}）").'"');
    post(agentListReissuePath($invitation), ['version' => 1])->assertOk()->assertSee($name)->assertDontSee('<b>', false);
});

test('再発行の後も、招待の表・オーナーのセッション・アプリのログに、リンクの元の値が無い', function () {
    $invitation = agentListInvitation();
    $owner = agentListOwner();

    [$response, $log] = TraceLog::capture(function () use ($owner, $invitation): TestResponse {
        $response = $owner->post(agentListReissuePath($invitation), ['version' => '1']);
        logger()->info('捕まえた');

        return $response;
    });
    $token = Str::afterLast(agentListLink($response), '/');

    expect($log)->toContain('捕まえた')
        ->and($log)->not->toContain($token)
        ->and(agentListRows())->toContain('saburo@example.com')
        ->and(agentListRows())->not->toContain($token)
        ->and($owner->storedSession())->toContain('_token')
        ->and($owner->storedSession())->not->toContain($token);
});

test('登録したエージェントが、見込みエンジニアの担当者の選択肢に出る', function () {
    $lead = EngineerLead::factory()->createOne();
    agentListInvitation();
    $owner = agentListOwner();
    $path = route('agent.engineers.leads.show', $lead, absolute: false);
    $owner->get($path)->assertOk()->assertDontSee('高橋');

    (new SessionClient('10.0.0.2'))->post('/invitations/'.AGENT_LIST_TOKEN, AGENT_LIST_REGISTRATION)->assertRedirect('/login');

    $id = User::query()->where('email', 'saburo@example.com')->sole()->id;
    expect((string) $owner->get($path)->assertOk()->getContent())->toMatch('~<option value="'.$id.'"[^>]*>\s*高橋 さぶろう\s*</option>~');
});
