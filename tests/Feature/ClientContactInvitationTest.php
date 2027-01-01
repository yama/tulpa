<?php

use App\Actions\InvitationEmail;
use App\Actions\InvitationRules;
use App\Actions\InviteClientContact;
use App\Actions\InviteEngineer;
use App\Actions\RegisterInvitedClientContact;
use App\Actions\RegisterInvitedEngineer;
use App\Enums\ContractPartyType;
use App\Enums\InvitationType;
use App\Enums\UserRole;
use App\Enums\WorkReportStatus;
use App\Http\Controllers\Agent\ClientContactInvitationController;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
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
use Tests\Support\PageHeading;
use Tests\Support\SessionClient;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// エージェントがクライアント担当者を招待し、本人が登録して自社の稼働報告を開く（ExecPlan 024 U1。access-control-and-roles.md「6.7」「6.8」、
// open-questions.md「2.10」「7.21」）。エンジニアの招待と共通の規則は、担当者の招待でも同じになることを、ここで確かめる。
// マイグレーションの適用と取り消しは InvitationTypeMigrationTest、Policy の全体は ClientContractPolicyTest。
// 会社 X に鈴木 一郎（P）を招待する。「今」は 2027-01-05 10:00:00（日本時間）

uses(RefreshDatabase::class);

const CONTACT_TOKEN = 'ContactContactContactContactContactConta';

const CONTACT_LINK = '/invitations/'.CONTACT_TOKEN;

const CONTACT_PASSWORD = 'himitsu-no-aikotoba';

const CONTACT_INPUT = ['name' => '鈴木 一郎', 'email' => 'ichiro@example.com'];

const CONTACT_REGISTRATION = ['name' => '鈴木 いちろう', 'password' => CONTACT_PASSWORD, 'password_confirmation' => CONTACT_PASSWORD];

/** 招待できるロール。RouteAccess の表から作らず直に書く */
const CONTACT_INVITE_ROLES = [UserRole::Owner, UserRole::Agent];

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', 'Asia/Tokyo')));

function contactInvitePath(Client|int $client): string
{
    return '/agent/clients/'.($client instanceof Client ? $client->id : $client).'/contacts/invitations/create';
}

/**
 * 招待の画面を開き、そこから送る
 *
 * @param  array<string, mixed>  $input
 * @return TestResponse<Response>
 */
function contactInvitePost(Client $client, array $input = CONTACT_INPUT): TestResponse
{
    return post(contactInvitePath($client), [...$input, ...InviteForm::key(get(contactInvitePath($client))->assertOk())]);
}

function contactInviteLogin(UserRole $role = UserRole::Agent): void
{
    actingAs(User::factory()->createOne(['role' => $role]));
}

/**
 * 応答の画面に出た登録リンクのパス（1つだけ）
 *
 * @param  TestResponse<Response>  $response
 */
function contactIssuedPath(TestResponse $response): string
{
    expect(preg_match_all('~>http[^<\s]*(/invitations/[^<\s]+)</p>~', (string) $response->assertOk()->getContent(), $matches))->toBe(1);

    return $matches[1][0] ?? '';
}

/**
 * 会社 X の P と、その招待（リンクの値は CONTACT_TOKEN）
 *
 * @param  array<string, mixed>  $attributes  招待の列
 */
function invitedContact(?Client $client = null, array $attributes = []): ClientContact
{
    $contact = ClientContact::factory()->for($client ?? Client::factory()->createOne(['name' => '会社X']))->createOne(CONTACT_INPUT);
    Invitation::factory()->forContact($contact)->withToken(CONTACT_TOKEN)->createOne($attributes);

    return $contact->refresh();
}

/**
 * 登録済みの担当者のユーザー
 */
function registeredContact(Client $client, string $name): User
{
    $user = User::factory()->clientContact()->createOne(['name' => $name]);
    ClientContact::factory()->for($client)->for($user)->createOne(['name' => $name, 'email' => $user->email]);

    return $user;
}

/**
 * 会社 X の案件の、エンジニア E の提出済みの 2026年12月の稼働報告
 */
function contactReport(Client $client): WorkReport
{
    $contract = Contract::factory()->for(Project::factory()->for($client)->createOne(['title' => '案件A']))
        ->for(Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => 'エンジニアE'])))
        ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2026-12-01', 'end_date' => '2027-03-31']);

    return WorkReport::factory()->for($contract)->createOne(['target_month' => '2026-12-01', 'total_minutes' => 600, 'submitted_at' => '2027-01-04 09:30:00']);
}

/**
 * 使えないリンクの画面であることを確かめ、本文（CSRF の値を除く）を返す
 *
 * @param  TestResponse<Response>  $response
 */
function contactUnusable(TestResponse $response): string
{
    $response->assertNotFound()->assertSee('この登録リンクは使えません')
        ->assertDontSee('鈴木')->assertDontSee('ichiro')->assertDontSee('会社X')
        ->assertHeader('Referrer-Policy', 'same-origin');
    expect($response->headers->all('Cache-Control'))->toBe(['no-store, private']);

    return (string) preg_replace('/data-csrf="[^"]*"/', 'data-csrf', (string) $response->getContent());
}

/**
 * 招待と担当者とユーザーの行のすべて（変わっていないことを見る）
 */
function contactRows(): string
{
    return json_encode(array_map(fn (string $table) => DB::table($table)->orderBy('id')->get(), ['invitations', 'client_contacts', 'users', 'engineers']), JSON_THROW_ON_ERROR);
}

test('正常系の通し: クライアントの詳細から招待し、本人が氏名を直して登録してログインすると、自社の稼働報告を確認できる', function (UserRole $role) {
    $client = Client::factory()->createOne(['name' => '会社X']);
    $report = contactReport($client);
    $engineers = Engineer::query()->count();
    $agent = new SessionClient('10.0.0.1');
    $agent->post('/login', ['email' => User::factory()->createOne(['role' => $role])->email, 'password' => 'password'])->assertRedirect('/');

    $agent->get("/agent/clients/{$client->id}")->assertOk()->assertSee('href="'.url(contactInvitePath($client)).'"', false);
    $form = $agent->get(contactInvitePath($client))->assertOk()->assertSee('会社X');
    PageHeading::assertOne((string) $form->getContent(), 'クライアント担当者の招待');
    $issued = $agent->post(contactInvitePath($client), [...CONTACT_INPUT, ...InviteForm::key($form)])->assertOk()
        ->assertSee('鈴木 一郎')->assertSee('ichiro@example.com')->assertSee('2027-01-12 10:00')
        // エンジニアの一覧へは案内しない（担当者は載らない）
        ->assertDontSee('エンジニアの一覧')->assertSee('href="'.route('agent.clients.show', $client).'"', false);
    PageHeading::assertOne((string) $issued->getContent(), '登録リンクを作りました');
    $path = contactIssuedPath($issued);
    $agent->get("/agent/clients/{$client->id}")->assertSeeInOrder(['クライアント担当者', '鈴木 一郎', 'ichiro@example.com']);
    $agent->get('/agent/engineers')->assertOk()->assertSee('招待中の人はいません。')->assertDontSee('鈴木 一郎')->assertDontSee('ichiro@example.com');
    $contact = ClientContact::query()->sole();
    expect($contact->only(['client_id', 'user_id', 'name', 'email']))->toBe(['client_id' => $client->id, 'user_id' => null, ...CONTACT_INPUT])
        ->and(Invitation::query()->sole()->only(['type', 'client_contact_id', 'engineer_lead_id', 'name', 'email']))
        ->toBe(['type' => InvitationType::ClientContact, 'client_contact_id' => $contact->id, 'engineer_lead_id' => null, ...CONTACT_INPUT]);

    $guest = new SessionClient('10.0.0.2');
    $guest->get($path)->assertOk()->assertSee('value="鈴木 一郎"', false)->assertSee('value="ichiro@example.com"', false);
    $guest->post($path, CONTACT_REGISTRATION)->assertRedirect('/login');
    expect($guest->isAuthenticated())->toBeFalse();
    $guest->post('/login', ['email' => 'ichiro@example.com', 'password' => CONTACT_PASSWORD])->assertRedirect('/');
    $guest->get('/')->assertRedirect('/client');
    $guest->get('/client')->assertOk()->assertSeeInOrder(['確認待ち', 'エンジニアE'])->assertSee('2026年12月');
    $detail = $guest->get("/client/work-reports/{$report->id}")->assertOk();
    expect(preg_match_all('/<input type="hidden" name="((?!_token)[^"]+)" value="([^"]*)"/', (string) $detail->getContent(), $hidden))->toBeGreaterThan(0);
    $guest->post("/client/work-reports/{$report->id}/confirm", array_combine($hidden[1], $hidden[2]))->assertRedirect();

    $user = User::query()->where('email', 'ichiro@example.com')->sole();
    expect($report->refresh()->status)->toBe(WorkReportStatus::Confirmed)
        ->and($user->role)->toBe(UserRole::ClientContact)
        ->and($user->name)->toBe('鈴木 いちろう')
        ->and($user->email_verified_at)->toBeNull()
        ->and(ClientContact::query()->sole()->only(['id', 'client_id', 'user_id', 'name', 'email']))
        ->toBe(['id' => $contact->id, 'client_id' => $client->id, 'user_id' => $user->id, 'name' => '鈴木 いちろう', 'email' => 'ichiro@example.com'])
        ->and(Engineer::query()->count())->toBe($engineers)
        ->and(Invitation::query()->count())->toBe(0);
    contactUnusable((new SessionClient('10.0.0.3'))->get($path));
})->with(CONTACT_INVITE_ROLES);

test('招待の画面と送信は、エンジニアと、同じ会社を含むクライアント担当者には、会社の id の有無によらず 403。未ログインはログイン画面へ送り、行は増えない', function () {
    $client = Client::factory()->createOne();
    $users = [User::factory()->engineer()->createOne(), registeredContact($client, '同じ会社'), registeredContact(Client::factory()->createOne(), '別の会社')];
    $before = contactRows();

    foreach ([$client->id, 999_999] as $id) {
        get(contactInvitePath($id))->assertRedirect('/login');
        post(contactInvitePath($id), CONTACT_INPUT)->assertRedirect('/login');
    }
    foreach ($users as $user) {
        actingAs($user);
        foreach ([$client->id, 999_999] as $id) {
            get(contactInvitePath($id))->assertForbidden();
            post(contactInvitePath($id), CONTACT_INPUT)->assertForbidden();
            // 入力の誤りより先に断る
            post(contactInvitePath($id))->assertForbidden();
        }
    }

    expect(contactRows())->toBe($before);
});

test('存在しない会社の招待の画面と送信は、オーナーとエージェントには 404', function (UserRole $role) {
    contactInviteLogin($role);

    get(contactInvitePath(999_999))->assertNotFound();
    post(contactInvitePath(999_999), CONTACT_INPUT)->assertNotFound();

    expect(ClientContact::query()->count())->toBe(0);
})->with(CONTACT_INVITE_ROLES);

test('Policy が担当者か招待の作成を拒否すると、エージェントでも、招待の画面と送信は 403', function (string $denied) {
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'create' && ($arguments[0] ?? null) === $denied ? false : null);
    $client = Client::factory()->createOne();
    contactInviteLogin();

    get(contactInvitePath($client))->assertForbidden();
    post(contactInvitePath($client), CONTACT_INPUT)->assertForbidden();
})->with(['担当者' => [ClientContact::class], '招待' => [Invitation::class]]);

test('ログイン済みの人が担当者の登録リンクを開く・送ると、自分の入口へ送られ、招待は使われない', function (UserRole $role) {
    invitedContact();
    contactInviteLogin($role);
    $before = contactRows();

    get(CONTACT_LINK)->assertRedirect('/');
    post(CONTACT_LINK, CONTACT_REGISTRATION)->assertRedirect('/');
    get('/')->assertRedirect(route($role->homeRouteName()));

    expect(contactRows())->toBe($before);
})->with(UserRole::cases());

test('登録の要求に、会社・担当者・種類・ロール・メールアドレスを足しても、招待した会社の、招待した担当者として、招待のメールアドレスで登録される', function () {
    $contact = invitedContact();
    $other = ClientContact::factory()->for(Client::factory()->createOne(['name' => '会社Y']))->createOne()->refresh();
    $otherBefore = $other->getAttributes();
    $lead = EngineerLead::factory()->createOne();
    $extra = [
        'client_id' => $other->client_id, 'client_contact_id' => $other->id, 'type' => 'engineer', 'role' => 'owner', 'email' => 'other@example.com',
        'engineer_lead_id' => $lead->id, 'user_id' => 999, 'id' => 999, 'invitation_id' => 999, 'token' => 'x', 'uuid' => 'x',
    ];

    post(CONTACT_LINK.'?'.http_build_query($extra), [...CONTACT_REGISTRATION, ...$extra])->assertRedirect('/login');

    $user = User::query()->sole();
    expect($user->role)->toBe(UserRole::ClientContact)
        ->and($user->email)->toBe('ichiro@example.com')
        ->and($contact->refresh()->only(['client_id', 'user_id', 'email']))->toBe(['client_id' => $contact->client_id, 'user_id' => $user->id, 'email' => 'ichiro@example.com'])
        ->and($contact->client()->sole()->name)->toBe('会社X')
        ->and($other->refresh()->getAttributes())->toBe($otherBefore)
        ->and(Engineer::query()->count())->toBe(0);
});

test('エンジニアの招待の登録の要求に、種類・担当者・会社を足しても、エンジニアとして登録され、担当者の行は変わらない', function () {
    Invitation::factory()->withToken(CONTACT_TOKEN)->createOne(['email' => 'hanako@example.com']);
    $contact = ClientContact::factory()->createOne()->refresh();
    $before = $contact->getAttributes();

    post(CONTACT_LINK, [...CONTACT_REGISTRATION, 'type' => 'client_contact', 'role' => 'client_contact', 'client_contact_id' => $contact->id, 'client_id' => $contact->client_id])
        ->assertRedirect('/login');

    expect(User::query()->sole()->role)->toBe(UserRole::Engineer)
        ->and(Engineer::query()->sole()->user_id)->toBe(User::query()->sole()->id)
        ->and($contact->refresh()->getAttributes())->toBe($before);
});

test('登録の操作は、違う種類の招待を受け付けず、何も変えない', function () {
    invitedContact();
    Invitation::factory()->withToken('EngineerEngineerEngineerEngineerEngineer')->createOne();
    $before = contactRows();

    expect(fn () => app(RegisterInvitedEngineer::class)->handle(CONTACT_TOKEN, '名前', CONTACT_PASSWORD))->toThrow(LogicException::class, '種類が engineer でない')
        ->and(fn () => app(RegisterInvitedClientContact::class)->handle('EngineerEngineerEngineerEngineerEngineer', '名前', CONTACT_PASSWORD))->toThrow(LogicException::class, '種類が client_contact でない')
        ->and(contactRows())->toBe($before);
});

test('招待の要求に、別の会社・種類・期限・見込み・ユーザーを足しても使わず、URL の会社の担当者になる', function () {
    $client = Client::factory()->createOne();
    $other = Client::factory()->createOne();
    $lead = EngineerLead::factory()->createOne();
    contactInviteLogin();

    $path = contactIssuedPath(contactInvitePost($client, [
        ...CONTACT_INPUT, 'client_id' => $other->id, 'client' => $other->id, 'type' => 'engineer', 'user_id' => User::query()->sole()->id, 'expires_at' => '2099-01-01 00:00:00',
        'token_hash' => str_repeat('0', 64), 'engineer_lead_id' => $lead->id, 'client_contact_id' => 999, 'version' => 9, 'role' => 'owner',
    ]));

    $invitation = Invitation::query()->sole();
    expect(ClientContact::query()->sole()->only(['client_id', 'user_id']))->toBe(['client_id' => $client->id, 'user_id' => null])
        ->and($invitation->type)->toBe(InvitationType::ClientContact)
        ->and($invitation->expires_at->toDateTimeString())->toBe('2027-01-12 10:00:00')
        ->and($invitation->token_hash)->toBe(InvitationRules::hash(Str::afterLast($path, '/')))
        ->and($invitation->engineer_lead_id)->toBeNull()
        ->and($invitation->version)->toBe(1);
});

test('登録の画面に、会社名も、会社を選ぶ欄も無く、送る欄は氏名とパスワードだけ', function () {
    invitedContact();

    $html = (string) get(CONTACT_LINK)->assertOk()->assertDontSee('会社X')->assertDontSee('<select', false)->getContent();

    preg_match_all('/<(?:input|select|textarea)\s[^>]*?\bname="([^"]+)"/', $html, $names);
    expect($names[1])->toBe(['_token', 'name', 'password', 'password_confirmation']);
});

test('1つの会社に2人を続けて招待でき、2つのリンクでそれぞれ登録できる。どちらも同じ報告を見られ、相手の氏名は出ない。別の会社の担当者には 404', function () {
    $client = Client::factory()->createOne(['name' => '会社X']);
    $report = contactReport($client);
    $outsider = registeredContact(Client::factory()->createOne(), '担当 R');
    contactInviteLogin();
    $people = ['ichiro@example.com' => '鈴木 一郎', 'jiro@example.com' => '田中 二郎'];
    $paths = [];
    foreach ($people as $email => $name) {
        $paths[$email] = contactIssuedPath(contactInvitePost($client, ['name' => $name, 'email' => $email]));
    }
    expect(array_unique($paths))->toHaveCount(2);

    foreach ($people as $email => $name) {
        $guest = new SessionClient;
        $guest->post($paths[$email], [...CONTACT_REGISTRATION, 'name' => $name])->assertRedirect('/login');
    }
    foreach ($people as $email => $name) {
        $guest = new SessionClient;
        $guest->post('/login', ['email' => $email, 'password' => CONTACT_PASSWORD])->assertRedirect('/');
        foreach (['/client', "/client/work-reports/{$report->id}"] as $url) {
            $page = $guest->get($url)->assertOk()->assertSee('エンジニアE');
            foreach (array_diff($people, [$name]) as $other) {
                $page->assertDontSee($other);
            }
        }
    }
    expect(ClientContact::query()->where('client_id', $client->id)->whereNotNull('user_id')->count())->toBe(2);
    // actingAs だと、前の人のクッキーのセッションを引き継ぎ、パスワードのハッシュが違うので auth.session が切る。自分でログインする
    $guest = new SessionClient;
    $guest->post('/login', ['email' => $outsider->email, 'password' => 'password'])->assertRedirect('/');
    $guest->get("/client/work-reports/{$report->id}")->assertNotFound();
});

test('登録済み・エンジニアとして招待中・担当者として招待中・その会社に既にいる担当者のメールアドレスは、大文字と前後の空白が違っても、理由を出して、担当者の行も招待も増やさない', function (string $existing, string $email) {
    $client = Client::factory()->createOne();
    [, $reason] = match ($existing) {
        'オーナー' => [User::factory()->owner()->createOne(['email' => 'ichiro@example.com']), InviteEngineer::REGISTERED],
        'エージェント' => [User::factory()->agent()->createOne(['email' => 'ichiro@example.com']), InviteEngineer::REGISTERED],
        'エンジニア' => [User::factory()->engineer()->createOne(['email' => 'ichiro@example.com']), InviteEngineer::REGISTERED],
        'クライアント担当者' => [User::factory()->clientContact()->createOne(['email' => 'ichiro@example.com']), InviteEngineer::REGISTERED],
        '招待中のエンジニア' => [Invitation::factory()->createOne(['email' => 'ichiro@example.com']), InviteEngineer::INVITED],
        '別の会社の招待中の担当者' => [invitedContact(), InviteClientContact::INVITED],
        '同じ会社の、期限の切れた招待中の担当者' => [invitedContact($client, ['expires_at' => now()->subDay()]), InviteClientContact::INVITED],
        '同じ会社の、招待していない担当者' => [ClientContact::factory()->for($client)->createOne(['email' => 'ichiro@example.com']), InviteClientContact::CONTACT_EXISTS],
        default => throw new RuntimeException("知らない場合: {$existing}"),
    };
    contactInviteLogin();
    $before = contactRows();

    contactInvitePost($client, ['name' => '別の 一郎', 'email' => $email])->assertRedirect(contactInvitePath($client));
    $html = (string) get(contactInvitePath($client))->assertOk()->assertSee('value="別の 一郎"', false)->getContent();

    expect($html)->toMatch('/<p id="error-email" role="alert"[^>]*>'.preg_quote($reason, '/').'</')
        ->and(substr_count($html, 'role="alert"'))->toBe(1)
        ->and(contactRows())->toBe($before);
})->with([
    'オーナー', 'エージェント', 'エンジニア', 'クライアント担当者', '招待中のエンジニア', '別の会社の招待中の担当者', '同じ会社の、期限の切れた招待中の担当者', '同じ会社の、招待していない担当者',
])->with(['ichiro@example.com', 'ICHIRO@example.com', ' ichiro@example.com ']);

test('招待していない担当者が別の会社にいても、同じメールアドレスで招待できる', function () {
    ClientContact::factory()->createOne(['email' => 'ichiro@example.com']);
    $client = Client::factory()->createOne();
    contactInviteLogin();

    contactInvitePost($client)->assertOk();

    expect(ClientContact::query()->where('client_id', $client->id)->sole()->email)->toBe('ichiro@example.com');
});

test('担当者として招待中のメールアドレスをエンジニアとして招待しようとすると、エンジニアの一覧へは案内せずに断り、招待は変わらない', function () {
    invitedContact();
    contactInviteLogin();
    $before = contactRows();
    $path = '/agent/engineers/invitations/create';

    post($path, ['name' => '鈴木 一郎', 'email' => 'ICHIRO@example.com', ...InviteForm::key(get($path))])->assertRedirect($path);
    get($path)->assertSee(InviteClientContact::INVITED)->assertDontSee(InviteEngineer::INVITED);

    expect(contactRows())->toBe($before);
});

test('氏名とメールアドレスの形が合わなければ、理由を日本語で出して、担当者の行も招待も増やさない', function (array $input, string $field, string $message) {
    /** @var array<string, mixed> $input */
    $client = Client::factory()->createOne();
    contactInviteLogin();

    contactInvitePost($client, [...CONTACT_INPUT, ...$input])->assertRedirect(contactInvitePath($client));
    $html = (string) get(contactInvitePath($client))->assertOk()->getContent();

    expect($html)->toMatch('/<p id="error-'.$field.'" role="alert"[^>]*>'.preg_quote($message, '/').'</')
        ->and(substr_count($html, 'role="alert"'))->toBe(1)
        ->and(ClientContact::query()->count())->toBe(0)
        ->and(Invitation::query()->count())->toBe(0);
})->with([
    '全角を含むメールアドレス' => [['email' => 'ｉchiro@example.com'], 'email', 'メールアドレスには、空白や全角の文字を含まない半角の英数字と記号だけを使えます。'],
    '途中に空白のあるメールアドレス' => [['email' => 'ichi ro@example.com'], 'email', 'メールアドレスには、空白や全角の文字を含まない半角の英数字と記号だけを使えます。'],
    '空のメールアドレス' => [['email' => ''], 'email', 'メールアドレスを入力してください。'],
    '空白だけのメールアドレス' => [['email' => '  '], 'email', 'メールアドレスを入力してください。'],
    '形の違うメールアドレス' => [['email' => 'ichiro@'], 'email', 'メールアドレスの形が正しくありません。'],
    '256文字のメールアドレス' => [['email' => str_repeat('a', 244).'@example.com'], 'email', 'メールアドレスは 255 文字以内で入力してください。'],
    '空の氏名' => [['name' => ''], 'name', '氏名を入力してください。'],
    '256文字の氏名' => [['name' => str_repeat('あ', 256)], 'name', '氏名は 255 文字以内で入力してください。'],
    '文字列でない氏名' => [['name' => ['鈴木']], 'name', '氏名は文字列で入力してください。'],
]);

test('存在の確認の後に同じメールアドレスの招待が割り込んでも、500 でなく招待中という理由で断り、担当者の行は残らず、割り込んだ招待は変わらない', function (InvitationType $type, string $reason) {
    $client = Client::factory()->createOne();
    $other = ClientContact::factory()->createOne(['email' => 'ICHIRO@example.com']);
    contactInviteLogin();
    $hash = null;
    DB::listen(function (QueryExecuted $query) use (&$hash, $type, $other): void {
        if ($hash === null && str_contains($query->sql, 'from `invitations`')) {
            $hash = '';
            $factory = Invitation::factory();
            $hash = ($type === InvitationType::ClientContact ? $factory->forContact($other) : $factory)->createOne(['email' => 'ICHIRO@example.com'])->token_hash;
        }
    });

    contactInvitePost($client)->assertRedirect(contactInvitePath($client));
    get(contactInvitePath($client))->assertSee($reason);

    expect($hash)->not->toBeNull()
        ->and(Invitation::query()->sole()->token_hash)->toBe($hash)
        ->and(ClientContact::query()->where('client_id', $client->id)->count())->toBe(0);
})->with([[InvitationType::Engineer, InviteEngineer::INVITED], [InvitationType::ClientContact, InviteClientContact::INVITED]]);

test('割り込んだ招待が、断る文を選ぶ前に消えていれば、もう一度送ることを伝える', function () {
    expect(InvitationEmail::interrupted('ichiro@example.com')->getMessage())->toBe(InvitationEmail::CHANGED);
});

test('登録済みかを確かめた後に、同じメールアドレスの招待と登録がどちらも済んでも、登録できないリンクを出さずに断り、担当者の行も招待も残らない', function () {
    $client = Client::factory()->createOne();
    contactInviteLogin();
    $done = false;
    // 招待の行はもう無いので、一意制約では止まらない
    DB::listen(function (QueryExecuted $query) use (&$done): void {
        if (! $done && str_contains($query->sql, 'from `users` where `email` = ?')) {
            $done = true;
            User::factory()->clientContact()->createOne(['email' => 'ICHIRO@example.com']);
        }
    });

    contactInvitePost($client)->assertRedirect(contactInvitePath($client));
    get(contactInvitePath($client))->assertSee(InviteEngineer::REGISTERED);

    expect($done)->toBeTrue()
        ->and(Invitation::query()->count())->toBe(0)
        ->and(ClientContact::query()->count())->toBe(0);
});

test('招待は、会社の行をロックしてから、同じ会社の担当者かを確かめ、担当者の行と招待を作り、最後に、登録済みでないかをロックする読み取りで確かめ直す', function () {
    $client = Client::factory()->createOne();
    contactInviteLogin();
    $key = InviteForm::key(get(contactInvitePath($client)));
    $sql = [];
    Event::listen(TransactionBeginning::class, function () use (&$sql): void {
        $sql = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        // デモ中かを見る問い合わせ（ExecPlan 040）は除く。ロックと書き込みの順には関わらない
        if (! DemoQuery::matches($query->sql)) {
            $sql[] = $query->sql;
        }
    });

    post(contactInvitePath($client), [...CONTACT_INPUT, ...$key])->assertOk();

    // 最後の1つは、確定の後に、送った結果を付ける更新（ExecPlan 035 U3）
    expect($sql)->toHaveCount(6)
        ->and($sql[5] ?? '')->toStartWith('update `invitations` set `mail_result` = ?')->toContain('where `invitations`.`id` = ? and `token_hash` = ?')
        ->and($sql[0] ?? '')->toContain('from `clients`')->toContain('for update')
        ->and($sql[1] ?? '')->toContain('from `client_contacts`')
        ->and($sql[2] ?? '')->toContain('insert into `client_contacts`')
        ->and($sql[3] ?? '')->toContain('insert into `invitations`')
        ->and($sql[4] ?? '')->toContain('from `users`')->toContain('lock in share mode');
});

test('招待の途中で失敗したら、担当者の行も残らず、ログとトレースにリンクの元の値が無い', function () {
    $client = Client::factory()->createOne();
    contactInviteLogin();
    $random = [];
    Str::createRandomStringsUsing(function (int $length) use (&$random): string {
        return $random[] = substr(bin2hex(random_bytes(max(1, $length))), 0, $length);
    });
    [$hash, $contacts] = [null, null];
    Event::listen('eloquent.creating: '.Invitation::class, function (Invitation $invitation) use (&$hash, &$contacts): never {
        [$hash, $contacts] = [$invitation->token_hash, ClientContact::query()->count()];
        throw new RuntimeException('作成の途中の失敗（テスト）');
    });

    try {
        [$response, $log] = TraceLog::capture(fn (): TestResponse => contactInvitePost($client));
    } finally {
        Str::createRandomStringsNormally();
    }

    $response->assertServerError();
    $token = array_values(array_filter($random, fn (string $value): bool => InvitationRules::hash($value) === $hash));
    expect($token)->toHaveCount(1)
        ->and($contacts)->toBe(1)
        ->and(ClientContact::query()->count())->toBe(0)
        ->and($log)->toContain('InviteClientContact->handle(')
        ->and($log)->not->toContain(substr($token[0] ?? '', 0, 12));
});

test('発行の後、招待と担当者の表にも、発行した人のセッションにも、アプリのログにも、リンクの元の値が無く、ログには氏名とメールアドレスも無い。応答は no-store', function () {
    $client = Client::factory()->createOne();
    $agent = new SessionClient;
    $agent->post('/login', ['email' => User::factory()->agent()->createOne()->email, 'password' => 'password'])->assertRedirect('/');
    $key = InviteForm::key($agent->get(contactInvitePath($client))->assertOk());

    [$response, $log] = TraceLog::capture(function () use ($agent, $client, $key): TestResponse {
        $response = $agent->post(contactInvitePath($client), [...CONTACT_INPUT, ...$key]);
        // ログを捕まえていることを、同じ間に書いた行で確かめる
        logger()->info('捕まえた');

        return $response;
    });
    $token = Str::afterLast(contactIssuedPath($response), '/');
    $session = $agent->storedSession();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($log)->toContain('捕まえた')
        ->and($log)->not->toContain($token)
        ->and($log)->not->toContain('ichiro')
        ->and($log)->not->toContain('鈴木')
        ->and(contactRows())->toContain('ichiro@example.com')
        ->and(contactRows())->not->toContain($token)
        ->and($session)->toContain('_token')
        ->and($session)->not->toContain($token);
});

test('発行の応答の画面を再読み込みしても、招待も担当者も増えず、出たリンクで登録できる', function () {
    $client = Client::factory()->createOne();
    contactInviteLogin();
    $sent = [...CONTACT_INPUT, ...InviteForm::key(get(contactInvitePath($client)))];
    $path = contactIssuedPath(post(contactInvitePath($client), $sent));
    $before = contactRows();

    post(contactInvitePath($client), $sent)->assertRedirect(contactInvitePath($client));
    get(contactInvitePath($client))->assertSee(ClientContactInvitationController::RESENT);
    // 印の無い送信も同じ
    post(contactInvitePath($client), ['name' => '別の人', 'email' => 'other@example.com'])->assertRedirect(contactInvitePath($client));

    expect(contactRows())->toBe($before);
    (new SessionClient('10.0.0.2'))->post($path, CONTACT_REGISTRATION)->assertRedirect('/login');
});

test('登録の途中で担当者の行に結べなければ、User も残らず、招待は使われていないまま残り、ログにパスワードとリンクの元の値が無い。その後に登録できる', function () {
    invitedContact();
    $before = contactRows();
    $users = null;
    Event::listen('eloquent.updating: '.ClientContact::class, function () use (&$users): never {
        $users = User::query()->count();
        throw new RuntimeException('結ぶ途中の失敗（テスト）');
    });

    [$response, $log] = TraceLog::capture(fn (): TestResponse => post(CONTACT_LINK, [...CONTACT_REGISTRATION, 'name' => 'Ichiro Suzuki']));

    $response->assertServerError();
    expect($users)->toBe(1)
        ->and(contactRows())->toBe($before)
        ->and($log)->toContain("RegisterInvitedClientContact->handle(Object(SensitiveParameterValue), 'Ichiro Suzuki', Object(SensitiveParameterValue))")
        ->and($log)->not->toContain('himitsu')
        ->and($log)->not->toContain('ContactContact');

    Event::forget('eloquent.updating: '.ClientContact::class);
    post(CONTACT_LINK, CONTACT_REGISTRATION)->assertRedirect('/login');
});

test('招待の後に担当者の行が別の User に結ばれていたら、開いても送っても使えないリンクの画面になり、行は変わらず、氏名とメールアドレスの無い警告がログに残る', function () {
    $contact = invitedContact();
    $contact->user_id = User::factory()->clientContact()->createOne()->id;
    $contact->save();
    $before = contactRows();

    [$responses, $log] = TraceLog::capture(fn (): array => [get(CONTACT_LINK), post(CONTACT_LINK, CONTACT_REGISTRATION), post(CONTACT_LINK, ['password' => 'short'])]);
    foreach ($responses as $response) {
        contactUnusable($response);
    }

    expect(substr_count($log, '.WARNING: 招待の担当者の行が既に別のユーザーに結ばれている'))->toBe(3)
        ->and($log)->not->toContain('ichiro')
        ->and($log)->not->toContain('鈴木')
        ->and($log)->not->toContain(CONTACT_TOKEN);
    expect(contactRows())->toBe($before);
});

test('リンクを確かめた後、ロックの前に担当者の行が別の User に結ばれたら、使えないリンクの画面になり、User は増えない', function () {
    $contact = invitedContact();
    $other = User::factory()->clientContact()->createOne();
    $done = false;
    Event::listen(TransactionBeginning::class, function () use (&$done, $contact, $other): void {
        if (! $done) {
            $done = true;
            DB::table('client_contacts')->where('id', $contact->id)->update(['user_id' => $other->id]);
        }
    });

    contactUnusable(post(CONTACT_LINK, CONTACT_REGISTRATION));

    expect($done)->toBeTrue()
        ->and(User::query()->count())->toBe(1);
});

test('招待の後に同じメールアドレスの User ができていたら、使えないリンクの画面になり、その User と担当者の行は変わらない', function () {
    invitedContact();
    User::factory()->agent()->createOne(['email' => 'ICHIRO@example.com']);
    $before = contactRows();

    [$response, $log] = TraceLog::capture(fn (): TestResponse => post(CONTACT_LINK, CONTACT_REGISTRATION));

    contactUnusable($response);
    expect(contactRows())->toBe($before)
        ->and($log)->toContain('招待のメールアドレスのユーザーが既にいる')
        ->and(strtolower($log))->not->toContain('ichiro');
});

test('登録は、担当者の行、招待の順に主キーでロックしてから、User を作り、担当者に結び、招待を消す', function () {
    $contact = invitedContact();
    $invitation = Invitation::query()->sole();
    $queries = [];
    Event::listen(TransactionBeginning::class, function () use (&$queries): void {
        $queries = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });

    post(CONTACT_LINK, CONTACT_REGISTRATION)->assertRedirect('/login');

    $sql = array_column($queries, 0);
    expect($sql)->toHaveCount(5)
        ->and($sql[0] ?? '')->toContain('from `client_contacts`')->toContain('for update')
        ->and($queries[0][1] ?? null)->toBe([$contact->id])
        ->and($sql[1] ?? '')->toContain('from `invitations`')->toContain('for update')
        ->and($queries[1][1] ?? null)->toBe([$invitation->id])
        ->and($sql[2] ?? '')->toContain('insert into `users`')
        ->and($sql[3] ?? '')->toContain('update `client_contacts`')
        ->and($sql[4] ?? '')->toContain('delete from `invitations`');
});

test('リンクを確かめた後、ロックの前に別の要求が登録を済ませていたら、2つ目は使えないリンクの画面になる', function () {
    invitedContact();
    $done = false;
    Event::listen(TransactionBeginning::class, function () use (&$done): void {
        if (! $done) {
            $done = true;
            app(RegisterInvitedClientContact::class)->handle(CONTACT_TOKEN, '先の 一郎', 'saki-no-aikotoba');
        }
    });
    // 割り込みは2つ目のトランザクションの中で起きるので、巻き戻しの前の件数を見る
    $counts = [];
    DB::listen(function (QueryExecuted $query) use (&$counts): void {
        if (str_contains($query->sql, 'from `invitations`') && str_contains($query->sql, 'for update')) {
            $counts[] = [DB::table('users')->count(), DB::table('invitations')->count()];
        }
    });

    contactUnusable(post(CONTACT_LINK, CONTACT_REGISTRATION));

    expect($done)->toBeTrue()
        ->and($counts)->toBe([[0, 1], [1, 0]]);
});

test('期限の1秒前までは登録でき、期限の時刻からは、開くことも送ることもできない。使えない画面は、存在しない値のものと同じ', function () {
    invitedContact();

    travelTo(CarbonImmutable::parse('2027-01-12 10:00:00', 'Asia/Tokyo'));
    // Livewire の CSS は、テストの中の最初の画面にだけ違う形で入るので、比べる前に1つ開いておく
    get('/login')->assertOk();
    $screens = [
        contactUnusable(get(CONTACT_LINK)), contactUnusable(post(CONTACT_LINK, CONTACT_REGISTRATION)), contactUnusable(post(CONTACT_LINK, ['password' => 'short'])),
        contactUnusable(get('/invitations/'.str_repeat('0', 40))),
    ];
    expect(array_unique($screens))->toHaveCount(1)
        ->and(User::query()->count())->toBe(0);

    travelTo(CarbonImmutable::parse('2027-01-12 09:59:59', 'Asia/Tokyo'));
    post(CONTACT_LINK, CONTACT_REGISTRATION)->assertRedirect('/login');
    contactUnusable(get(CONTACT_LINK));
    expect(User::query()->sole()->role)->toBe(UserRole::ClientContact);
});

test('同じ IP からは、担当者のリンクもエンジニアのリンクも合わせて1分に30回まで。1分たつと開ける', function () {
    invitedContact();
    Invitation::factory()->withToken('EngineerEngineerEngineerEngineerEngineer')->createOne();
    $client = new SessionClient('10.0.0.1');

    foreach (range(1, 10) as $ignored) {
        $client->get(CONTACT_LINK)->assertOk();
        $client->get('/invitations/EngineerEngineerEngineerEngineerEngineer')->assertOk();
        $client->post(CONTACT_LINK, ['name' => ''])->assertRedirect(CONTACT_LINK);
    }
    $client->get(CONTACT_LINK)->assertTooManyRequests()->assertDontSee('鈴木')->assertDontSee(CONTACT_TOKEN);
    $client->post(CONTACT_LINK, CONTACT_REGISTRATION)->assertTooManyRequests();
    (new SessionClient('10.0.0.2'))->get(CONTACT_LINK)->assertOk();

    travelTo(now()->addMinute());
    $client->post(CONTACT_LINK, CONTACT_REGISTRATION)->assertRedirect('/login');
});

test('登録の画面のヘッダーと <title> は、エンジニアの招待と同じ', function () {
    invitedContact();
    Invitation::factory()->withToken('EngineerEngineerEngineerEngineerEngineer')->createOne();

    foreach ([CONTACT_LINK, '/invitations/EngineerEngineerEngineerEngineerEngineer'] as $url) {
        $response = get($url)->assertOk()->assertHeader('Referrer-Policy', 'same-origin')->assertSee('<title>登録 - Tulpa</title>', false);
        expect($response->headers->all('Cache-Control'))->toBe(['no-store, private']);
    }
});

test('パスワードか氏名が条件に合わなければ、ユーザーは増えず、セッションにも戻った画面にもパスワードが残らない', function (array $input, string $message) {
    /** @var array<string, string> $input */
    invitedContact();
    $before = contactRows();
    $client = new SessionClient;

    $client->post(CONTACT_LINK, [...CONTACT_REGISTRATION, ...$input])->assertRedirect(CONTACT_LINK);
    expect($client->storedSession())->not->toContain($input['password'] ?? CONTACT_PASSWORD);
    $client->get(CONTACT_LINK)->assertOk()->assertSee($message)->assertDontSee($input['password'] ?? CONTACT_PASSWORD);

    expect(contactRows())->toBe($before);
})->with([
    '11文字のパスワード' => [['password' => 'elevenchars', 'password_confirmation' => 'elevenchars'], 'パスワードは 12 文字以上で入力してください。'],
    '確認と不一致' => [['password_confirmation' => 'chigau-aikotoba'], 'パスワードが確認の入力と一致しません。'],
    '空の氏名' => [['name' => ''], '氏名を入力してください。'],
]);

test('<b> と " を含む氏名と会社名が、招待・発行・クライアントの詳細・登録の画面で、文字として出る', function () {
    $name = '<b>一郎</b> "引用"';
    $client = Client::factory()->createOne(['name' => '<b>会社X</b>']);
    contactInviteLogin();

    get(contactInvitePath($client))->assertOk()->assertSee('<b>会社X</b>')->assertDontSee('<b>', false);
    $issued = contactInvitePost($client, [...CONTACT_INPUT, 'name' => $name])->assertSee($name)->assertDontSee('<b>', false);
    get("/agent/clients/{$client->id}")->assertOk()->assertSee($name)->assertDontSee('<b>', false);
    (new SessionClient)->get(contactIssuedPath($issued))->assertOk()->assertSee('value="'.e($name).'"', false)->assertDontSee('<b>', false);
});

test('招待と登録は、招待・担当者・ユーザー・会社の表を、要る列だけで読む', function () {
    $client = Client::factory()->createOne();
    contactInviteLogin();

    // {client} の結び付けは会社を全列で読む（ほかのクライアントの画面と同じ）ので、招待は操作だけを見る
    $issued = NarrowSelect::assertNarrow(fn () => app(InviteClientContact::class)->handle($client, ...CONTACT_INPUT), ['users', 'invitations', 'client_contacts', 'clients']);
    auth()->logout();
    NarrowSelect::assertNarrow(fn () => post('/invitations/'.$issued->token, CONTACT_REGISTRATION)->assertRedirect('/login'), ['invitations', 'client_contacts']);
});

test('招待の種類は、知らない値・大文字・空を DB が受け付けない。種類を付けない保存も失敗する', function (?string $type) {
    $id = Invitation::factory()->createOne()->id;
    $row = (array) DB::table('invitations')->where('id', $id)->first();
    unset($row['id'], $row['type']);

    expect(fn () => DB::table('invitations')->where('id', $id)->update(['type' => $type]))->toThrow(QueryException::class);
    DB::table('invitations')->where('id', $id)->delete();
    expect(fn () => DB::table('invitations')->insert([...$row, 'type' => $type]))->toThrow(QueryException::class);
    // 種類の列に既定値が残っていると、付け忘れがエンジニアの招待になる
    expect(fn () => DB::table('invitations')->insert($row))->toThrow(QueryException::class, "'type'");
    DB::table('invitations')->insert([...$row, 'type' => 'engineer']);
})->with(['owner', 'ENGINEER', 'engineer ', 'client_contact ', '', null]);

test('モデルが知らない種類の招待を読むと、例外になる', function () {
    $invitation = (new Invitation)->setRawAttributes(['type' => 'owner']);

    expect(fn () => $invitation->type)->toThrow(ValueError::class);
});

test('招待の種類と相手の列の、合わない組を DB が受け付けない', function (string $type, bool $withContact, bool $withLead) {
    $contactId = $withContact ? ClientContact::factory()->createOne()->id : null;
    $leadId = $withLead ? EngineerLead::factory()->createOne()->id : null;
    $id = Invitation::factory()->createOne()->id;

    expect(fn () => DB::table('invitations')->where('id', $id)->update(['type' => $type, 'client_contact_id' => $contactId, 'engineer_lead_id' => $leadId]))
        ->toThrow(QueryException::class, 'invitations_target_check');
})->with([
    '担当者の行の無い担当者の招待' => ['client_contact', false, false],
    '担当者の行の無い、見込みの付いた担当者の招待' => ['client_contact', false, true],
    '見込みの付いた担当者の招待' => ['client_contact', true, true],
    '担当者の行のあるエンジニアの招待' => ['engineer', true, false],
    '担当者の行と見込みのあるエンジニアの招待' => ['engineer', true, true],
]);

test('1人の担当者に招待は1件で、招待中の担当者の行は消せない', function () {
    $contact = invitedContact();

    expect(fn () => Invitation::factory()->forContact($contact)->createOne(['email' => 'other@example.com']))->toThrow(QueryException::class)
        ->and(fn () => $contact->delete())->toThrow(QueryException::class)
        ->and(ClientContact::query()->count())->toBe(1);
});
