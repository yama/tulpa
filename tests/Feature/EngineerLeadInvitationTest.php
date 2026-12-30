<?php

use App\Actions\CancelInvitation;
use App\Actions\InviteEngineer;
use App\Enums\UserRole;
use App\Exceptions\EngineerLeadNotInvitableException;
use App\Http\Controllers\Agent\EngineerInvitationController;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\SkillSheet;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\InviteForm;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;
use Tests\Support\SessionClient;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// 見込みエンジニアを招待し、正式登録に結ぶ（ExecPlan 023 U3。access-control-and-roles.md「6.7」、open-questions.md「2.8」）。
// 見込みを選ばない招待は EngineerInvitationTest、再発行と取り消しは InvitationReissueCancelTest

uses(RefreshDatabase::class);

const LEAD_INVITE_FROM_LIST = '/agent/engineers/invitations/create';

const LEAD_REGISTRATION = ['name' => '佐藤 じろう', 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba'];

/** 見込みの詳細の、招待の入口の文字 */
const LEAD_ENTRY = 'エンジニアとして招待する';

/**
 * 例の見込み「佐藤 次郎」・jiro@example.com
 *
 * @param  array<string, mixed>  $attributes
 */
function invitableLead(array $attributes = []): EngineerLead
{
    return EngineerLead::factory()->createOne(['name' => '佐藤 次郎', 'email' => 'jiro@example.com', ...$attributes])->refresh();
}

function leadPath(EngineerLead $lead): string
{
    return "/agent/engineer-leads/{$lead->id}";
}

function leadInvitePath(EngineerLead $lead): string
{
    return leadPath($lead).'/invitations/create';
}

/**
 * 時刻を 2027-01-05 10:00:00 に固定し、エージェントでログインする
 */
function leadInviteLogin(UserRole $role = UserRole::Agent): void
{
    travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', 'Asia/Tokyo'));
    actingAs(User::factory()->createOne(['role' => $role]));
}

/**
 * 招待の画面（見込みの詳細からか、一覧の入口）を開き、出ている値を $input で直して送る
 *
 * @param  array<string, mixed>  $input
 * @return TestResponse<Response>
 */
function leadInvitePost(string $path, array $input): TestResponse
{
    return post($path, [...$input, ...InviteForm::key(get($path)->assertOk())]);
}

/**
 * 画面の、その名前の欄に入っている値
 *
 * @param  TestResponse<Response>  $page
 */
function leadInputValue(TestResponse $page, string $name): string
{
    expect(preg_match('/<input\s[^>]*name="'.$name.'"\s+value="([^"]*)"/', (string) $page->getContent(), $matches))->toBe(1);

    return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
}

/**
 * 応答が $path へ戻し、そこに、その理由だけが誤りとして出る
 *
 * @param  TestResponse<Response>  $response
 * @return TestResponse<Response>
 */
function assertLeadInviteRefused(TestResponse $response, string $path, string $message): TestResponse
{
    $response->assertRedirect($path);
    $page = get($path)->assertOk();
    $html = (string) $page->getContent();
    expect(substr_count($html, 'role="alert"'))->toBe(1)
        ->and($html)->toContain('role="alert" class="alert alert-error">'.$message.'</p>');

    return $page;
}

/**
 * 画面の中の、見込みの詳細へのリンク（並び順）
 *
 * @param  TestResponse<Response>  $page
 * @return list<string>
 */
function leadLinks(TestResponse $page): array
{
    preg_match_all('~href="[^"]*(/agent/engineer-leads/\d+)"~', (string) $page->getContent(), $matches);

    return $matches[1];
}

/**
 * $table を読む存在の確認が終わった直後に、1回だけ割り込む
 */
function leadInterruptAfterReading(string $table, Closure $action): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use (&$done, $table, $action): void {
        if (! $done && str_starts_with($query->sql, 'select exists') && str_contains($query->sql, "from `{$table}`")) {
            $done = true;
            $action();
        }
    });
}

test('正常系の通し: 見込みの詳細から値を直さずに招待し、本人が登録すると、Engineer に元の見込みが結ばれ、見込みの行は変わらず、一覧の見込みの欄からエンジニアの欄へ移る', function (UserRole $role) {
    travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', 'Asia/Tokyo'));
    $lead = invitableLead();
    $before = $lead->getAttributes();
    $agent = new SessionClient('10.0.0.1');
    $agent->post('/login', ['email' => User::factory()->createOne(['role' => $role])->email, 'password' => 'password'])->assertRedirect('/');

    $agent->get(leadPath($lead))->assertOk()->assertSee(LEAD_ENTRY)->assertSee('href="'.url(leadInvitePath($lead)).'"', false);
    $form = $agent->get(leadInvitePath($lead))->assertOk();
    PageHeading::assertOne((string) $form->getContent(), '見込みエンジニアの招待');
    $sent = ['name' => leadInputValue($form, 'name'), 'email' => leadInputValue($form, 'email')];
    expect($sent)->toBe(['name' => '佐藤 次郎', 'email' => 'jiro@example.com']);
    $issued = $agent->post(leadInvitePath($lead), [...$sent, ...InviteForm::key($form)])->assertOk()->assertSee('2027-01-12 10:00');
    expect(preg_match('~>http[^<\s]*(/invitations/[^<\s]+)</p>~', (string) $issued->getContent(), $matches))->toBe(1)
        ->and($issued->headers->get('Cache-Control'))->toContain('no-store')
        ->and(Invitation::query()->sole()->engineer_lead_id)->toBe($lead->id);

    $guest = new SessionClient('10.0.0.2');
    $guest->post($matches[1] ?? '', LEAD_REGISTRATION)->assertRedirect('/login');
    $guest->post('/login', ['email' => 'jiro@example.com', 'password' => 'himitsu-no-aikotoba'])->assertRedirect('/');
    $guest->get('/engineer')->assertOk();

    $engineer = Engineer::query()->sole();
    expect($engineer->engineer_lead_id)->toBe($lead->id)
        ->and($engineer->user()->sole()->name)->toBe('佐藤 じろう')
        ->and($engineer->user()->sole()->role)->toBe(UserRole::Engineer)
        ->and($lead->refresh()->getAttributes())->toBe($before)
        ->and(SkillSheet::query()->count())->toBe(0)
        ->and(Invitation::query()->count())->toBe(0);
    $agent->get('/agent/engineers')->assertOk()->assertSee('正式登録の前の見込みエンジニアはいません。')->assertDontSee('佐藤 次郎')
        ->assertSee('佐藤 じろう')->assertSee('招待中の人はいません。');
})->with([UserRole::Agent, UserRole::Owner]);

test('値を直して招待すると、直した値の招待になり、見込みの行は変わらない', function () {
    $lead = invitableLead(['email' => 'ｊiro@example.com']);
    $before = $lead->getAttributes();
    leadInviteLogin();

    // 登録フォームの値が招待に使えない形でも、直して送れる
    $page = assertLeadInviteRefused(leadInvitePost(leadInvitePath($lead), ['name' => '直した 次郎', 'email' => 'ｊiro@example.com']), leadInvitePath($lead),
        'メールアドレスには、空白や全角の文字を含まない半角の英数字と記号だけを使えます。');
    expect(leadInputValue($page, 'name'))->toBe('直した 次郎');
    leadInvitePost(leadInvitePath($lead), ['name' => '直した 次郎', 'email' => 'fixed@example.com'])->assertOk();

    $invitation = Invitation::query()->sole();
    expect($invitation->only(['name', 'email', 'engineer_lead_id']))->toBe(['name' => '直した 次郎', 'email' => 'fixed@example.com', 'engineer_lead_id' => $lead->id])
        ->and($lead->refresh()->getAttributes())->toBe($before);
});

test('正式登録済みの見込みの詳細には、招待の入口の代わりにそのことが出る。招待の画面は詳細へ送り、直接送っても、理由が出て招待は増えない', function (bool $withKey) {
    $lead = invitableLead();
    leadInviteLogin();
    $key = $withKey ? InviteForm::key(get(leadInvitePath($lead))) : [];
    $engineer = Engineer::factory()->for($lead, 'engineerLead')->createOne();

    get(leadPath($lead))->assertOk()->assertSee('正式登録済みです。')->assertSee('href="'.route('agent.engineers.show', $engineer).'"', false)->assertDontSee(LEAD_ENTRY);
    get(leadInvitePath($lead))->assertRedirect(leadPath($lead));
    assertLeadInviteRefused(post(leadInvitePath($lead), ['name' => '佐藤 次郎', 'email' => 'other@example.com', ...$key]), leadPath($lead), InviteEngineer::LEAD_REGISTERED);

    expect(Invitation::query()->count())->toBe(0);
})->with(['先に開いた画面から' => true, '画面を開かずに' => false]);

test('招待中の見込みの詳細には、招待の入口の代わりに期限が出る。直接送っても、理由が出て招待は増えない。取り消した後は、また招待できる', function (bool $withKey) {
    $lead = invitableLead();
    leadInviteLogin();
    $key = $withKey ? InviteForm::key(get(leadInvitePath($lead))) : [];
    leadInvitePost(leadInvitePath($lead), ['name' => '佐藤 次郎', 'email' => 'jiro@example.com'])->assertOk();
    $row = DB::table('invitations')->get()->toJson();

    get(leadPath($lead))->assertOk()->assertSee('招待中です。')->assertSee('2027-01-12 10:00')->assertDontSee('期限切れ')->assertDontSee(LEAD_ENTRY);
    get(leadInvitePath($lead))->assertRedirect(leadPath($lead));
    assertLeadInviteRefused(post(leadInvitePath($lead), ['name' => '佐藤 次郎', 'email' => 'other@example.com', ...$key]), leadPath($lead), InviteEngineer::LEAD_INVITED);
    expect(DB::table('invitations')->get()->toJson())->toBe($row);

    travelTo(CarbonImmutable::parse('2027-01-12 10:00:00', 'Asia/Tokyo'));
    get(leadPath($lead))->assertSee('2027-01-12 10:00（期限切れ）')->assertDontSee(LEAD_ENTRY);

    app(CancelInvitation::class)->handle(Invitation::query()->sole());
    get(leadPath($lead))->assertOk()->assertSee(LEAD_ENTRY)->assertDontSee('招待中です。');
    leadInvitePost(leadInvitePath($lead), ['name' => '佐藤 次郎', 'email' => 'jiro@example.com'])->assertOk();
    expect(Invitation::query()->sole()->engineer_lead_id)->toBe($lead->id);
})->with(['先に開いた画面から' => true, '画面を開かずに' => false]);

test('発行の応答の画面を再読み込みしても、招待中なら招待中と、取り消した後なら入力し直すことを伝え、招待は作らない', function () {
    $lead = invitableLead();
    leadInviteLogin();
    $sent = ['name' => '佐藤 次郎', 'email' => 'jiro@example.com', ...InviteForm::key(get(leadInvitePath($lead)))];
    post(leadInvitePath($lead), $sent)->assertOk();

    assertLeadInviteRefused(post(leadInvitePath($lead), $sent), leadPath($lead), InviteEngineer::LEAD_INVITED);
    app(CancelInvitation::class)->handle(Invitation::query()->sole());
    assertLeadInviteRefused(post(leadInvitePath($lead), $sent), leadPath($lead), EngineerInvitationController::RESENT)->assertSee(LEAD_ENTRY);

    expect(Invitation::query()->count())->toBe(0);
});

test('一覧の入口から見込みのメールアドレスを送ると、見込みがいると出て、招待は増えず、入力は残り、その全員の詳細へのリンクがある', function (string $email) {
    $lead = invitableLead();
    $twin = invitableLead(['name' => '佐藤 <b>"次郎"</b>']);
    invitableLead(['email' => 'other@example.com']);
    // 正式登録済みの見込みは当たらない
    $registered = invitableLead();
    Engineer::factory()->for($registered, 'engineerLead')->createOne();
    leadInviteLogin();
    $message = 'このメールアドレスの見込みエンジニアがいるので、招待は作っていません。下の詳細を開いて、そこから招待してください。';

    $page = assertLeadInviteRefused(leadInvitePost(LEAD_INVITE_FROM_LIST, ['name' => '別の 次郎', 'email' => $email]), LEAD_INVITE_FROM_LIST, $message);

    expect(leadLinks($page))->toBe([leadPath($lead), leadPath($twin)])
        ->and(leadInputValue($page, 'name'))->toBe('別の 次郎')
        ->and(leadInputValue($page, 'email'))->toBe(trim($email))
        ->and(Invitation::query()->count())->toBe(0);
    $page->assertSee('佐藤 <b>"次郎"</b>の詳細')->assertDontSee('<b>', false);
    // リンクは、断った直後の画面にだけ出る
    expect(leadLinks(get(LEAD_INVITE_FROM_LIST)->assertOk()))->toBe([]);
})->with(['jiro@example.com', 'JIRO@example.com', ' jiro@example.com ']);

test('同じメールアドレスの見込みが1人なら、リンクは1つ出る', function () {
    $lead = invitableLead();
    leadInviteLogin();

    leadInvitePost(LEAD_INVITE_FROM_LIST, ['name' => '佐藤 次郎', 'email' => 'jiro@example.com'])->assertRedirect(LEAD_INVITE_FROM_LIST);

    expect(leadLinks(get(LEAD_INVITE_FROM_LIST)))->toBe([leadPath($lead)]);
});

test('正式登録済みの見込みだけがいるメールアドレスは、本人が別のメールアドレスで登録していれば、一覧の入口から招待できる', function () {
    Engineer::factory()->for(invitableLead(), 'engineerLead')->createOne();
    leadInviteLogin();

    leadInvitePost(LEAD_INVITE_FROM_LIST, ['name' => '佐藤 次郎', 'email' => 'jiro@example.com'])->assertOk();

    expect(Invitation::query()->sole()->engineer_lead_id)->toBeNull();
});

test('同じメールアドレスの見込みの1人が招待中か登録済みなら、もう1人の招待は、その理由で断る。登録の後も、もう1人は見込みの一覧に残る', function (bool $registered, string $message) {
    $first = invitableLead();
    $second = invitableLead(['name' => '佐藤 次郎（2件目）']);
    leadInviteLogin();
    $token = str_repeat('a', 40);
    Invitation::factory()->withToken($token)->for($first)->createOne(['email' => 'jiro@example.com']);
    if ($registered) {
        (new SessionClient('10.0.0.2'))->post('/invitations/'.$token, LEAD_REGISTRATION)->assertRedirect('/login');
        leadInviteLogin();
    }
    $count = Invitation::query()->count();

    get(leadPath($second))->assertOk()->assertSee(LEAD_ENTRY);
    assertLeadInviteRefused(leadInvitePost(leadInvitePath($second), ['name' => '佐藤 次郎', 'email' => 'jiro@example.com']), leadInvitePath($second), $message);

    expect(Invitation::query()->count())->toBe($count)
        ->and(leadLinks(get('/agent/engineers')))->toBe($registered ? [leadPath($second)] : [leadPath($first), leadPath($second)]);
})->with([
    '招待中' => [false, InviteEngineer::INVITED],
    '登録済み' => [true, InviteEngineer::REGISTERED],
]);

test('同じ見込みへの2つ目の招待が、存在の確認の後に重なっても、メールアドレスが同じでも違っても、招待は1件だけで、招待中という理由で断る', function (string $email) {
    $lead = invitableLead();
    leadInviteLogin();
    $sent = ['name' => '佐藤 次郎', 'email' => 'jiro@example.com', ...InviteForm::key(get(leadInvitePath($lead)))];
    // users の確認は、見込みと招待の確認が全部済んだ後の、最後の読み取り
    leadInterruptAfterReading('users', fn () => Invitation::factory()->for($lead)->createOne(['name' => '先の招待', 'email' => $email]));

    assertLeadInviteRefused(post(leadInvitePath($lead), $sent), leadPath($lead), InviteEngineer::LEAD_INVITED);

    expect(Invitation::query()->sole()->name)->toBe('先の招待');
})->with(['jiro@example.com', 'other@example.com']);

test('見込みからの招待に、別の招待が同じメールアドレスで割り込んだら、メールアドレスの招待中という理由で断る', function () {
    $lead = invitableLead();
    leadInviteLogin();
    $sent = ['name' => '佐藤 次郎', 'email' => 'jiro@example.com', ...InviteForm::key(get(leadInvitePath($lead)))];
    leadInterruptAfterReading('users', fn () => Invitation::factory()->createOne(['email' => 'jiro@example.com']));

    assertLeadInviteRefused(post(leadInvitePath($lead), $sent), leadInvitePath($lead), InviteEngineer::INVITED);

    expect(Invitation::query()->sole()->engineer_lead_id)->toBeNull();
});

test('招待中かを読んだ直後に、その招待で登録が済んでも、招待を作らない', function () {
    $lead = invitableLead();
    $token = str_repeat('a', 40);
    Invitation::factory()->withToken($token)->for($lead)->createOne(['email' => 'other@example.com']);
    leadInterruptAfterReading('invitations', function () use ($lead): void {
        Invitation::query()->delete();
        Engineer::factory()->for($lead, 'engineerLead')->createOne();
    });

    expect(fn () => app(InviteEngineer::class)->handle('佐藤 次郎', 'jiro@example.com', $lead))
        ->toThrow(EngineerLeadNotInvitableException::class, InviteEngineer::LEAD_REGISTERED);
    expect(Invitation::query()->count())->toBe(0);
});

test('送る値やクエリに別の見込みの id を足しても、結ばれるのは開いていた見込みのまま', function () {
    $lead = invitableLead();
    $other = invitableLead(['name' => '別の 見込み', 'email' => 'other@example.com']);
    leadInviteLogin();

    leadInvitePost(leadInvitePath($lead).'?engineerLead='.$other->id, [
        'name' => '佐藤 次郎', 'email' => 'jiro@example.com', 'engineer_lead_id' => $other->id, 'engineerLead' => $other->id, 'lead' => $other->id, 'id' => $other->id,
    ])->assertOk();

    expect(Invitation::query()->sole()->engineer_lead_id)->toBe($lead->id);
});

test('存在しない見込みの招待は、エージェントには 404、範囲外のロールには見込みの有無によらず 403、未ログインはログイン画面へ', function () {
    $lead = invitableLead();
    $paths = [leadInvitePath($lead), '/agent/engineer-leads/'.($lead->id + 1000).'/invitations/create'];
    $input = ['name' => '佐藤 次郎', 'email' => 'jiro@example.com'];

    foreach ($paths as $path) {
        get($path)->assertRedirect('/login');
        post($path, $input)->assertRedirect('/login');
    }
    foreach ([UserRole::Engineer, UserRole::ClientContact] as $role) {
        leadInviteLogin($role);
        foreach ($paths as $path) {
            get($path)->assertForbidden();
            post($path, $input)->assertForbidden();
        }
    }
    leadInviteLogin();
    get($paths[1])->assertNotFound();
    post($paths[1], $input)->assertNotFound();

    expect(Invitation::query()->count())->toBe(0);
});

test('Policy が、招待の作成かその見込みの閲覧を拒否すると、エージェントでも、見込みからの招待の画面と送信は拒否される', function (string $denied) {
    $lead = invitableLead();
    leadInviteLogin();
    Gate::before(function (User $user, string $ability, array $arguments) use ($denied, $lead): ?bool {
        $target = $arguments[0] ?? null;

        return $ability === $denied && ($target === Invitation::class || ($target instanceof Model && $target->is($lead))) ? false : null;
    });

    get(leadInvitePath($lead))->assertForbidden();
    post(leadInvitePath($lead), ['name' => '佐藤 次郎', 'email' => 'jiro@example.com'])->assertForbidden();

    expect(Invitation::query()->count())->toBe(0);
})->with(['create', 'view']);

test('招待の後に見込みが別の Engineer に結ばれていたら、登録は使えないリンクの画面になり、User は残らず、メールアドレスを含まない警告がログに残る', function () {
    $lead = invitableLead();
    $token = str_repeat('a', 40);
    Invitation::factory()->withToken($token)->for($lead)->createOne(['email' => 'jiro@example.com']);
    $other = Engineer::factory()->for($lead, 'engineerLead')->createOne();

    [$response, $log] = TraceLog::capture(fn (): TestResponse => post('/invitations/'.$token, LEAD_REGISTRATION));

    $response->assertNotFound()->assertSee('この登録リンクは使えません')->assertDontSee('jiro@example.com');
    expect(User::query()->sole()->id)->toBe($other->user_id)
        ->and(Engineer::query()->sole()->id)->toBe($other->id)
        ->and(Invitation::query()->count())->toBe(1)
        ->and(substr_count($log, '.WARNING: '))->toBe(1)
        ->and($log)->toContain('招待の見込みエンジニアが既に正式登録されている')
        ->and($log)->not->toContain('jiro')
        ->and($log)->not->toContain('$2y$')
        ->and($log)->not->toContain($token);
});

test('<b> と " を含む氏名が、見込みからの招待の画面と発行の画面で文字として出て、users と招待の表を全列で読まない', function () {
    $lead = invitableLead(['name' => '<b>次郎</b> "引用"']);
    leadInviteLogin();

    $form = get(leadInvitePath($lead))->assertOk()->assertSee('<b>次郎</b> "引用"さんが')->assertDontSee('<b>', false);
    expect(leadInputValue($form, 'name'))->toBe('<b>次郎</b> "引用"');
    $issued = NarrowSelect::assertNarrow(fn (): TestResponse => leadInvitePost(leadInvitePath($lead), ['name' => '<b>次郎</b> "引用"', 'email' => 'jiro@example.com'])->assertOk(), ['users', 'invitations', 'engineers']);
    $issued->assertSee('<b>次郎</b> "引用"')->assertDontSee('<b>', false);
    NarrowSelect::assertNarrow(fn () => get(leadPath($lead))->assertOk(), ['invitations', 'engineers']);
});

/**
 * 招待の画面に出ている、氏名・メールアドレス・誤りの文・同じメールアドレスの見込みへのリンクの数
 *
 * @return array{string, string, list<string>, int}
 */
function leadInviteShown(string $path): array
{
    $page = get($path)->assertOk();
    preg_match_all('/role="alert"[^>]*>([^<]*)</', (string) $page->getContent(), $errors);

    return [leadInputValue($page, 'name'), leadInputValue($page, 'email'), array_map(trim(...), $errors[1]), substr_count((string) $page->getContent(), '（登録フォームの入力 ')];
}

// 入力を持って招待の画面へ戻る送信の全部: 入力の検査、登録済みか招待中の拒否、同じメールアドレスの見込みがいる拒否（見込みを選ばない招待だけ）
dataset('招待の誤りの戻し方', [
    '見込みから、入力の検査' => [true, 'not-an-address', 'メールアドレスの形が正しくありません。', 0],
    '見込みから、招待中のメールアドレス' => [true, 'invited@example.com', InviteEngineer::INVITED, 0],
    '見込みを選ばず、入力の検査' => [false, 'not-an-address', 'メールアドレスの形が正しくありません。', 0],
    '見込みを選ばず、招待中のメールアドレス' => [false, 'invited@example.com', InviteEngineer::INVITED, 0],
    '見込みを選ばず、見込みのいるメールアドレス' => [false, 'jiro@example.com', 'このメールアドレスの見込みエンジニアがいるので、招待は作っていません。下の詳細を開いて、そこから招待してください。', 1],
]);

test('招待の誤りで戻る前に別の招待の画面を開いても、前の入力・誤りの文・見込みへのリンクは出ず、その画面の値で開く', function (bool $isFromLead, string $email) {
    leadInviteLogin();
    Invitation::factory()->createOne(['email' => 'invited@example.com']);
    $lead = invitableLead();
    $failed = $isFromLead ? leadInvitePath($lead) : LEAD_INVITE_FROM_LIST;
    $other = EngineerLead::factory()->createOne(['name' => '鈴木 三郎', 'email' => 'saburo@example.com']);

    leadInvitePost($failed, ['name' => '前の 入力', 'email' => $email])->assertRedirect($failed);
    expect(leadInviteShown(leadInvitePath($other)))->toBe(['鈴木 三郎', 'saburo@example.com', [], 0]);

    if ($isFromLead) {
        leadInvitePost($failed, ['name' => '前の 入力', 'email' => $email])->assertRedirect($failed);
        expect(leadInviteShown(LEAD_INVITE_FROM_LIST))->toBe(['', '', [], 0]);
    }
})->with('招待の誤りの戻し方');

test('招待の誤りで元の画面へ戻ると、入力・誤りの文・見込みへのリンクが残る', function (bool $isFromLead, string $email, string $message, int $links) {
    leadInviteLogin();
    Invitation::factory()->createOne(['email' => 'invited@example.com']);
    $lead = invitableLead();
    $path = $isFromLead ? leadInvitePath($lead) : LEAD_INVITE_FROM_LIST;

    leadInvitePost($path, ['name' => '前の 入力', 'email' => $email])->assertRedirect($path);
    expect(leadInviteShown($path))->toBe(['前の 入力', $email, [$message], $links]);
})->with('招待の誤りの戻し方');

test('見込みがいて断られた後に、別の招待の画面を開くか、別の招待も断られると、見込みを選ばない画面に見込みへのリンクだけが残らない', function (bool $isRefusedAgain) {
    leadInviteLogin();
    invitableLead();
    $path = leadInvitePath(EngineerLead::factory()->createOne());
    $again = InviteForm::key(get($path)->assertOk());

    leadInvitePost(LEAD_INVITE_FROM_LIST, ['name' => '前の 入力', 'email' => 'jiro@example.com'])->assertRedirect(LEAD_INVITE_FROM_LIST);
    $isRefusedAgain
        ? post($path, ['name' => '次の 入力', 'email' => 'not-an-address', ...$again])->assertRedirect($path)
        : get($path)->assertOk();
    expect(leadInviteShown(LEAD_INVITE_FROM_LIST))->toBe(['', '', [], 0]);
})->with(['開いただけ' => [false], '別の招待も断られた' => [true]]);
