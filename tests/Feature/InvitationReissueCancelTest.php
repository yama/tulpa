<?php

use App\Actions\CancelInvitation;
use App\Actions\InvitationRules;
use App\Actions\RegisterInvitedEngineer;
use App\Actions\ReissueInvitation;
use App\Enums\UserRole;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use App\View\OneTimeForm;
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

// 招待中の一覧と、登録リンクの再発行・取り消し・送り直し（ExecPlan 023 U2。access-control-and-roles.md「6.7」、open-questions.md「2.8」）。
// 招待の作成は EngineerInvitationTest、本人の登録は InvitationRegistrationTest

uses(RefreshDatabase::class);

const LISTED_INDEX = '/agent/engineers';

const LISTED_CREATE = '/agent/engineers/invitations/create';

const LISTED_TOKEN = 'ListedListedListedListedListedListedList';

const LISTED_REGISTRATION = ['name' => '山田 はなこ', 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba'];

const LISTED_GONE = 'この招待はもうありません。登録が済んだか、取り消されています。';

/**
 * 時刻を 2027-01-05 10:00:00 に固定し、「山田 花子」の招待を作る
 *
 * @param  array<string, mixed>  $attributes
 */
function listedInvitation(array $attributes = []): Invitation
{
    listedTravel('2027-01-05 10:00:00');

    return Invitation::factory()->withToken(LISTED_TOKEN)
        ->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', ...$attributes])->refresh();
}

function listedTravel(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

/**
 * エージェントでログインした利用者（クッキーだけでつなぐ。未ログインの本人と行き来するため）
 */
function listedAgent(string $ip = '10.0.0.1'): SessionClient
{
    $client = new SessionClient($ip);
    $client->post('/login', ['email' => User::factory()->agent()->createOne()->email, 'password' => 'password'])->assertRedirect('/');

    return $client;
}

function listedReissuePath(Invitation $invitation): string
{
    return "/agent/engineers/invitations/{$invitation->uuid}/reissue";
}

function listedCancelPath(Invitation $invitation): string
{
    return "/agent/engineers/invitations/{$invitation->uuid}";
}

/**
 * 発行・再発行の応答の画面に出た登録リンクのパス
 *
 * @param  TestResponse<Response>  $response
 */
function listedLink(TestResponse $response): string
{
    $html = (string) $response->assertOk()->assertHeader('Cache-Control')->getContent();
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(preg_match_all('~>http[^<\s]*(/invitations/[^<\s]+)</p>~', $html, $matches))->toBe(1);

    return $matches[1][0] ?? '';
}

/**
 * 一覧へ戻され、開くと、その理由だけが誤りとして出る
 *
 * @param  TestResponse<Response>  $response
 */
function assertListedRefused(TestResponse $response, SessionClient $client, string $message): void
{
    $response->assertRedirect(LISTED_INDEX);
    $html = (string) $client->get(LISTED_INDEX)->assertOk()->getContent();

    expect(substr_count($html, 'role="alert"'))->toBe(1)
        ->and($html)->toContain('role="alert" class="alert alert-error">'.$message.'</p>');
}

/**
 * @return list<array<array-key, mixed>>
 */
function listedRows(): array
{
    return array_values(DB::table('invitations')->orderBy('id')->get()->map(fn (object $row) => get_object_vars($row))->all());
}

/**
 * 最初のトランザクションが始まった直後（ロックの前）に1回だけ割り込む
 */
function listedInterrupt(Closure $action): void
{
    $done = false;
    Event::listen(TransactionBeginning::class, function () use (&$done, $action): void {
        if (! $done) {
            $done = true;
            $action();
        }
    });
}

test('正常系の通し: 期限切れの招待が一覧に出て、再発行した新しいリンクで登録でき、古いリンクは使えない。登録の後は招待中から消え、エンジニアに出る', function () {
    listedInvitation();
    $agent = listedAgent();
    $guest = new SessionClient('10.0.0.2');

    $agent->get(LISTED_INDEX)->assertOk()->assertSee('2027-01-12 10:00')->assertDontSee('期限切れ）');
    listedTravel('2027-01-13 09:00:00');
    // 前のセッションは切れている
    $agent = listedAgent();
    $html = (string) $agent->get(LISTED_INDEX)->assertOk()->assertSee('山田 花子')->assertSee('hanako@example.com')
        ->assertSee('2027-01-12 10:00（期限切れ）')->assertDontSee('招待中の人はいません。')->getContent();
    expect(preg_match('~action="[^"]*(/agent/engineers/invitations/[^"]+/reissue)">.*?name="version" value="(\d+)"~s', $html, $matches))->toBe(1);

    $issued = $agent->post($matches[1] ?? '', ['version' => $matches[2] ?? ''])->assertSee('2027-01-20 09:00')->assertSee('前に渡したリンクは、もう使えません。');
    $path = listedLink($issued);

    $guest->get('/invitations/'.LISTED_TOKEN)->assertNotFound()->assertSee('この登録リンクは使えません')->assertSee('エージェント側の人に連絡');
    $guest->get($path)->assertOk()->assertSee('hanako@example.com');
    $guest->post($path, LISTED_REGISTRATION)->assertRedirect('/login');

    $agent->get(LISTED_INDEX)->assertOk()->assertSee('招待中の人はいません。')->assertSee('山田 はなこ')->assertDontSee('エンジニアはまだ登録されていません。');
    expect(listedRows())->toBe([])
        ->and(Engineer::query()->count())->toBe(1);
});

test('期限の前に再発行しても、古いリンクはすぐ使えなくなり、招待は1件のまま、氏名・メールアドレス・uuid は変わらない', function () {
    $invitation = listedInvitation();
    $agent = listedAgent();
    listedTravel('2027-01-05 11:30:00');

    $path = listedLink($agent->post(listedReissuePath($invitation), ['version' => '1', 'name' => '別の人', 'email' => 'other@example.com']));

    (new SessionClient('10.0.0.2'))->get('/invitations/'.LISTED_TOKEN)->assertNotFound();
    $after = Invitation::query()->sole();
    expect($after->only(['id', 'uuid', 'name', 'email', 'engineer_lead_id']))->toBe($invitation->only(['id', 'uuid', 'name', 'email', 'engineer_lead_id']))
        ->and($after->version)->toBe(2)
        ->and($after->expires_at->toDateTimeString())->toBe('2027-01-12 11:30:00')
        ->and($after->token_hash)->toBe(InvitationRules::hash(Str::afterLast($path, '/')));
});

test('再発行の応答の画面の再読み込みと、再発行の前から開いていた一覧からの再発行は、何も変えずに一覧へ戻して伝え、先のリンクで登録できる。開き直した一覧からは、もう一度再発行できる', function () {
    $invitation = listedInvitation();
    $agent = listedAgent();
    $other = listedAgent('10.0.0.3');
    $path = listedLink($agent->post(listedReissuePath($invitation), ['version' => '1']));
    $rows = listedRows();
    listedTravel('2027-01-05 11:00:00');

    // 自分の画面の再読み込みと、ほかの人の古い一覧
    foreach ([$agent, $other] as $client) {
        assertListedRefused($client->post(listedReissuePath($invitation), ['version' => '1']), $client, ReissueInvitation::ALREADY_REISSUED);
    }
    expect(listedRows())->toBe($rows);
    (new SessionClient('10.0.0.2'))->get($path)->assertOk();

    // 開き直した一覧の版で、ほかの人がさらに再発行できる。その後の自分の再読み込みにも、今の状態と食い違わない同じ文が出る
    $second = listedLink($other->post(listedReissuePath($invitation), ['version' => '2']));
    assertListedRefused($agent->post(listedReissuePath($invitation), ['version' => '1']), $agent, ReissueInvitation::ALREADY_REISSUED);
    (new SessionClient('10.0.0.2'))->get($path)->assertNotFound();
    (new SessionClient('10.0.0.2'))->post($second, LISTED_REGISTRATION)->assertRedirect('/login');
});

test('版が無い・数でない・配列・先の番号の再発行は、何も変えずに断る', function (array $input) {
    $invitation = listedInvitation();
    $agent = listedAgent();
    $rows = listedRows();

    /** @var array<string, string|list<string>> $input */
    assertListedRefused($agent->post(listedReissuePath($invitation), $input), $agent, ReissueInvitation::ALREADY_REISSUED);

    expect(listedRows())->toBe($rows);
})->with([
    '無い' => [[]],
    '数でない' => [['version' => '1x']],
    '配列' => [['version' => ['1']]],
    '先の番号' => [['version' => '2']],
]);

test('発行の応答の画面を再読み込みすると、招待が残っていても、取り消されていても、登録が済んでいても、招待を作らず、入力し直すことを伝える。入力し直せば招待できる', function (string $state) {
    listedTravel('2027-01-05 10:00:00');
    $agent = listedAgent();
    $sent = ['name' => '山田 花子', 'email' => 'hanako@example.com', ...InviteForm::key($agent->get(LISTED_CREATE))];
    $path = listedLink($agent->post(LISTED_CREATE, $sent));
    $invitation = Invitation::query()->sole();
    match ($state) {
        '招待中' => null,
        // 取り消すのは、別の人の別の画面でもよい
        '取り消し' => listedAgent('10.0.0.3')->post(listedCancelPath($invitation), ['_method' => 'DELETE'])->assertRedirect(LISTED_INDEX),
        '登録済み' => (new SessionClient('10.0.0.2'))->post($path, LISTED_REGISTRATION)->assertRedirect('/login'),
        default => throw new RuntimeException("知らない場合: {$state}"),
    };
    $rows = listedRows();
    $users = User::query()->orderBy('id')->get()->toArray();

    $agent->post(LISTED_CREATE, $sent)->assertRedirect(LISTED_CREATE);

    $page = $agent->get(LISTED_CREATE)->assertOk()->assertSee('招待は作っていません')->assertSee('もう一度招待するなら、入力し直してください。')->assertDontSee('hanako@example.com');
    expect(substr_count((string) $page->getContent(), 'role="alert"'))->toBe(1)
        ->and(listedRows())->toBe($rows)
        ->and(User::query()->orderBy('id')->get()->toArray())->toBe($users);

    // その画面から入力し直した送信は、ふつうに受け付ける（招待中・登録済みなら、別の人を招待する）
    $email = $state === '取り消し' ? 'hanako@example.com' : 'jiro@example.com';
    listedLink($agent->post(LISTED_CREATE, ['name' => '入力し直し', 'email' => $email, ...InviteForm::key($page)]));
    expect(Invitation::query()->where('email', $email)->count())->toBe(1);
})->with(['招待中', '取り消し', '登録済み']);

test('入力の誤りで戻された後の送り直しも、「戻る」で前の画面から直した送り直しも、受け付ける', function (bool $back) {
    $agent = listedAgent();
    $first = InviteForm::key($agent->get(LISTED_CREATE));
    $agent->post(LISTED_CREATE, ['name' => '', 'email' => 'hanako@example.com', ...$first])->assertRedirect(LISTED_CREATE);
    $returned = InviteForm::key($agent->get(LISTED_CREATE)->assertOk()->assertSee('氏名を入力してください。'));
    expect($returned)->not->toBe($first);

    listedLink($agent->post(LISTED_CREATE, ['name' => '山田 花子', 'email' => 'hanako@example.com', ...($back ? $first : $returned)]));

    expect(Invitation::query()->count())->toBe(1);
})->with(['戻された画面' => false, '前の画面' => true]);

test('招待中のメールアドレスで断られた後、「戻る」で前の画面からメールアドレスを直して送っても、受け付ける', function () {
    listedInvitation();
    $agent = listedAgent();
    $key = InviteForm::key($agent->get(LISTED_CREATE));
    $agent->post(LISTED_CREATE, ['name' => '佐藤 次郎', 'email' => 'hanako@example.com', ...$key])->assertRedirect(LISTED_CREATE);
    $agent->get(LISTED_CREATE)->assertSee('既に招待しています。');

    listedLink($agent->post(LISTED_CREATE, ['name' => '佐藤 次郎', 'email' => 'jiro@example.com', ...$key]));

    expect(Invitation::query()->count())->toBe(2);
});

test('2つ並べて開いた招待の画面は、どちらからも1回ずつ招待できる', function () {
    $agent = listedAgent();
    $keys = [InviteForm::key($agent->get(LISTED_CREATE)), InviteForm::key($agent->get(LISTED_CREATE))];

    foreach ($keys as $index => $key) {
        listedLink($agent->post(LISTED_CREATE, ['name' => '並べて', 'email' => "tab{$index}@example.com", ...$key]));
    }

    expect(Invitation::query()->count())->toBe(2);
});

test('印の無い・でたらめな・文字列でない・ほかの人の印の送信では、招待を作らない', function (string $case) {
    $agent = listedAgent();
    $agent->get(LISTED_CREATE)->assertOk();
    $key = match ($case) {
        '無い' => [],
        'でたらめ' => [OneTimeForm::FIELD => 'x'],
        '文字列でない' => [OneTimeForm::FIELD => ['x']],
        'ほかの人' => InviteForm::key(listedAgent('10.0.0.3')->get(LISTED_CREATE)),
        default => throw new RuntimeException("知らない場合: {$case}"),
    };

    $agent->post(LISTED_CREATE, ['name' => '山田 花子', 'email' => 'hanako@example.com', ...$key])->assertRedirect(LISTED_CREATE);

    expect(Invitation::query()->count())->toBe(0);
})->with(['無い', 'でたらめ', '文字列でない', 'ほかの人']);

test('招待の画面を開くだけでは、印は増え続けない。新しい20画面の分だけを残す', function () {
    $agent = listedAgent();
    $keys = array_map(fn (): array => InviteForm::key($agent->get(LISTED_CREATE)), range(1, 21));

    $agent->post(LISTED_CREATE, ['name' => '最も古い', 'email' => 'old@example.com', ...$keys[0]])->assertRedirect(LISTED_CREATE);
    listedLink($agent->post(LISTED_CREATE, ['name' => '残る中で古い', 'email' => 'kept@example.com', ...$keys[1]]));

    expect(Invitation::query()->sole()->email)->toBe('kept@example.com');
});

test('取り消すと、一覧から消えてそのことが出て、リンクは使えなくなり、同じメールアドレスをもう一度招待できる。ほかの招待は変わらない', function () {
    $invitation = listedInvitation();
    Invitation::factory()->createOne(['name' => '佐藤 次郎', 'email' => 'jiro@example.com']);
    $agent = listedAgent();

    $agent->post(listedCancelPath($invitation), ['_method' => 'DELETE'])->assertRedirect(LISTED_INDEX);

    $agent->get(LISTED_INDEX)->assertOk()->assertSee('招待を取り消しました。')->assertDontSee('hanako@example.com')->assertSee('jiro@example.com');
    (new SessionClient('10.0.0.2'))->get('/invitations/'.LISTED_TOKEN)->assertNotFound();
    listedLink($agent->post(LISTED_CREATE, ['name' => '山田 花子', 'email' => 'hanako@example.com', ...InviteForm::key($agent->get(LISTED_CREATE))]));
    expect(Invitation::query()->pluck('email')->all())->toEqualCanonicalizing(['jiro@example.com', 'hanako@example.com']);
});

test('同じ取り消しの2回目は、招待がもう無いことを伝える。同じメールアドレスで作り直した招待は、DB が id を使い回しても、古い画面からの取り消しと再発行では変わらない', function (bool $reusesId) {
    $old = listedInvitation();
    $agent = listedAgent();
    $agent->post(listedCancelPath($old), ['_method' => 'DELETE'])->assertRedirect(LISTED_INDEX);
    $agent->get(LISTED_INDEX)->assertOk();
    assertListedRefused($agent->post(listedCancelPath($old), ['_method' => 'DELETE']), $agent, LISTED_GONE);

    listedLink($agent->post(LISTED_CREATE, ['name' => '山田 花子', 'email' => 'hanako@example.com', ...InviteForm::key($agent->get(LISTED_CREATE))]));
    if ($reusesId) {
        DB::table('invitations')->update(['id' => $old->id]);
    }
    $rows = listedRows();
    // 版も同じ（1）なので、版だけでは見分けられない
    expect($rows[0]['version'] ?? null)->toBe($old->version)
        ->and(($rows[0]['id'] ?? null) === $old->id)->toBe($reusesId);

    assertListedRefused($agent->post(listedCancelPath($old), ['_method' => 'DELETE']), $agent, LISTED_GONE);
    assertListedRefused($agent->post(listedReissuePath($old), ['version' => '1']), $agent, LISTED_GONE);
    expect(listedRows())->toBe($rows);
})->with(['別の id' => false, '同じ id' => true]);

test('登録か取り消しが先に済んだ招待を、開いたままの一覧から再発行・取り消しすると、一覧へ戻って招待がもう無いことが出て、できた User と Engineer は変わらない', function (bool $registered) {
    $invitation = listedInvitation();
    $agent = listedAgent();
    $registered
        ? (new SessionClient('10.0.0.2'))->post('/invitations/'.LISTED_TOKEN, LISTED_REGISTRATION)->assertRedirect('/login')
        : app(CancelInvitation::class)->handle($invitation);
    $before = [DB::table('users')->get()->toJson(), DB::table('engineers')->get()->toJson()];

    assertListedRefused($agent->post(listedReissuePath($invitation), ['version' => '1']), $agent, LISTED_GONE);
    assertListedRefused($agent->post(listedCancelPath($invitation), ['_method' => 'DELETE']), $agent, LISTED_GONE);

    expect([DB::table('users')->get()->toJson(), DB::table('engineers')->get()->toJson()])->toBe($before)
        ->and(Engineer::query()->count())->toBe($registered ? 1 : 0)
        ->and(listedRows())->toBe([]);
})->with(['登録' => true, '取り消し' => false]);

test('招待の後に同じメールアドレスの User ができていたら、再発行は登録済みという理由で断り、取り消しはできて、その User は変わらない', function (string $version) {
    $invitation = listedInvitation();
    $agent = listedAgent();
    $user = User::factory()->clientContact()->createOne(['email' => 'HANAKO@example.com'])->refresh();
    $before = $user->getAttributes();
    $rows = listedRows();

    // 古い版でも、もう一度再発行するようには案内しない（再発行できないため）
    assertListedRefused($agent->post(listedReissuePath($invitation), ['version' => $version]), $agent, ReissueInvitation::REGISTERED);
    expect(listedRows())->toBe($rows);

    $agent->post(listedCancelPath($invitation), ['_method' => 'DELETE'])->assertRedirect(LISTED_INDEX);
    $agent->get(LISTED_INDEX)->assertSee('招待を取り消しました。');
    expect(listedRows())->toBe([])
        ->and($user->refresh()->getAttributes())->toBe($before);
})->with(['今の版' => '1', '古い版' => '0']);

test('招待の後に、招待の見込みが別の Engineer に結ばれていたら、再発行は正式登録済みという理由で断って招待を変えず、取り消しはできて、その Engineer は変わらない', function (string $version) {
    $lead = EngineerLead::factory()->createOne();
    $invitation = listedInvitation(['engineer_lead_id' => $lead->id]);
    $agent = listedAgent();
    $engineer = Engineer::factory()->createOne(['engineer_lead_id' => $lead->id])->refresh();
    $before = $engineer->getAttributes();
    $rows = listedRows();

    assertListedRefused($agent->post(listedReissuePath($invitation), ['version' => $version]), $agent, ReissueInvitation::LEAD_REGISTERED);
    expect(listedRows())->toBe($rows);

    $agent->post(listedCancelPath($invitation), ['_method' => 'DELETE'])->assertRedirect(LISTED_INDEX);
    $agent->get(LISTED_INDEX)->assertSee('招待を取り消しました。');
    expect(listedRows())->toBe([])
        ->and($engineer->refresh()->getAttributes())->toBe($before);
})->with(['今の版' => '1', '古い版' => '0']);

test('見込みに結んだ招待も結んでいない招待も、ほかの見込みやエンジニアの登録の有無によらず再発行できる', function (bool $hasLead) {
    $invitation = listedInvitation(['engineer_lead_id' => $hasLead ? EngineerLead::factory()->createOne()->id : null]);
    Engineer::factory()->createOne(['engineer_lead_id' => EngineerLead::factory()->createOne()->id]);
    Engineer::factory()->createOne(['engineer_lead_id' => null]);

    listedLink(listedAgent()->post(listedReissuePath($invitation), ['version' => '1']));
    expect(Invitation::query()->sole()->version)->toBe(2);
})->with(['結んだ招待' => true, '結んでいない招待' => false]);

test('再発行と取り消しは、招待の行を主キーでロックしてから読み、書く', function (bool $reissues) {
    $invitation = listedInvitation();
    actingAs(User::factory()->agent()->createOne());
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

    $reissues
        ? post(listedReissuePath($invitation), ['version' => 1])->assertOk()
        : delete(listedCancelPath($invitation))->assertRedirect(LISTED_INDEX);

    $sql = array_column($queries, 0);
    expect($sql[0] ?? '')->toContain('from `invitations`')->toContain('where `invitations`.`id` = ?')->toContain('for update')
        ->and($queries[0][1] ?? null)->toBe([$invitation->id])
        ->and($sql[$reissues ? 2 : 1] ?? '')->toStartWith($reissues ? 'update `invitations`' : 'delete from `invitations`')
        // 再発行の最後の1つは、確定の後に、送った結果を付ける更新（ExecPlan 035 U3）
        ->and($sql)->toHaveCount($reissues ? 4 : 2);
    $reissues && expect($sql[3] ?? '')->toStartWith('update `invitations` set `mail_result` = ?')->toContain('where `invitations`.`id` = ? and `token_hash` = ?');
})->with(['再発行' => true, '取り消し' => false]);

test('登録のロックの前に再発行か取り消しが済むと、登録は使えないリンクの画面になり、User を作らない', function (bool $reissued) {
    $invitation = listedInvitation();
    listedInterrupt(fn () => $reissued
        ? app(ReissueInvitation::class)->handle($invitation, 1)
        : app(CancelInvitation::class)->handle($invitation));
    $inserts = 0;
    DB::listen(function (QueryExecuted $query) use (&$inserts): void {
        $inserts += str_contains($query->sql, 'insert into `users`') ? 1 : 0;
    });

    post('/invitations/'.LISTED_TOKEN, LISTED_REGISTRATION)->assertNotFound()->assertSee('この登録リンクは使えません');

    // 割り込みは登録のトランザクションの中で起きて一緒に巻き戻るので、件数でなく、書こうとしなかったことを見る
    expect($inserts)->toBe(0);
})->with(['再発行' => true, '取り消し' => false]);

test('再発行・取り消しのロックの前に、登録・再発行・取り消しが済むと、招待を書かずに今の状態を伝える', function (string $operation, string $interruption, string $message) {
    $invitation = listedInvitation();
    $agent = listedAgent();
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    listedInterrupt(function () use ($interruption, $invitation, &$sql): void {
        match ($interruption) {
            '登録' => app(RegisterInvitedEngineer::class)->handle(LISTED_TOKEN, '山田 はなこ', 'himitsu-no-aikotoba'),
            '再発行' => app(ReissueInvitation::class)->handle($invitation, 1),
            '取り消し' => app(CancelInvitation::class)->handle($invitation),
            default => throw new RuntimeException("知らない割り込み: {$interruption}"),
        };
        $sql = ['割り込みの後'];
    });

    $response = $operation === '再発行'
        ? $agent->post(listedReissuePath($invitation), ['version' => '1'])
        : $agent->post(listedCancelPath($invitation), ['_method' => 'DELETE']);

    assertListedRefused($response, $agent, $message);
    expect($sql[0] ?? '')->toBe('割り込みの後')
        ->and(preg_grep('/^(update|delete from) `invitations`/', $sql))->toBe([]);
})->with([
    '再発行の前に登録' => ['再発行', '登録', LISTED_GONE],
    '再発行の前に再発行' => ['再発行', '再発行', ReissueInvitation::ALREADY_REISSUED],
    '再発行の前に取り消し' => ['再発行', '取り消し', LISTED_GONE],
    '取り消しの前に登録' => ['取り消し', '登録', LISTED_GONE],
    '取り消しの前に取り消し' => ['取り消し', '取り消し', LISTED_GONE],
]);

test('画面の招待を探した後、ロックの前に、同じ id の別の招待に差し替わっていたら、再発行も取り消しも、その招待を書かずに断る', function (bool $reissues) {
    $invitation = listedInvitation();
    $agent = listedAgent();
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    listedInterrupt(function () use ($invitation, &$sql): void {
        DB::table('invitations')->delete();
        Invitation::factory()->createOne(['id' => $invitation->id, 'email' => 'hanako@example.com']);
        $sql = ['割り込みの後'];
    });

    $response = $reissues
        ? $agent->post(listedReissuePath($invitation), ['version' => '1'])
        : $agent->post(listedCancelPath($invitation), ['_method' => 'DELETE']);

    assertListedRefused($response, $agent, LISTED_GONE);
    // 割り込みは操作のトランザクションの中で起きて一緒に巻き戻るので、行でなく、書こうとしなかったことを見る
    expect($sql[0] ?? '')->toBe('割り込みの後')
        ->and(preg_grep('/^(update|delete from) `invitations`/', $sql))->toBe([]);
})->with(['再発行' => true, '取り消し' => false]);

test('版は、DB が数を文字列で返す構成でも、数として比べられる', function () {
    expect((new Invitation)->setRawAttributes(['version' => '3'])->version)->toBe(3);
});

test('再発行と取り消しは、エンジニアとクライアント担当者には、招待が有っても無くても 403、未ログインはログイン画面へ送り、招待は変わらない', function () {
    $invitation = listedInvitation();
    $rows = listedRows();
    $paths = [listedCancelPath($invitation), '/agent/engineers/invitations/'.InvitationRules::newUuid()];

    foreach ($paths as $path) {
        post("{$path}/reissue", ['version' => 1])->assertRedirect('/login');
        get("{$path}/reissue")->assertRedirect('/login');
        delete($path)->assertRedirect('/login');
    }
    foreach ([UserRole::Engineer, UserRole::ClientContact] as $role) {
        actingAs(User::factory()->createOne(['role' => $role]));
        foreach ($paths as $path) {
            post("{$path}/reissue", ['version' => 1])->assertForbidden();
            get("{$path}/reissue")->assertForbidden();
            delete($path)->assertForbidden();
        }
        get(LISTED_INDEX)->assertForbidden();
    }

    expect(listedRows())->toBe($rows);
});

test('オーナーも、招待中の一覧を見て、再発行し、取り消せる', function () {
    $invitation = listedInvitation();
    actingAs(User::factory()->owner()->createOne());

    get(LISTED_INDEX)->assertOk()->assertSee('hanako@example.com');
    listedLink(post(listedReissuePath($invitation), ['version' => 1]));
    delete(listedCancelPath($invitation))->assertRedirect(LISTED_INDEX);

    expect(listedRows())->toBe([]);
});

test('Policy の viewAny・update・delete が拒否すると、エージェントでも、一覧・再発行・取り消しがそれぞれ 403', function (string $denied) {
    $invitation = listedInvitation();
    $rows = listedRows();
    actingAs(User::factory()->agent()->createOne());
    Gate::before(function (User $user, string $ability, array $arguments) use ($denied, $invitation): ?bool {
        $target = $arguments[0] ?? null;

        return $ability === $denied && ($target === Invitation::class || ($target instanceof Invitation && $target->is($invitation))) ? false : null;
    });

    match ($denied) {
        'viewAny' => get(LISTED_INDEX)->assertForbidden(),
        'update' => post(listedReissuePath($invitation), ['version' => 1])->assertForbidden(),
        'delete' => delete(listedCancelPath($invitation))->assertForbidden(),
        default => throw new RuntimeException("知らない操作: {$denied}"),
    };

    expect(listedRows())->toBe($rows);
})->with(['viewAny', 'update', 'delete']);

test('再発行の画面の URL を開き直しても、何も変えずに一覧へ送る', function () {
    $invitation = listedInvitation();
    $rows = listedRows();
    actingAs(User::factory()->agent()->createOne());

    get(listedReissuePath($invitation))->assertRedirect(LISTED_INDEX);

    expect(listedRows())->toBe($rows);
});

test('再発行の後も、招待の表・再発行した人のセッション・アプリのログに、リンクの元の値が無い', function () {
    $invitation = listedInvitation();
    $agent = listedAgent();

    [$response, $log] = TraceLog::capture(function () use ($agent, $invitation): TestResponse {
        $response = $agent->post(listedReissuePath($invitation), ['version' => '1']);
        logger()->info('捕まえた');

        return $response;
    });
    $token = Str::afterLast(listedLink($response), '/');
    $rows = json_encode(listedRows(), JSON_THROW_ON_ERROR);
    $session = $agent->storedSession();

    expect($log)->toContain('捕まえた')
        ->and($log)->not->toContain($token)
        ->and($rows)->toContain('hanako@example.com')
        ->and($rows)->not->toContain($token)
        ->and($session)->toContain('_token')
        ->and($session)->not->toContain($token);
});

test('再発行の途中で例外が起きると、前のリンクが使えるまま残り、ログとトレースに新しいリンクの元の値が無い', function () {
    $invitation = listedInvitation();
    $rows = listedRows();
    actingAs(User::factory()->agent()->createOne());
    $random = [];
    Str::createRandomStringsUsing(function (int $length) use (&$random): string {
        return $random[] = substr(bin2hex(random_bytes(max(1, $length))), 0, $length);
    });
    $hash = null;
    Event::listen('eloquent.updated: '.Invitation::class, function (Invitation $updated) use (&$hash): never {
        $hash = $updated->token_hash;
        throw new RuntimeException('更新の途中の失敗（テスト）');
    });

    try {
        [$response, $log] = TraceLog::capture(fn (): TestResponse => post(listedReissuePath($invitation), ['version' => 1]));
    } finally {
        Str::createRandomStringsNormally();
    }

    $response->assertServerError();
    $token = array_values(array_filter($random, fn (string $value): bool => InvitationRules::hash($value) === $hash));
    expect($token)->toHaveCount(1)
        ->and($log)->toContain('ReissueInvitation->handle(Object(')
        ->and($log)->not->toContain(substr($token[0] ?? '', 0, 12))
        ->and(listedRows())->toBe($rows);
});

test('<b> と " を含む氏名が、一覧と再発行の画面で文字として出る', function () {
    $invitation = listedInvitation(['name' => '<b>花子</b> "引用"']);
    actingAs(User::factory()->agent()->createOne());

    get(LISTED_INDEX)->assertOk()->assertSee('<b>花子</b> "引用"')->assertDontSee('<b>', false)
        ->assertSee('aria-label="'.e('再発行する（<b>花子</b> "引用"）').'"', false);
    post(listedReissuePath($invitation), ['version' => 1])->assertOk()->assertSee('<b>花子</b> "引用"')->assertDontSee('<b>', false);
});

test('一覧・再発行・取り消しは、users と招待の表を全列で読まない', function () {
    $invitation = listedInvitation();
    actingAs(User::factory()->agent()->createOne());

    NarrowSelect::assertNarrow(fn () => get(LISTED_INDEX)->assertOk(), ['invitations']);
    NarrowSelect::assertNarrow(fn () => post(listedReissuePath($invitation), ['version' => 1])->assertOk(), ['users', 'invitations']);
    NarrowSelect::assertNarrow(fn () => delete(listedCancelPath($invitation))->assertRedirect(LISTED_INDEX), ['invitations']);
});
