<?php

use App\Actions\CancelInvitation;
use App\Actions\InvitationRules;
use App\Actions\InviteClientContact;
use App\Actions\InviteEngineer;
use App\Actions\RegisterInvitedClientContact;
use App\Actions\ReinviteClientContact;
use App\Actions\ReissueInvitation;
use App\Enums\UserRole;
use App\Exceptions\LinkNotIssuableException;
use App\Http\Controllers\Agent\ClientContactInvitationController;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Invitation;
use App\Models\User;
use App\Services\LinkIssuance;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\DemoQuery;
use Tests\Support\InviteForm;
use Tests\Support\NarrowSelect;
use Tests\Support\SessionClient;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withSession;

// クライアントの詳細に出す担当者の状態と、登録リンクの再発行・取り消し・未招待の担当者の招待（ExecPlan 024 U2。access-control-and-roles.md「6.8」）。
// 新しい担当者の招待と登録は ClientContactInvitationTest、エンジニアの再発行・取り消しは InvitationReissueCancelTest。
// 会社 X の鈴木 一郎（P）を 2027-01-05 10:00:00（日本時間）に招待してある

uses(RefreshDatabase::class);

const HELD_TOKEN = 'HeldHeldHeldHeldHeldHeldHeldHeldHeldHeld';

const HELD_REGISTRATION = ['name' => '鈴木 一郎', 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba'];

const HELD_GONE = 'この招待はもうありません。登録が済んだか、取り消されています。';

const HELD_JIRO = ['name' => '鈴木 二郎', 'email' => 'jiro@example.com'];

const HELD_CSRF = 'held-csrf-token';

beforeEach(fn () => heldTravel('2027-01-05 10:00:00'));

function heldTravel(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

/**
 * 会社 X の P。$invited なら、招待中（リンクの値は HELD_TOKEN）
 */
function heldContact(bool $invited = true): ClientContact
{
    $contact = ClientContact::factory()->for(Client::factory()->createOne(['name' => '会社X']))->createOne(['name' => '鈴木 一郎', 'email' => 'ichiro@example.com']);
    if ($invited) {
        Invitation::factory()->forContact($contact)->withToken(HELD_TOKEN)->createOne();
    }

    return $contact->refresh();
}

function heldInvitation(ClientContact $contact): Invitation
{
    return Invitation::query()->where('client_contact_id', $contact->id)->sole();
}

/**
 * エージェントでログインした利用者（クッキーだけでつなぐ。未ログインの本人と行き来するため）
 */
function heldAgent(string $ip = '10.0.0.1'): SessionClient
{
    $client = new SessionClient($ip);
    $client->post('/login', ['email' => User::factory()->agent()->createOne()->email, 'password' => 'password'])->assertRedirect('/');

    return $client;
}

function heldPage(ClientContact $contact): string
{
    return "/agent/clients/{$contact->client_id}";
}

function heldInvitePath(ClientContact $contact): string
{
    return "/agent/client-contacts/{$contact->id}/invitations/create";
}

function heldCancelPath(ClientContact $contact, Invitation $invitation): string
{
    return "/agent/client-contacts/{$contact->id}/invitations/{$invitation->uuid}";
}

function heldReissuePath(ClientContact $contact, Invitation $invitation): string
{
    return heldCancelPath($contact, $invitation).'/reissue';
}

/**
 * 発行・再発行の応答の画面に1つだけ出た、登録リンクのパス
 *
 * @param  TestResponse<Response>  $response
 */
function heldLink(TestResponse $response): string
{
    expect(preg_match_all('~>http[^<\s]*(/invitations/[^<\s]+)</p>~', (string) $response->assertOk()->getContent(), $matches))->toBe(1)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');

    return $matches[1][0] ?? '';
}

/**
 * クライアントの詳細へ戻され、開くと、その理由だけが誤りとして出る
 *
 * @param  TestResponse<Response>  $response
 */
function assertHeldRefused(TestResponse $response, SessionClient $client, ClientContact $contact, string $message): void
{
    $response->assertRedirect(heldPage($contact));
    $html = (string) $client->get(heldPage($contact))->assertOk()->getContent();

    expect(substr_count($html, 'role="alert"'))->toBe(1)
        ->and($html)->toContain('role="alert" class="alert alert-error">'.$message.'</p>');
}

/**
 * 招待・担当者・ユーザーの行のすべて（変わっていないことを見る）
 */
function heldRows(): string
{
    return json_encode(array_map(fn (string $table) => DB::table($table)->orderBy('id')->get(), ['invitations', 'client_contacts', 'users', 'engineers']), JSON_THROW_ON_ERROR);
}

/**
 * 最初のトランザクションが始まった直後（ロックの前）に1回だけ割り込む
 */
function heldInterrupt(Closure $action): void
{
    $done = false;
    Event::listen(TransactionBeginning::class, function () use (&$done, $action): void {
        if (! $done) {
            $done = true;
            $action();
        }
    });
}

/**
 * 環境と APP_URL を変える。CSRF の検査は環境が testing のときだけ外れるので、セッションに印を入れ、送信にも付ける
 */
function heldEnvironment(string $environment, string $url): void
{
    app()->detectEnvironment(fn (): string => $environment);
    config(['app.url' => $url]);
    withSession(['_token' => HELD_CSRF]);
}

test('正常系の通し: 期限切れの P を再発行した新しいリンクで登録すると「利用中」になる。古いリンクは使えない', function () {
    $contact = heldContact();
    $agent = heldAgent();
    $guest = new SessionClient('10.0.0.2');
    $agent->get(heldPage($contact))->assertOk()->assertSeeInOrder(['鈴木 一郎', '招待中', '2027-01-12 10:00'])->assertDontSee('期限切れ）');

    heldTravel('2027-01-13 09:00:00');
    // 前のセッションは切れている
    $agent = heldAgent();
    $html = (string) $agent->get(heldPage($contact))->assertOk()->assertSeeInOrder(['鈴木 一郎', '招待中', '2027-01-12 10:00（期限切れ）'])
        ->assertDontSee('未招待')->assertDontSee('利用中')->assertDontSee('さんを招待する')->getContent();
    expect(preg_match('~action="[^"]*(/agent/client-contacts/[^"]+/reissue)">.*?name="version" value="(\d+)"~s', $html, $matches))->toBe(1);

    $path = heldLink($agent->post($matches[1] ?? '', ['version' => $matches[2] ?? ''])->assertSee('2027-01-20 09:00')->assertSee('前に渡したリンクは、もう使えません。')
        ->assertSee('見失ったときは、クライアントの詳細の「クライアント担当者」から再発行できます。')->assertDontSee('エンジニアの一覧'));

    $guest->get('/invitations/'.HELD_TOKEN)->assertNotFound()->assertSee('この登録リンクは使えません');
    $guest->get($path)->assertOk()->assertSee('ichiro@example.com');
    $guest->post($path, HELD_REGISTRATION)->assertRedirect('/login');

    $agent->get(heldPage($contact))->assertOk()->assertSeeInOrder(['鈴木 一郎', '利用中'])->assertDontSee('招待中')->assertDontSee('未招待')
        ->assertDontSee('再発行する')->assertDontSee('取り消す')->assertDontSee('さんを招待する');
    expect(Invitation::query()->count())->toBe(0)
        ->and($contact->refresh()->user_id)->toBe(User::query()->where('email', 'ichiro@example.com')->sole()->id);
});

test('取り消すと P は「未招待」になってリンクは使えず、P の行から氏名とメールアドレスを直して招待すると、担当者の行も同じ値になり、行は増えない', function () {
    $contact = heldContact();
    $agent = heldAgent();

    $agent->post(heldCancelPath($contact, heldInvitation($contact)), ['_method' => 'DELETE'])->assertRedirect(heldPage($contact));
    $html = (string) $agent->get(heldPage($contact))->assertOk()->assertSee('招待を取り消しました。')->assertSeeInOrder(['鈴木 一郎', '未招待', 'さんを招待する'])
        ->assertDontSee('招待中')->assertDontSee('再発行')->getContent();
    expect($html)->toContain('href="'.url(heldInvitePath($contact)).'"');
    (new SessionClient('10.0.0.2'))->get('/invitations/'.HELD_TOKEN)->assertNotFound()->assertSee('この登録リンクは使えません');

    $form = $agent->get(heldInvitePath($contact))->assertOk()->assertSee('value="鈴木 一郎"', false)->assertSee('value="ichiro@example.com"', false);
    $path = heldLink($agent->post(heldInvitePath($contact), [...HELD_JIRO, ...InviteForm::key($form)])->assertSee('鈴木 二郎')->assertSee('jiro@example.com')->assertSee('2027-01-12 10:00'));

    expect(ClientContact::query()->sole()->only(['id', 'client_id', 'user_id', 'name', 'email']))->toBe(['id' => $contact->id, 'client_id' => $contact->client_id, 'user_id' => null, ...HELD_JIRO])
        ->and(Invitation::query()->sole()->only(['client_contact_id', 'name', 'email']))->toBe(['client_contact_id' => $contact->id, ...HELD_JIRO]);
    $agent->get(heldPage($contact))->assertSeeInOrder(['鈴木 二郎', 'jiro@example.com', '招待中'])->assertDontSee('ichiro@example.com');
    (new SessionClient('10.0.0.2'))->post($path, [...HELD_REGISTRATION, 'name' => '鈴木 二郎'])->assertRedirect('/login');
    expect(ClientContact::query()->sole()->user_id)->toBe(User::query()->where('email', 'jiro@example.com')->sole()->id);
});

test('値を直さなくても、メールアドレスの大文字だけを変えても、未招待の担当者を招待できる', function (string $email) {
    $contact = heldContact(invited: false);
    $agent = heldAgent();

    heldLink($agent->post(heldInvitePath($contact), ['name' => '鈴木 一郎', 'email' => $email, ...InviteForm::key($agent->get(heldInvitePath($contact)))]));

    expect(ClientContact::query()->sole()->email)->toBe(Invitation::query()->sole()->email);
})->with(['ichiro@example.com', 'ICHIRO@example.com']);

test('招待の要求に、別の会社・担当者・ユーザー・種類を足しても使わず、URL の担当者だけが変わる', function () {
    $contact = heldContact(invited: false);
    $other = ClientContact::factory()->createOne()->refresh();
    $before = $other->getAttributes();
    $agent = heldAgent();

    heldLink($agent->post(heldInvitePath($contact), [...HELD_JIRO, 'client_id' => (string) $other->client_id, 'client_contact_id' => (string) $other->id,
        'user_id' => (string) User::query()->sole()->id, 'type' => 'engineer', ...InviteForm::key($agent->get(heldInvitePath($contact)))]));

    expect($contact->refresh()->only(['client_id', 'user_id']))->toBe(['client_id' => $contact->client_id, 'user_id' => null])
        ->and(Invitation::query()->sole()->client_contact_id)->toBe($contact->id)
        ->and($other->refresh()->getAttributes())->toBe($before);
});

test('登録が先に済んだ P を、開いたままの画面から再発行・取り消し・招待すると、理由が出て、User と担当者の行は変わらない', function () {
    $contact = heldContact();
    $invitation = heldInvitation($contact);
    $agent = heldAgent();
    app(CancelInvitation::class)->handle($invitation);
    $key = InviteForm::key($agent->get(heldInvitePath($contact))->assertOk());
    $issued = app(ReinviteClientContact::class)->handle($contact, '鈴木 一郎', 'ichiro@example.com');
    (new SessionClient('10.0.0.2'))->post('/invitations/'.$issued->token, HELD_REGISTRATION)->assertRedirect('/login');
    $before = heldRows();

    assertHeldRefused($agent->post(heldReissuePath($contact, $issued->invitation), ['version' => '1']), $agent, $contact, HELD_GONE);
    assertHeldRefused($agent->post(heldCancelPath($contact, $issued->invitation), ['_method' => 'DELETE']), $agent, $contact, HELD_GONE);
    assertHeldRefused($agent->post(heldInvitePath($contact), [...HELD_JIRO, ...$key]), $agent, $contact, ReinviteClientContact::REGISTERED);
    $agent->get(heldInvitePath($contact))->assertRedirect(heldPage($contact));

    expect(heldRows())->toBe($before);
});

test('招待中の P を、開いたままの画面から招待すると、理由が出て、担当者の行も招待も変わらない', function () {
    $contact = heldContact(invited: false);
    $agent = heldAgent();
    $key = InviteForm::key($agent->get(heldInvitePath($contact))->assertOk());
    app(ReinviteClientContact::class)->handle($contact, '鈴木 一郎', 'ichiro@example.com');
    $before = heldRows();

    assertHeldRefused($agent->post(heldInvitePath($contact), [...HELD_JIRO, ...$key]), $agent, $contact, ReinviteClientContact::INVITED);
    $agent->get(heldInvitePath($contact))->assertRedirect(heldPage($contact));

    expect(heldRows())->toBe($before);
});

test('未招待の P の招待で、確かめた後・ロックの前に別の招待か登録が済むと、担当者の行も招待も書かずに理由を伝える', function (string $interruption, string $message) {
    $contact = heldContact(invited: false);
    $agent = heldAgent();
    $key = InviteForm::key($agent->get(heldInvitePath($contact)));
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    heldInterrupt(function () use ($contact, $interruption, &$sql): void {
        $interruption === '招待'
            ? app(ReinviteClientContact::class)->handle($contact, '鈴木 一郎', 'ichiro@example.com')
            : $contact->user()->associate(User::factory()->clientContact()->createOne(['email' => 'ichiro@example.com']))->save();
        $sql = ['割り込みの後'];
    });

    $response = $agent->post(heldInvitePath($contact), [...HELD_JIRO, ...$key]);

    assertHeldRefused($response, $agent, $contact, $message);
    // 割り込みは操作のトランザクションの中で起きて一緒に巻き戻るので、行でなく、書こうとしなかったことを見る
    expect($sql[0] ?? '')->toBe('割り込みの後')
        ->and(preg_grep('/^(insert into|update) `(invitations|client_contacts)`/', $sql))->toBe([]);
})->with([
    '招待' => ['招待', ReinviteClientContact::INVITED],
    '登録' => ['登録', ReinviteClientContact::REGISTERED],
]);

test('未招待の P の招待で、登録済みかを確かめた後に、直した先のメールアドレスの招待と登録がどちらも済んだら、断って、担当者の氏名とメールアドレスも元のまま残す', function () {
    $contact = heldContact(invited: false);
    $agent = heldAgent();
    $key = InviteForm::key($agent->get(heldInvitePath($contact)));
    $done = false;
    DB::listen(function (QueryExecuted $query) use (&$done): void {
        // エージェントのログインのメールアドレスの読み取りには割り込まない
        if (! $done && str_contains($query->sql, 'from `users` where `email` = ?') && $query->bindings === ['jiro@example.com']) {
            $done = true;
            User::factory()->clientContact()->createOne(['email' => 'jiro@example.com']);
        }
    });

    $agent->post(heldInvitePath($contact), [...HELD_JIRO, ...$key])->assertRedirect(heldInvitePath($contact));

    $agent->get(heldInvitePath($contact))->assertSee(InviteEngineer::REGISTERED);
    expect($done)->toBeTrue()
        ->and(Invitation::query()->count())->toBe(0)
        ->and($contact->refresh()->only(['name', 'email', 'user_id']))->toBe(['name' => '鈴木 一郎', 'email' => 'ichiro@example.com', 'user_id' => null]);
});

test('未招待の P の招待は、会社・担当者の順に主キーでロックしてから確かめ、担当者の行、招待の順に書き、最後に、登録済みでないかをロックする読み取りで確かめ直す', function () {
    $contact = heldContact(invited: false);
    actingAs(User::factory()->agent()->createOne());
    $key = InviteForm::key(get(heldInvitePath($contact)));
    $queries = [];
    Event::listen(TransactionBeginning::class, function () use (&$queries): void {
        $queries = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        // デモ中かを見る問い合わせ（ExecPlan 040）は除く。ロックと書き込みの順には関わらない
        if (! DemoQuery::matches($query->sql)) {
            $queries[] = [$query->sql, $query->bindings];
        }
    });

    post(heldInvitePath($contact), [...HELD_JIRO, ...$key])->assertOk();

    $sql = array_column($queries, 0);
    $writes = array_values(preg_grep('/^(insert into|update) `(invitations|client_contacts)`/', $sql) ?: []);
    expect($sql[0] ?? '')->toContain('from `clients`')->toContain('for update')
        ->and($queries[0][1] ?? null)->toBe([$contact->client_id])
        ->and($sql[1] ?? '')->toContain('from `client_contacts`')->toContain('where `client_contacts`.`id` = ?')->toContain('for update')
        ->and($queries[1][1] ?? null)->toBe([$contact->id])
        // 最後の1つは、確定の後に、送った結果を付ける更新（ExecPlan 035 U3）
        ->and($writes)->toHaveCount(3)
        ->and($writes[0] ?? '')->toStartWith('update `client_contacts`')
        ->and($writes[1] ?? '')->toStartWith('insert into `invitations`')
        ->and($sql[count($sql) - 1] ?? '')->toStartWith('update `invitations` set `mail_result` = ?')->toContain('where `invitations`.`id` = ? and `token_hash` = ?')
        ->and($sql[count($sql) - 2] ?? '')->toContain('from `users`')->toContain('lock in share mode');
});

test('登録済み・招待中・同じ会社のほかの担当者のメールアドレスでは、理由を出して招待の画面へ戻し、担当者の行も招待も変わらない', function (string $existing, string $message) {
    $contact = heldContact(invited: false);
    $agent = heldAgent();
    match ($existing) {
        '登録済み' => User::factory()->engineer()->createOne(['email' => 'jiro@example.com']),
        '招待中' => Invitation::factory()->createOne(['email' => 'jiro@example.com']),
        '同じ会社' => ClientContact::factory()->createOne(['client_id' => $contact->client_id, 'email' => 'jiro@example.com']),
        default => throw new RuntimeException("知らない場合: {$existing}"),
    };
    $before = heldRows();

    $agent->post(heldInvitePath($contact), ['name' => '鈴木 二郎', 'email' => 'JIRO@example.com', ...InviteForm::key($agent->get(heldInvitePath($contact)))])->assertRedirect(heldInvitePath($contact));

    $agent->get(heldInvitePath($contact))->assertOk()->assertSee($message)->assertSee('value="鈴木 二郎"', false);
    expect(heldRows())->toBe($before);
})->with([
    ['登録済み', '既に登録されています'],
    ['招待中', '既に招待しています'],
    ['同じ会社', InviteClientContact::CONTACT_EXISTS],
]);

test('入力の誤りは、その担当者の招待の画面へ戻して、理由と入力を出す', function () {
    $contact = heldContact(invited: false);
    $agent = heldAgent();
    $before = heldRows();

    $agent->post(heldInvitePath($contact), ['name' => '', 'email' => 'jiro@example.com', ...InviteForm::key($agent->get(heldInvitePath($contact)))])->assertRedirect(heldInvitePath($contact));

    $agent->get(heldInvitePath($contact))->assertOk()->assertSee('氏名を入力してください。')->assertSee('value="jiro@example.com"', false);
    expect(heldRows())->toBe($before);
});

test('未招待の P の招待の途中で失敗したら、担当者の行も元のまま残り、ログとトレースにリンクの元の値が無い', function () {
    $contact = heldContact(invited: false);
    actingAs(User::factory()->agent()->createOne());
    $key = InviteForm::key(get(heldInvitePath($contact)));
    $before = heldRows();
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
        [$response, $log] = TraceLog::capture(fn (): TestResponse => post(heldInvitePath($contact), [...HELD_JIRO, ...$key]));
    } finally {
        Str::createRandomStringsNormally();
    }

    $response->assertServerError();
    // 乱数はセッションの ID などにも使われるので、招待のハッシュと合うものを元の値とする
    $token = array_values(array_filter($random, fn (string $value): bool => InvitationRules::hash($value) === $hash));
    expect($token)->toHaveCount(1)
        ->and($log)->toContain('ReinviteClientContact->handle(')
        ->and($log)->not->toContain(substr($token[0] ?? '', 0, 12))
        ->and(heldRows())->toBe($before);
});

test('未招待の P の招待の後、招待と担当者の表にも、招待した人のセッションにも、アプリのログにも、リンクの元の値が無い', function () {
    $contact = heldContact(invited: false);
    $agent = heldAgent();
    $key = InviteForm::key($agent->get(heldInvitePath($contact)));

    [$response, $log] = TraceLog::capture(function () use ($agent, $contact, $key): TestResponse {
        $response = $agent->post(heldInvitePath($contact), [...HELD_JIRO, ...$key]);
        // ログを捕まえていることを、同じ間に書いた行で確かめる
        logger()->info('捕まえた');

        return $response;
    });
    $token = Str::afterLast(heldLink($response), '/');
    $session = $agent->storedSession();

    expect(Invitation::query()->sole()->token_hash)->toBe(InvitationRules::hash($token))
        ->and($log)->toContain('捕まえた')
        ->and($log)->not->toContain($token)
        ->and(heldRows())->toContain('jiro@example.com')
        ->and(heldRows())->not->toContain($token)
        ->and($session)->toContain('_token')
        ->and($session)->not->toContain($token);
});

test('招待の後に同じメールアドレスの User ができていたら、登録は使えないリンクの画面になり、再発行は拒否され、取り消しはできる', function () {
    $contact = heldContact();
    $invitation = heldInvitation($contact);
    $agent = heldAgent();
    User::factory()->engineer()->createOne(['email' => 'ICHIRO@example.com']);
    $before = heldRows();
    $users = DB::table('users')->get()->toJson();

    (new SessionClient('10.0.0.2'))->post('/invitations/'.HELD_TOKEN, HELD_REGISTRATION)->assertNotFound()->assertSee('この登録リンクは使えません');
    assertHeldRefused($agent->post(heldReissuePath($contact, $invitation), ['version' => '1']), $agent, $contact, ReissueInvitation::REGISTERED);
    expect(heldRows())->toBe($before);

    $agent->post(heldCancelPath($contact, $invitation), ['_method' => 'DELETE'])->assertRedirect(heldPage($contact));
    $agent->get(heldPage($contact))->assertSee('招待を取り消しました。')->assertSee('未招待');
    expect(Invitation::query()->count())->toBe(0)
        ->and(DB::table('users')->get()->toJson())->toBe($users);
});

test('招待が残ったまま担当者の行が User に結ばれていたら、「利用中」と出し、再発行は断り、取り消しはできて、担当者の行は変わらない', function (string $version) {
    $contact = heldContact();
    $invitation = heldInvitation($contact);
    $contact->user()->associate(User::factory()->clientContact()->createOne())->save();
    $agent = heldAgent();
    $before = heldRows();

    $agent->get(heldPage($contact))->assertOk()->assertSee('利用中')->assertDontSee('さんを招待する')->assertSee('取り消す');
    assertHeldRefused($agent->post(heldReissuePath($contact, $invitation), ['version' => $version]), $agent, $contact, ReissueInvitation::CONTACT_REGISTERED);
    expect(heldRows())->toBe($before);
    $row = $contact->refresh()->getAttributes();

    $agent->post(heldCancelPath($contact, $invitation), ['_method' => 'DELETE'])->assertRedirect(heldPage($contact));
    $agent->get(heldPage($contact))->assertSee('招待を取り消しました。')->assertSee('利用中');
    expect(Invitation::query()->count())->toBe(0)
        ->and($contact->refresh()->getAttributes())->toBe($row);
})->with(['今の版' => '1', '古い版' => '0']);

test('担当者の招待をエンジニアの再発行・取り消しに、エンジニアの招待とほかの担当者（同じ会社・別の会社）の招待を担当者の再発行・取り消しに渡すと 404 で、どの招待も変わらない', function (bool $sameId) {
    $contact = heldContact();
    $other = ClientContact::factory()->createOne(['client_id' => $contact->client_id]);
    $ofOther = Invitation::factory()->forContact($other)->createOne();
    $ofOtherClient = Invitation::factory()->forContact(ClientContact::factory()->createOne())->createOne();
    $ofEngineer = Invitation::factory()->createOne();
    actingAs(User::factory()->agent()->createOne());
    $before = heldRows();

    $paths = $sameId
        ? [heldCancelPath($contact, $ofOther), heldCancelPath($contact, $ofOtherClient), heldCancelPath($contact, $ofEngineer)]
        : ['/agent/engineers/invitations/'.heldInvitation($contact)->uuid];
    foreach ($paths as $path) {
        post("{$path}/reissue", ['version' => 1])->assertNotFound();
        delete($path)->assertNotFound();
    }

    expect(heldRows())->toBe($before);
})->with(['エンジニアの操作へ' => false, '担当者の操作へ' => true]);

test('2人が同じ画面から続けて再発行すると、後の人には理由が出て、先に出たリンクで登録できる。応答の画面の再読み込みも同じ', function () {
    $contact = heldContact();
    $invitation = heldInvitation($contact);
    $first = heldAgent();
    $second = heldAgent('10.0.0.3');
    $path = heldLink($first->post(heldReissuePath($contact, $invitation), ['version' => '1']));
    $before = heldRows();

    foreach ([$second, $first] as $client) {
        assertHeldRefused($client->post(heldReissuePath($contact, $invitation), ['version' => '1']), $client, $contact, ReissueInvitation::ALREADY_REISSUED);
    }
    expect(heldRows())->toBe($before);
    $first->get(heldReissuePath($contact, $invitation))->assertRedirect(heldPage($contact));
    (new SessionClient('10.0.0.2'))->post($path, HELD_REGISTRATION)->assertRedirect('/login');
});

test('版が無い・数でない・配列・先の番号の再発行は、何も変えずに断る', function (array $input) {
    $contact = heldContact();
    $agent = heldAgent();
    $before = heldRows();

    /** @var array<string, string|list<string>> $input */
    assertHeldRefused($agent->post(heldReissuePath($contact, heldInvitation($contact)), $input), $agent, $contact, ReissueInvitation::ALREADY_REISSUED);

    expect(heldRows())->toBe($before);
})->with([
    '無い' => [[]],
    '数でない' => [['version' => '1x']],
    '配列' => [['version' => ['1']]],
    '先の番号' => [['version' => '2']],
]);

test('取り消して招待し直した後に、前の画面から再発行・取り消しを送っても、DB が id を使い回しても、新しい招待は変わらない', function (bool $reusesId) {
    $contact = heldContact();
    $old = heldInvitation($contact);
    $agent = heldAgent();
    $agent->post(heldCancelPath($contact, $old), ['_method' => 'DELETE'])->assertRedirect(heldPage($contact));
    $agent->get(heldPage($contact))->assertOk();
    $path = heldLink($agent->post(heldInvitePath($contact), ['name' => '鈴木 一郎', 'email' => 'ichiro@example.com', ...InviteForm::key($agent->get(heldInvitePath($contact)))]));
    if ($reusesId) {
        DB::table('invitations')->update(['id' => $old->id]);
    }
    $before = heldRows();

    assertHeldRefused($agent->post(heldCancelPath($contact, $old), ['_method' => 'DELETE']), $agent, $contact, HELD_GONE);
    assertHeldRefused($agent->post(heldReissuePath($contact, $old), ['version' => '1']), $agent, $contact, HELD_GONE);

    expect(heldRows())->toBe($before);
    (new SessionClient('10.0.0.2'))->get($path)->assertOk();
})->with(['別の id' => false, '同じ id' => true]);

test('未招待の P の招待の応答の画面を再読み込みしても、招待・担当者の行・User は変わらず、今の状態に合う理由が出る', function (string $state, string $message) {
    $contact = heldContact(invited: false);
    $agent = heldAgent();
    $sent = [...HELD_JIRO, ...InviteForm::key($agent->get(heldInvitePath($contact)))];
    $path = heldLink($agent->post(heldInvitePath($contact), $sent));
    match ($state) {
        '招待中' => null,
        '取り消し' => app(CancelInvitation::class)->handle(heldInvitation($contact)),
        '登録済み' => (new SessionClient('10.0.0.2'))->post($path, HELD_REGISTRATION)->assertRedirect('/login'),
        default => throw new RuntimeException("知らない場合: {$state}"),
    };
    $before = heldRows();

    assertHeldRefused($agent->post(heldInvitePath($contact), $sent), $agent, $contact, $message);

    expect(heldRows())->toBe($before);
    if ($state === '招待中') {
        (new SessionClient('10.0.0.2'))->get($path)->assertOk();
    }
})->with([
    ['招待中', ReinviteClientContact::INVITED],
    ['取り消し', ClientContactInvitationController::RESENT],
    ['登録済み', ReinviteClientContact::REGISTERED],
]);

test('再発行と取り消しは、担当者の行、招待の順に主キーでロックしてから書く', function (bool $reissues) {
    $contact = heldContact();
    $invitation = heldInvitation($contact);
    actingAs(User::factory()->agent()->createOne());
    $queries = [];
    Event::listen(TransactionBeginning::class, function () use (&$queries): void {
        $queries = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });

    $reissues
        ? post(heldReissuePath($contact, $invitation), ['version' => 1])->assertOk()
        : delete(heldCancelPath($contact, $invitation))->assertRedirect(heldPage($contact));

    $sql = array_column($queries, 0);
    $writes = array_values(preg_grep('/^(update|delete from) `invitations`/', $sql) ?: []);
    expect($sql[0] ?? '')->toContain('from `client_contacts`')->toContain('where `client_contacts`.`id` = ?')->toContain('for update')
        ->and($queries[0][1] ?? null)->toBe([$contact->id])
        ->and($sql[1] ?? '')->toContain('from `invitations`')->toContain('where `invitations`.`id` = ?')->toContain('for update')
        ->and($queries[1][1] ?? null)->toBe([$invitation->id])
        // 再発行の最後の1つは、確定の後に、送った結果を付ける更新（ExecPlan 035 U3）
        ->and($writes)->toHaveCount($reissues ? 2 : 1);
    $reissues && expect($writes[1] ?? '')->toStartWith('update `invitations` set `mail_result` = ?')->toContain('where `invitations`.`id` = ? and `token_hash` = ?');
})->with(['再発行' => true, '取り消し' => false]);

test('再発行・取り消しのロックの前に、登録・再発行・取り消しが済むと、招待を書かずに今の状態を伝える', function (string $operation, string $interruption, string $message) {
    $contact = heldContact();
    $invitation = heldInvitation($contact);
    $agent = heldAgent();
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    heldInterrupt(function () use ($interruption, $invitation, &$sql): void {
        match ($interruption) {
            '登録' => app(RegisterInvitedClientContact::class)->handle(HELD_TOKEN, '鈴木 一郎', 'himitsu-no-aikotoba'),
            '再発行' => app(ReissueInvitation::class)->handle($invitation, 1),
            '取り消し' => app(CancelInvitation::class)->handle($invitation),
            default => throw new RuntimeException("知らない割り込み: {$interruption}"),
        };
        $sql = ['割り込みの後'];
    });

    $response = $operation === '再発行'
        ? $agent->post(heldReissuePath($contact, $invitation), ['version' => '1'])
        : $agent->post(heldCancelPath($contact, $invitation), ['_method' => 'DELETE']);

    assertHeldRefused($response, $agent, $contact, $message);
    expect($sql[0] ?? '')->toBe('割り込みの後')
        ->and(preg_grep('/^(update|delete from) `invitations`/', $sql))->toBe([]);
})->with([
    '再発行の前に登録' => ['再発行', '登録', HELD_GONE],
    '再発行の前に再発行' => ['再発行', '再発行', ReissueInvitation::ALREADY_REISSUED],
    '再発行の前に取り消し' => ['再発行', '取り消し', HELD_GONE],
    '取り消しの前に登録' => ['取り消し', '登録', HELD_GONE],
    '取り消しの前に取り消し' => ['取り消し', '取り消し', HELD_GONE],
]);

test('足した操作は、エンジニアと、同じ会社を含むクライアント担当者には、担当者の id の有無によらず 403。未ログインはログイン画面へ送り、行は変わらない', function () {
    $contact = heldContact();
    $uuid = heldInvitation($contact)->uuid;
    $users = [User::factory()->engineer()->createOne(), User::factory()->clientContact()->createOne(), User::factory()->clientContact()->createOne()];
    ClientContact::factory()->for($users[1])->createOne(['client_id' => $contact->client_id]);
    ClientContact::factory()->for($users[2])->createOne();
    $before = heldRows();
    /** @var list<Closure(): TestResponse<Response>> $requests */
    $requests = [];
    foreach ([$contact->id, 999_999] as $id) {
        $base = "/agent/client-contacts/{$id}/invitations";
        array_push($requests,
            fn () => get("{$base}/create"), fn () => post("{$base}/create", HELD_JIRO), fn () => post("{$base}/create"),
            fn () => get("{$base}/{$uuid}/reissue"), fn () => post("{$base}/{$uuid}/reissue", ['version' => 1]), fn () => delete("{$base}/{$uuid}"));
    }

    foreach ($requests as $request) {
        $request()->assertRedirect('/login');
    }
    foreach ($users as $user) {
        actingAs($user);
        foreach ($requests as $request) {
            $request()->assertForbidden();
        }
    }

    expect(heldRows())->toBe($before);
});

test('エージェントもオーナーも、再発行・取り消し・招待ができ、存在しない担当者には 404', function (UserRole $role) {
    $contact = heldContact();
    $invitation = heldInvitation($contact);
    actingAs(User::factory()->createOne(['role' => $role]));

    heldLink(post(heldReissuePath($contact, $invitation), ['version' => 1]));
    delete(heldCancelPath($contact, $invitation))->assertRedirect(heldPage($contact));
    heldLink(post(heldInvitePath($contact), [...HELD_JIRO, ...InviteForm::key(get(heldInvitePath($contact)))]));

    $base = '/agent/client-contacts/999999/invitations';
    get("{$base}/create")->assertNotFound();
    post("{$base}/create", HELD_JIRO)->assertNotFound();
    get("{$base}/{$invitation->uuid}/reissue")->assertNotFound();
    post("{$base}/{$invitation->uuid}/reissue", ['version' => 1])->assertNotFound();
    delete("{$base}/{$invitation->uuid}")->assertNotFound();
})->with([UserRole::Agent, UserRole::Owner]);

test('Policy が拒否すると、エージェントでも、その操作は 403 で何も変わらない', function (string $ability, string $model, string $operation) {
    $contact = heldContact(invited: $operation !== '招待');
    actingAs(User::factory()->agent()->createOne());
    $before = heldRows();
    Gate::before(function (User $user, string $asked, array $arguments) use ($ability, $model): ?bool {
        $target = $arguments[0] ?? null;

        return $asked === $ability && ($target === $model || $target instanceof $model) ? false : null;
    });

    match ($operation) {
        '一覧' => get(heldPage($contact))->assertForbidden(),
        '再発行' => post(heldReissuePath($contact, heldInvitation($contact)), ['version' => 1])->assertForbidden(),
        '取り消し' => delete(heldCancelPath($contact, heldInvitation($contact)))->assertForbidden(),
        '招待' => [get(heldInvitePath($contact))->assertForbidden(), post(heldInvitePath($contact), HELD_JIRO)->assertForbidden()],
        default => throw new RuntimeException("知らない操作: {$operation}"),
    };

    expect(heldRows())->toBe($before);
})->with([
    ['viewAny', Invitation::class, '一覧'],
    ['view', ClientContact::class, '再発行'],
    ['update', Invitation::class, '再発行'],
    ['view', ClientContact::class, '取り消し'],
    ['delete', Invitation::class, '取り消し'],
    ['update', ClientContact::class, '招待'],
    ['create', Invitation::class, '招待'],
]);

test('担当者の一覧は、担当者が増えても問い合わせの数が変わらず、users を読まず、担当者と招待を全列で読まない', function () {
    $contact = heldContact();
    actingAs(User::factory()->agent()->createOne());
    $open = function () use ($contact): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        get(heldPage($contact))->assertOk();
        DB::disableQueryLog();

        return array_map(fn (array $query): string => $query['query'], DB::getQueryLog());
    };
    $before = $open();

    foreach (range(1, 4) as $index) {
        $client = ['client_id' => $contact->client_id];
        ClientContact::factory()->createOne([...$client, 'name' => "未招待{$index}"]);
        Invitation::factory()->forContact(ClientContact::factory()->createOne([...$client, 'name' => "招待中{$index}"]))->createOne();
        ClientContact::factory()->for(User::factory()->clientContact())->createOne([...$client, 'name' => "利用中{$index}"]);
    }
    $after = $open();

    get(heldPage($contact))->assertSeeInOrder(['未招待1', '招待中1', '利用中1', '未招待4', '招待中4', '利用中4']);
    expect($after)->toHaveCount(count($before))
        ->and(preg_grep('/`client_contacts`/', $after))->toHaveCount(1)
        ->and(preg_grep('/from `invitations`/', $after))->toHaveCount(1)
        ->and(preg_grep('/`users`/', $after))->toBe([])
        ->and(preg_grep('/select \\* from `(client_contacts|invitations)`/', $after))->toBe([]);
});

test('再発行と取り消しは、招待の表を全列で読まない', function () {
    $contact = heldContact();
    $invitation = heldInvitation($contact);
    actingAs(User::factory()->agent()->createOne());

    NarrowSelect::assertNarrow(fn () => post(heldReissuePath($contact, $invitation), ['version' => 1])->assertOk(), ['invitations']);
    NarrowSelect::assertNarrow(fn () => delete(heldCancelPath($contact, $invitation))->assertRedirect(heldPage($contact)), ['invitations']);
});

test('担当者がいない会社では、いないことだけを出し、再発行の説明を出さない', function () {
    actingAs(User::factory()->agent()->createOne());

    get('/agent/clients/'.Client::factory()->createOne()->id)->assertOk()->assertSee('クライアント担当者はまだいません。')->assertDontSee('再発行');
});

test('<b> と " を含む氏名が、詳細・再発行・招待の画面で文字として出る', function () {
    $contact = heldContact();
    $name = '<b>一郎</b> "引用"';
    $contact->forceFill(['name' => $name])->save();
    $invitation = heldInvitation($contact);
    $invitation->forceFill(['name' => $name])->save();
    actingAs(User::factory()->agent()->createOne());

    get(heldPage($contact))->assertOk()->assertSee($name)->assertDontSee('<b>', false)->assertSee('aria-label="'.e("再発行する（{$name}）").'"', false);
    post(heldReissuePath($contact, $invitation), ['version' => 1])->assertOk()->assertSee($name)->assertDontSee('<b>', false);
    delete(heldCancelPath($contact, $invitation));
    get(heldInvitePath($contact))->assertOk()->assertSee($name)->assertDontSee('<b>', false);
});

test('担当者の id は、DB が数を文字列で返す構成でも、数として比べられる', function () {
    expect((new Invitation)->setRawAttributes(['client_contact_id' => '3'])->client_contact_id)->toBe(3);
});

test('本番で APP_URL が http:// のとき、新しい担当者の招待も未招待の担当者の招待も、理由を出して断り、行は変わらない', function (bool $new) {
    $contact = heldContact(invited: false);
    $path = $new ? "/agent/clients/{$contact->client_id}/contacts/invitations/create" : heldInvitePath($contact);
    actingAs(User::factory()->agent()->createOne());
    $key = InviteForm::key(get($path)->assertOk());
    $before = heldRows();
    heldEnvironment('production', 'http://tulpa.example.com');

    post($path, [...HELD_JIRO, ...$key, '_token' => HELD_CSRF])->assertRedirect($path);

    $html = (string) get($path)->assertOk()->assertDontSee('name="email"', false)->assertDontSee('登録リンクを作る')->getContent();
    expect(substr_count($html, 'role="alert"'))->toBe(1)
        ->and($html)->toContain('role="alert" class="alert alert-error">'.LinkIssuance::REFUSAL.'</p>')
        ->and(heldRows())->toBe($before);
})->with(['新しい担当者' => true, '未招待の担当者' => false]);

test('本番で APP_URL が http:// のとき、再発行は理由を出して断り、ボタンも出さず、行は変わらない。取り消しはできる', function () {
    $contact = heldContact();
    $invitation = heldInvitation($contact);
    actingAs(User::factory()->agent()->createOne());
    $before = heldRows();
    heldEnvironment('production', 'http://tulpa.example.com');

    post(heldReissuePath($contact, $invitation), ['version' => 1, '_token' => HELD_CSRF])->assertRedirect(heldPage($contact));
    $html = (string) get(heldPage($contact))->assertOk()->assertDontSee('再発行する')->assertSee('取り消す（鈴木 一郎）')->getContent();
    expect(substr_count($html, 'role="alert"'))->toBe(1)
        ->and($html)->toContain('role="alert" class="alert alert-error">'.LinkIssuance::REFUSAL.'</p>')
        ->and(heldRows())->toBe($before);

    delete(heldCancelPath($contact, $invitation), ['_token' => HELD_CSRF])->assertRedirect(heldPage($contact));
    get(heldPage($contact))->assertOk()->assertSee('招待を取り消しました。')->assertSee('未招待');
    expect(Invitation::query()->count())->toBe(0);
});

test('本番で https:// のときと、本番でない http:// のときは、招待も再発行も招待のし直しもできる', function (string $environment, string $url) {
    $contact = heldContact();
    $invitation = heldInvitation($contact);
    $new = "/agent/clients/{$contact->client_id}/contacts/invitations/create";
    $csrf = ['_token' => HELD_CSRF];
    actingAs(User::factory()->agent()->createOne());
    heldEnvironment($environment, $url);

    get(heldPage($contact))->assertOk()->assertDontSee('role="alert"', false)->assertSee('再発行する');
    heldLink(post(heldReissuePath($contact, $invitation), ['version' => 1, ...$csrf]));
    delete(heldCancelPath($contact, $invitation), $csrf)->assertRedirect(heldPage($contact));
    heldLink(post(heldInvitePath($contact), ['name' => '鈴木 一郎', 'email' => 'ichiro@example.com', ...$csrf, ...InviteForm::key(get(heldInvitePath($contact)))]));
    heldLink(post($new, [...HELD_JIRO, ...$csrf, ...InviteForm::key(get($new))]));
    expect(Invitation::query()->count())->toBe(2);
})->with([
    '本番で https://' => ['production', 'https://tulpa.example.com'],
    '本番でなく http://' => ['local', 'http://localhost'],
]);

test('画面を通さず操作を呼んでも、出せない設定では、担当者の行も招待も変わらない', function (Closure $issue) {
    $invited = heldContact();
    $contact = ClientContact::factory()->createOne()->refresh();
    $before = heldRows();
    heldEnvironment('production', 'http://tulpa.example.com');

    expect(fn () => $issue($contact, heldInvitation($invited)))->toThrow(LinkNotIssuableException::class, LinkIssuance::REFUSAL)
        ->and(heldRows())->toBe($before);
})->with([
    '招待' => [fn (ClientContact $contact) => app(InviteClientContact::class)->handle(Client::query()->whereKey($contact->client_id)->sole(), '鈴木 二郎', 'jiro@example.com')],
    '招待のし直し' => [fn (ClientContact $contact) => app(ReinviteClientContact::class)->handle($contact, '鈴木 二郎', 'jiro@example.com')],
    '再発行' => [fn (ClientContact $contact, Invitation $invitation) => app(ReissueInvitation::class)->handle($invitation, 1)],
]);
