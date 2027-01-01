<?php

use App\Actions\RegisterInvitedEngineer;
use App\Enums\UserRole;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\InviteForm;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;
use Tests\Support\SessionClient;
use Tests\Support\StoredText;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// 招待された本人が、登録リンクから登録する（ExecPlan 023 U1。access-control-and-roles.md「6.6」「6.7」、open-questions.md「2.8」）。
// 発行する側は EngineerInvitationTest

uses(RefreshDatabase::class);

const REGISTRATION_TOKEN = 'TestTokenTestTokenTestTokenTestTokenTest';

const REGISTRATION_PATH = '/invitations/'.REGISTRATION_TOKEN;

const REGISTRATION_PASSWORD = 'himitsu-no-aikotoba';

const REGISTRATION_INPUT = [
    'name' => '山田 はなこ',
    'password' => REGISTRATION_PASSWORD,
    'password_confirmation' => REGISTRATION_PASSWORD,
];

/**
 * 例の招待（2027-01-05 10:00:00 に発行した「山田 花子」）を作り、時刻をその時に固定する
 *
 * @param  array<string, mixed>  $attributes
 */
function registrationInvitation(array $attributes = []): Invitation
{
    travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', 'Asia/Tokyo'));

    return Invitation::factory()->withToken(REGISTRATION_TOKEN)
        ->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', ...$attributes]);
}

/**
 * 使えないリンクの画面の本文（要求ごとに変わる CSRF の値を除く）と、ヘッダーの名前
 *
 * @param  TestResponse<Response>  $response
 * @return array{string, list<string>}
 */
function unusableLinkScreen(TestResponse $response): array
{
    $response->assertNotFound()
        ->assertSee('この登録リンクは使えません')
        ->assertSee('href="'.route('login').'"', false)
        ->assertDontSee('花子')
        ->assertDontSee('hanako')
        ->assertHeader('Referrer-Policy', 'same-origin');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $names = array_keys($response->headers->all());
    sort($names);

    return [(string) preg_replace('/data-csrf="[^"]*"/', 'data-csrf', (string) $response->getContent()), $names];
}

/**
 * 登録の画面の、その名前の入力欄のタグ
 */
function registrationInput(string $html, string $attribute): string
{
    expect(preg_match_all('/<input\s[^>]*'.preg_quote($attribute, '/').'[^>]*>/', $html, $matches))->toBe(1, $attribute);

    return $matches[0][0] ?? '';
}

test('正常系の通し: 発行されたリンクを未ログインで開き、氏名を直して登録し、決めたパスワードでログインすると、エンジニアの入口に着く', function () {
    travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', 'Asia/Tokyo'));
    $agent = User::factory()->agent()->createOne();
    $agentClient = new SessionClient('10.0.0.1');
    $agentClient->post('/login', ['email' => $agent->email, 'password' => 'password']);
    $key = InviteForm::key($agentClient->get('/agent/engineers/invitations/create'));
    $issued = (string) $agentClient->post('/agent/engineers/invitations/create', ['name' => '山田 花子', 'email' => 'hanako@example.com', ...$key])
        ->assertOk()->assertSee('2027-01-12 10:00')->getContent();
    expect(preg_match('~http[^<\s"]*(/invitations/[^<\s"]+)~', $issued, $matches))->toBe(1);
    $path = $matches[1] ?? '';

    $client = new SessionClient('10.0.0.2');
    $html = (string) $client->get($path)->assertOk()->getContent();
    PageHeading::assertOne($html, 'Tulpaへの登録');
    $email = registrationInput($html, 'value="hanako@example.com"');
    expect(registrationInput($html, 'name="name"'))->toContain('value="山田 花子"')
        ->and($email)->toContain(' readonly')
        ->and($email)->not->toContain('name=');

    $client->post($path, REGISTRATION_INPUT)->assertRedirect('/login');
    expect($client->isAuthenticated())->toBeFalse();
    $client->get('/login')->assertOk()->assertSee('登録が済みました。');
    $client->post('/login', ['email' => 'hanako@example.com', 'password' => REGISTRATION_PASSWORD])->assertRedirect('/');
    $client->get('/')->assertRedirect('/engineer');
    $client->get('/engineer')->assertOk();
    // 未登録の表示と、Engineer のある人にだけ出る登録への入口
    $client->get('/engineer/profile')->assertOk()->assertSee('スキルシートはまだ登録されていません。')->assertSee('スキルシートを登録する');

    $user = User::query()->where('email', 'hanako@example.com')->sole();
    expect($user->role)->toBe(UserRole::Engineer)
        ->and($user->name)->toBe('山田 はなこ')
        ->and($user->email_verified_at)->toBeNull()
        ->and(Engineer::query()->sole()->user_id)->toBe($user->id)
        ->and(Engineer::query()->sole()->engineer_lead_id)->toBeNull()
        ->and(Invitation::query()->count())->toBe(0);
});

test('ログイン済みの人が登録リンクを開く・送ると、自分の入口へ送られ、招待は使われない', function (UserRole $role) {
    registrationInvitation();
    $user = User::factory()->createOne(['role' => $role]);
    actingAs($user);

    get(REGISTRATION_PATH)->assertRedirect('/');
    post(REGISTRATION_PATH, REGISTRATION_INPUT)->assertRedirect('/');
    get('/')->assertRedirect(route($role->homeRouteName()));

    expect(Invitation::query()->count())->toBe(1)
        ->and(User::query()->count())->toBe(1);
})->with(UserRole::cases());

test('期限の1秒前までは登録でき、期限の時刻からは、開くことも送ることもできない', function () {
    registrationInvitation();

    travelTo(CarbonImmutable::parse('2027-01-12 10:00:00', 'Asia/Tokyo'));
    unusableLinkScreen(get(REGISTRATION_PATH));
    unusableLinkScreen(post(REGISTRATION_PATH, REGISTRATION_INPUT));
    expect(User::query()->count())->toBe(0);

    travelTo(CarbonImmutable::parse('2027-01-12 09:59:59', 'Asia/Tokyo'));
    get(REGISTRATION_PATH)->assertOk();
    post(REGISTRATION_PATH, REGISTRATION_INPUT)->assertRedirect('/login');
    expect(User::query()->sole()->email)->toBe('hanako@example.com');
});

test('使用済み・期限切れ・存在しない値・形の違う値は、開いても、正しい入力でも誤った入力でも送っても、どれも同じ 404 の画面になる', function () {
    registrationInvitation();
    post(REGISTRATION_PATH, REGISTRATION_INPUT)->assertRedirect('/login');
    // 登録が済んだという通知を先に出しておく（残っていると、次の画面の比べに混ざる）
    get('/login')->assertOk();
    Invitation::factory()->withToken('ExpiredExpiredExpiredExpiredExpiredExpir')
        ->createOne(['name' => '山田 花子', 'email' => 'hanako2@example.com', 'expires_at' => now()->subSecond()]);
    $users = User::query()->count();

    $screens = [];
    foreach ([
        REGISTRATION_TOKEN,
        'ExpiredExpiredExpiredExpiredExpiredExpir',
        str_repeat('0', 40),
        'x', '%20', '%00', '%3Cb%3E', '%E3%81%82', "'%20or%201=1", str_repeat('a', 2000),
    ] as $value) {
        $screens[] = unusableLinkScreen(get('/invitations/'.$value));
        $screens[] = unusableLinkScreen(post('/invitations/'.$value, REGISTRATION_INPUT));
        $screens[] = unusableLinkScreen(post('/invitations/'.$value, ['password' => 'short']));
        // 回数の制限にかからないよう、送り元を数え直す
        travelTo(now()->addMinute());
    }

    expect(array_unique($screens, SORT_REGULAR))->toHaveCount(1)
        ->and(User::query()->count())->toBe($users)
        ->and(Invitation::query()->count())->toBe(1);
});

test('リンクを3回開いても招待は使われず、その後に登録できる', function () {
    registrationInvitation();

    foreach (range(1, 3) as $ignored) {
        get(REGISTRATION_PATH)->assertOk()->assertSee('hanako@example.com');
    }
    post(REGISTRATION_PATH, REGISTRATION_INPUT)->assertRedirect('/login');

    expect(User::query()->sole()->email)->toBe('hanako@example.com');
});

test('登録の要求にロール・メールアドレス・見込み・ユーザーの id を足しても、使わない', function () {
    registrationInvitation();
    $lead = EngineerLead::factory()->createOne();
    $other = User::factory()->agent()->createOne();

    post(REGISTRATION_PATH.'?role=owner&email=query@example.com', [
        ...REGISTRATION_INPUT, 'role' => 'owner', 'email' => 'other@example.com', 'engineer_lead_id' => $lead->id, 'user_id' => $other->id,
        'id' => 999, 'email_verified_at' => '2027-01-01 00:00:00', 'token' => 'x', 'invitation_id' => 999,
    ])->assertRedirect('/login');

    $user = User::query()->whereKeyNot($other->id)->sole();
    $engineer = Engineer::query()->sole();
    expect($user->role)->toBe(UserRole::Engineer)
        ->and($user->email)->toBe('hanako@example.com')
        ->and($user->email_verified_at)->toBeNull()
        ->and($engineer->user_id)->toBe($user->id)
        ->and($engineer->engineer_lead_id)->toBeNull();
});

test('パスワードか氏名が条件に合わなければ、理由を日本語で出してユーザーを増やさず、氏名だけを残し、同じリンクで続けて登録できる', function (array $input, string $field, string $message) {
    /** @var array<string, string> $input */
    registrationInvitation();
    $client = new SessionClient;
    $client->get(REGISTRATION_PATH)->assertOk();

    // 足したメールアドレスも、戻った画面に出さない
    $client->post(REGISTRATION_PATH, [...REGISTRATION_INPUT, 'email' => 'other@example.com', ...$input])->assertRedirect(REGISTRATION_PATH);
    // セッションは JSON で保存され、NUL などが \uXXXX の形になるので、元の文字に戻して探す
    foreach (array_filter([$input['password'] ?? REGISTRATION_PASSWORD, $input['password_confirmation'] ?? '']) as $password) {
        expect(StoredText::plain($client->storedSession()))->not->toContain($password);
    }
    $html = (string) $client->get(REGISTRATION_PATH)->assertOk()->assertDontSee('other@example.com')->getContent();

    expect($html)->toMatch('/<p id="error-'.$field.'" role="alert"[^>]*>'.preg_quote($message, '/').'/')
        ->and(substr_count($html, 'role="alert"'))->toBe(1)
        ->and(registrationInput($html, 'name="name"'))->toContain('value="'.($input['name'] ?? REGISTRATION_INPUT['name']).'"')
        ->and(registrationInput($html, 'value="hanako@example.com"'))->toContain(' readonly')
        ->and(registrationInput($html, 'name="password"'))->not->toContain('value=')
        ->and(registrationInput($html, 'name="password_confirmation"'))->not->toContain('value=')
        ->and(User::query()->count())->toBe(0);

    $client->post(REGISTRATION_PATH, REGISTRATION_INPUT)->assertRedirect('/login');
    expect(User::query()->sole()->role)->toBe(UserRole::Engineer);
})->with([
    '11文字のパスワード' => [['password' => 'elevenchars', 'password_confirmation' => 'elevenchars'], 'password', 'パスワードは 12 文字以上で入力してください。'],
    '73バイトのパスワード' => [['password' => str_repeat('p', 73), 'password_confirmation' => str_repeat('p', 73)], 'password', 'パスワードは 72 バイト以内で入力してください'],
    '確認と不一致' => [['password_confirmation' => REGISTRATION_PASSWORD.'x'], 'password', 'パスワードが確認の入力と一致しません。'],
    'NUL を含むパスワード' => [['password' => "himitsu-no\0aikotoba", 'password_confirmation' => "himitsu-no\0aikotoba"], 'password', 'パスワードに、使えない制御文字（NUL）が入っています。入力し直してください。'],
    '空の氏名' => [['name' => ''], 'name', '氏名を入力してください。'],
    '256文字の氏名' => [['name' => str_repeat('あ', 256)], 'name', '氏名は 255 文字以内で入力してください。'],
]);

test('招待の後に同じメールアドレスの User ができていたら、使えないリンクの画面になり、その User は変わらず、メールアドレスを含まない警告がログに残る', function () {
    registrationInvitation();
    $existing = User::factory()->agent()->createOne(['email' => 'HANAKO@example.com']);
    $before = $existing->refresh()->getAttributes();

    [$response, $log] = TraceLog::capture(fn (): TestResponse => post(REGISTRATION_PATH, REGISTRATION_INPUT));

    unusableLinkScreen($response);
    expect(User::query()->sole()->getAttributes())->toBe($before)
        ->and(Engineer::query()->count())->toBe(0)
        ->and(Invitation::query()->count())->toBe(1)
        ->and(substr_count($log, '.WARNING: '))->toBe(1)
        ->and($log)->toContain('招待のメールアドレスのユーザーが既にいる')
        ->and(strtolower($log))->not->toContain('hanako')
        ->and($log)->not->toContain('$2y$')
        ->and($log)->not->toContain(REGISTRATION_TOKEN);
});

test('使えないリンクは、ログに何も書かない', function () {
    [$response, $log] = TraceLog::capture(fn (): TestResponse => post(REGISTRATION_PATH, REGISTRATION_INPUT));

    unusableLinkScreen($response);
    expect(trim($log))->toBe('');
});

test('User を作った後で例外が起きると、User も残らず、招待も使われていないまま残り、ログとトレースにパスワードとリンクの元の値が無い', function () {
    registrationInvitation();
    $usersAtFailure = null;
    Event::listen('eloquent.creating: '.Engineer::class, function () use (&$usersAtFailure): never {
        $usersAtFailure = User::query()->count();
        throw new RuntimeException('作成の途中の失敗（テスト）');
    });

    [$response, $log] = TraceLog::capture(fn (): TestResponse => post(REGISTRATION_PATH, [...REGISTRATION_INPUT, 'name' => 'Hanako Yamada']));

    $response->assertServerError();
    expect($usersAtFailure)->toBe(1)
        ->and(User::query()->count())->toBe(0)
        ->and(Engineer::query()->count())->toBe(0)
        ->and(Invitation::query()->count())->toBe(1);
    // 引数が残る設定で動いたこと（氏名が残る）と、値が伏せられたこと。トレースは文字列の先頭だけを残すので、先頭で探す
    expect($log)->toContain('RegisterInvitedEngineer->handle(')
        ->toContain("Object(SensitiveParameterValue), 'Hanako Yamada', Object(SensitiveParameterValue))")
        ->and($log)->not->toContain('himitsu')
        ->and($log)->not->toContain('TestToken');

    Event::forget('eloquent.creating: '.Engineer::class);
    post(REGISTRATION_PATH, REGISTRATION_INPUT)->assertRedirect('/login');
    expect(User::query()->count())->toBe(1);
});

test('登録は、招待の行をロックしてから、User と Engineer を作り、招待を消す', function () {
    $invitation = registrationInvitation();
    $queries = [];
    Event::listen(TransactionBeginning::class, function () use (&$queries): void {
        $queries = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });

    post(REGISTRATION_PATH, REGISTRATION_INPUT)->assertRedirect('/login');

    $sql = array_column($queries, 0);
    expect($sql)->toHaveCount(4)
        ->and($sql[0] ?? '')->toContain('from `invitations`')->toContain('for update')
        ->and($queries[0][1] ?? null)->toBe([$invitation->id])
        ->and($sql[1] ?? '')->toContain('insert into `users`')
        ->and($sql[2] ?? '')->toContain('insert into `engineers`')
        ->and($sql[3] ?? '')->toContain('delete from `invitations`');
});

test('リンクを確かめた後、ロックの前に別の要求が登録を済ませていたら、2つ目は使えないリンクの画面になり、User と Engineer は1件ずつ', function () {
    registrationInvitation();
    $interrupted = false;
    Event::listen(TransactionBeginning::class, function () use (&$interrupted): void {
        if (! $interrupted) {
            $interrupted = true;
            app(RegisterInvitedEngineer::class)->handle(REGISTRATION_TOKEN, '先の 花子', 'saki-no-aikotoba');
        }
    });

    // 割り込みは2つ目のトランザクションの中で起きるので、巻き戻しで先の登録まで消えないよう、応答の番号と、巻き戻しの前の件数を見る
    $counts = [];
    DB::listen(function (QueryExecuted $query) use (&$counts): void {
        if (str_contains($query->sql, 'for update')) {
            $counts[] = [DB::table('users')->count(), DB::table('engineers')->count(), DB::table('invitations')->count()];
        }
    });
    unusableLinkScreen(post(REGISTRATION_PATH, REGISTRATION_INPUT));

    expect($interrupted)->toBeTrue()
        ->and($counts)->toBe([[0, 0, 1], [1, 1, 0]]);
});

test('登録の画面は no-store と Referrer-Policy: same-origin を持ち、<title> に氏名とメールアドレスが無い', function () {
    registrationInvitation();

    $response = get(REGISTRATION_PATH)->assertOk()->assertHeader('Referrer-Policy', 'same-origin');

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $response->getContent())->toContain('<title>登録 - Tulpa</title>');
});

test('同じ IP からは、開くことと送ることを合わせて1分に30回まで。31回目は、使えるリンクでも使えないリンクでも 429 になり、1分たつと開ける。別の IP は別に数える', function () {
    registrationInvitation();
    $client = new SessionClient('10.0.0.1');

    foreach (range(1, 10) as $ignored) {
        $client->get(REGISTRATION_PATH)->assertOk();
        $client->get('/invitations/unknown')->assertNotFound();
        $client->post(REGISTRATION_PATH, ['name' => ''])->assertRedirect(REGISTRATION_PATH);
    }
    $client->get(REGISTRATION_PATH)->assertTooManyRequests()->assertSee('アクセスが多すぎます')->assertDontSee('花子');
    $client->get('/invitations/unknown')->assertTooManyRequests();
    $client->post(REGISTRATION_PATH, REGISTRATION_INPUT)->assertTooManyRequests();
    $client->post('/invitations/unknown', REGISTRATION_INPUT)->assertTooManyRequests();
    expect(User::query()->count())->toBe(0);

    (new SessionClient('10.0.0.2'))->get(REGISTRATION_PATH)->assertOk();
    // ログインの画面には効かない
    $client->get('/login')->assertOk();

    travelTo(now()->addSeconds(59));
    $client->get(REGISTRATION_PATH)->assertTooManyRequests();
    travelTo(now()->addSecond());
    $client->get(REGISTRATION_PATH)->assertOk();
});

// 登録リンクの値は URL にあるので、外部へのリンクや読み込みがあると、Referer で外へ出うる（access-control-and-roles.md「6.7」）
test('登録リンクの URL で出る画面は、どれも外部へのリンクも読み込みも持たず、429 の画面には登録リンクの値も出ない', function () {
    registrationInvitation();
    $client = new SessionClient('10.0.0.3');
    $screens = ['登録' => $client->get(REGISTRATION_PATH)->assertOk(), '使えない' => $client->get('/invitations/unknown')->assertNotFound()];
    foreach (range(3, 30) as $ignored) {
        $client->get(REGISTRATION_PATH)->assertOk();
    }
    $screens['回数の制限'] = $client->get(REGISTRATION_PATH)->assertTooManyRequests()->assertDontSee(REGISTRATION_TOKEN);

    foreach ($screens as $name => $response) {
        $html = (string) $response->getContent();
        // 画面が指す先（属性の値と、CSS の url()・@import・スクリプトの中の URL）のうち、自分のサーバでないもの
        preg_match_all('#(?:https?:)?\\\\?/\\\\?/[^\s"\'<>)]+#i', $html, $urls);
        $external = array_values(array_filter($urls[0], fn (string $url): bool => parse_url(stripslashes($url), PHP_URL_HOST) !== 'localhost'));

        expect($urls[0])->not->toBe([], $name)
            ->and($external)->toBe([], $name);
    }
});

test('登録リンクの画面・使えないリンクの画面の Cache-Control は、グループの指定と重ならず no-store, private の1つになる', function () {
    registrationInvitation();

    expect(get(REGISTRATION_PATH)->assertOk()->headers->all('Cache-Control'))->toBe(['no-store, private'])
        ->and(get('/invitations/unknown')->assertNotFound()->headers->all('Cache-Control'))->toBe(['no-store, private'])
        ->and(post('/invitations/unknown', REGISTRATION_INPUT)->assertNotFound()->headers->all('Cache-Control'))->toBe(['no-store, private']);
});

test('<b> と " を含む氏名が、登録の画面の欄に文字として出る', function () {
    registrationInvitation(['name' => '<b>花子</b> "引用"']);

    $html = (string) get(REGISTRATION_PATH)->assertOk()->assertDontSee('<b>', false)->getContent();

    expect($html)->toContain('value="'.e('<b>花子</b> "引用"').'"');
});

test('登録の画面と送信は、招待の表を全列で読まず、users を読まない', function () {
    registrationInvitation();
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    NarrowSelect::assertNarrow(fn () => get(REGISTRATION_PATH)->assertOk(), ['invitations']);
    NarrowSelect::assertNarrow(fn () => post(REGISTRATION_PATH, REGISTRATION_INPUT)->assertRedirect('/login'), ['invitations']);

    expect(array_filter($sql, fn (string $query): bool => str_starts_with($query, 'select') && str_contains($query, '`users`')))->toBe([]);
});

test('bcrypt のハッシュの形のパスワードでも、ハッシュにして保存する', function () {
    registrationInvitation();
    $password = password_hash('another-password', PASSWORD_BCRYPT, ['cost' => 4]);

    post(REGISTRATION_PATH, [...REGISTRATION_INPUT, 'password' => $password, 'password_confirmation' => $password])->assertRedirect('/login');

    expect(Hash::check($password, User::query()->sole()->password))->toBeTrue();
});
