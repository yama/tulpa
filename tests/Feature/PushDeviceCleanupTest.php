<?php

use App\Enums\UserRole;
use App\Models\ClientContact;
use App\Models\PasswordResetEvent;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PushDevice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\PushDevices;
use Tests\Support\RegistrationForm;
use Tests\Support\ResetLink;
use Tests\Support\SessionClient;
use Tests\Support\TraceLog;

use function Pest\Laravel\post;
use function Pest\Laravel\travel;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withCookie;
use function Pest\Laravel\withHeader;

// ログアウト・別の人のログイン・パスワードの決め直しで、差戻しの通知を受け取る端末の登録が消えること（ExecPlan 037 U3。
// access-control-and-roles.md「6.19」、open-questions.md「2.24」）。ログアウトの後にブラウザの側の購読を解くことは tests/Browser/PushSettingJourneyTest.php

uses(RefreshDatabase::class);

const CLEANUP_PASSWORD = 'new-password-2027';

beforeEach(function () {
    travelTo(CarbonImmutable::parse('2027-02-01 09:00:00', 'Asia/Tokyo'));
    Http::preventStrayRequests();
    PushDevices::configure();
});

function cleanupUser(string $email, UserRole $role = UserRole::Engineer): User
{
    return User::factory()->createOne(['email' => $email, 'role' => $role]);
}

/**
 * その人の端末を登録し、クッキーの乱数を返す
 */
function cleanupDevice(User $user): string
{
    $token = PushDevice::newToken();
    PushSubscription::factory()->createOne(['user_id' => $user->id, 'device_hash' => PushSubscription::fingerprint($token)]);

    return $token;
}

/**
 * 残っている登録の、端末のハッシュ（古い順）
 *
 * @return list<string>
 */
function cleanupLeft(): array
{
    return array_values(PushSubscription::query()->orderBy('id')->get()->map(fn (PushSubscription $row): string => $row->device_hash)->all());
}

/**
 * @return list<string>
 */
function cleanupHashes(string ...$tokens): array
{
    return array_values(array_map(PushSubscription::fingerprint(...), $tokens));
}

/**
 * @return TestResponse<Response>
 */
function cleanupLogin(SessionClient $client, string $email, string $password = 'password'): TestResponse
{
    return $client->post('/login', ['email' => $email, 'password' => $password]);
}

/**
 * 登録を消す SQL を失敗させる
 */
function breakCleanup(): void
{
    DB::beforeExecuting(function (string $sql, array $bindings): void {
        if (str_starts_with($sql, 'delete from `push_subscriptions`')) {
            throw new QueryException('mysql', $sql, $bindings, new PDOException('消す処理の失敗（テスト）'));
        }
    });
}

test('正常系の通し: 花子がログアウトすると、その端末の登録だけが消え、花子の別の端末と次郎の登録は残る。セッションが切れた後に押しても同じ', function (int $minutes) {
    [$hanako, $jiro] = [cleanupUser('hanako@example.com'), cleanupUser('jiro@example.com')];
    [$here, $other, $jiros] = [cleanupDevice($hanako), cleanupDevice($hanako), cleanupDevice($jiro)];
    withCookie(PushDevice::COOKIE, $here);
    $client = new SessionClient;
    cleanupLogin($client, 'hanako@example.com')->assertRedirect('/');
    expect(cleanupLeft())->toBe(cleanupHashes($here, $other, $jiros));
    travel($minutes)->minutes();
    $before = $client->sessionId();

    $response = $client->post('/logout')->assertRedirect(route('login'))->assertCookieExpired(PushDevice::COOKIE);

    expect(cleanupLeft())->toBe(cleanupHashes($other, $jiros))
        ->and($response->getStatusCode())->toBe(302)
        ->and($client->sessionId())->not->toBe($before)
        ->and($client->isAuthenticated())->toBeFalse();
    // もう一度送っても、同じ応答
    $client->post('/logout')->assertRedirect(route('login'));
    expect(cleanupLeft())->toHaveCount(2);
})->with(['ログイン中' => 1, 'セッションが切れた後' => 121]);

test('クッキーが無いか、でたらめか、もう無い端末のものなら、ログアウトもログインも同じ応答で、何も消えない', function (?string $cookie) {
    $hanako = cleanupUser('hanako@example.com');
    cleanupUser('jiro@example.com');
    $token = cleanupDevice($hanako);
    if ($cookie !== null) {
        withCookie(PushDevice::COOKIE, $cookie);
    }
    $client = new SessionClient;

    $client->post('/logout')->assertRedirect(route('login'));
    cleanupLogin($client, 'jiro@example.com')->assertRedirect('/');
    expect($client->isAuthenticated())->toBeTrue();
    $client->post('/logout')->assertRedirect(route('login'));

    expect($client->isAuthenticated())->toBeFalse()->and(cleanupLeft())->toBe(cleanupHashes($token));
})->with(['無い' => null, '空' => '', 'でたらめ' => "' or 1=1 --", '壊れた文字' => "\xff\0", '長い' => str_repeat('a', 3000), '古い値' => str_repeat('a', 64)]);

test('暗号化されていない値や、別のクッキーの値を写したものは、読まれずに、何も消えない', function () {
    $token = cleanupDevice(cleanupUser('hanako@example.com'));

    Pest\Laravel\withUnencryptedCookie(PushDevice::COOKIE, $token)->post('/logout')->assertRedirect(route('login'));

    expect(cleanupLeft())->toBe(cleanupHashes($token));
});

test('花子のセッションが切れた端末で、花子がまたログインすると登録は残り、クッキーの期限が延びる', function () {
    $token = cleanupDevice(cleanupUser('hanako@example.com'));
    withCookie(PushDevice::COOKIE, $token);

    $response = cleanupLogin(new SessionClient, 'hanako@example.com')->assertRedirect('/');

    $cookie = $response->getCookie(PushDevice::COOKIE);
    expect(cleanupLeft())->toBe(cleanupHashes($token))
        ->and($cookie?->getValue())->toBe($token)
        ->and($cookie?->getExpiresTime())->toBe(now()->addDays(400)->getTimestamp())
        ->and($cookie?->isHttpOnly())->toBeTrue()
        ->and($cookie?->getSameSite())->toBe('lax');
});

test('花子のセッションが切れた端末で、別の人がログインすると、役割によらずその端末の登録だけが消える。失敗したときは消えない', function (UserRole $role) {
    $hanako = cleanupUser('hanako@example.com');
    [$here, $other] = [cleanupDevice($hanako), cleanupDevice($hanako)];
    cleanupUser('next@example.com', $role);
    withCookie(PushDevice::COOKIE, $here);
    $client = new SessionClient;

    cleanupLogin($client, 'next@example.com', 'wrong')->assertRedirect(route('login'));
    expect(cleanupLeft())->toBe(cleanupHashes($here, $other));

    cleanupLogin($client, 'next@example.com')->assertRedirect('/');
    expect(cleanupLeft())->toBe(cleanupHashes($other))->and($client->isAuthenticated())->toBeTrue();
})->with(UserRole::cases());

test('未ログインのまま画面を開いても、登録は消えず、購読を解く部品も出ない。GET /logout は 405', function (string $path, int $status) {
    RegistrationForm::config();
    $token = cleanupDevice(cleanupUser('hanako@example.com'));
    withCookie(PushDevice::COOKIE, $token);
    $client = new SessionClient;
    cleanupLogin($client, 'hanako@example.com');
    travel(121)->minutes();

    $response = $path === '/logout' ? Pest\Laravel\get($path) : $client->get($path);

    $response->assertStatus($status);
    if ($path !== '/logout') {
        $client->get('/login')->assertOk()->assertDontSee('serviceWorker');
    }
    expect(cleanupLeft())->toBe(cleanupHashes($token));
})->with([['/login', 200], ['/', 302], ['/engineer', 302], ['/engineer-registration', 200], ['/logout', 405]]);

test('購読を解く部品は、ログアウトの直後のログイン画面に1回だけ出る', function (bool $isLoggedIn) {
    cleanupUser('hanako@example.com');
    $client = new SessionClient;
    if ($isLoggedIn) {
        cleanupLogin($client, 'hanako@example.com');
    }
    $client->post('/logout');

    $client->get('/login')->assertOk()->assertSee('serviceWorker')->assertSee('unsubscribe');
    $client->get('/login')->assertOk()->assertDontSee('serviceWorker');
})->with(['ログイン中' => true, 'セッションが切れた後' => false]);

test('ログアウトには CSRF の検査がかかったまま。よそのサイトからと、送信元の分からない送信は 419 で、登録もログインも残る。同じサイトからなら、切れた後でも通る', function (?string $site, bool $isExpired, int $status) {
    $token = cleanupDevice(cleanupUser('hanako@example.com'));
    withCookie(PushDevice::COOKIE, $token);
    $client = new SessionClient;
    cleanupLogin($client, 'hanako@example.com');
    if ($isExpired) {
        travel(121)->minutes();
    }
    // Laravel は、テストの実行中は CSRF の検査を飛ばす
    app()->detectEnvironment(fn (): string => 'local');
    if ($site !== null) {
        withHeader('Sec-Fetch-Site', $site);
    }

    $client->post('/logout')->assertStatus($status);

    expect(cleanupLeft())->toBe($status === 419 ? cleanupHashes($token) : [])
        ->and($client->isAuthenticated())->toBe($status === 419 && ! $isExpired);
})->with([
    'よそのサイト' => ['cross-site', false, 419],
    'よそのサイト（切れた後）' => ['cross-site', true, 419],
    '同じドメインの別のサイト' => ['same-site', false, 419],
    'ヘッダーが無い' => [null, false, 419],
    'ヘッダーが無い（切れた後）' => [null, true, 419],
    '同じサイト' => ['same-origin', false, 302],
    '同じサイト（切れた後）' => ['same-origin', true, 302],
]);

test('ログインの後にパスワードが変わった人がログアウトを送っても、ログイン画面へ送られ、前のセッションは使えない', function () {
    $hanako = cleanupUser('hanako@example.com');
    $token = cleanupDevice($hanako);
    withCookie(PushDevice::COOKIE, $token);
    $client = new SessionClient;
    cleanupLogin($client, 'hanako@example.com');
    $client->get('/engineer')->assertOk();
    $before = $client->sessionId();
    $hanako->forceFill(['password' => Hash::make(CLEANUP_PASSWORD)])->save();

    $client->post('/logout')->assertRedirect(route('login'));

    expect($client->sessionId())->not->toBe($before)
        ->and(app('session.store')->getHandler()->read($before))->toBe('')
        ->and($client->isAuthenticated())->toBeFalse()
        ->and(cleanupLeft())->toBe([]);
    $client->get('/engineer')->assertRedirect(route('login'));
});

test('登録を消す処理が失敗しても、ログアウトとログインは同じ応答で終わり、失敗だけがログに残る。クッキーは残り、次のログインで消せる', function (bool $isLogin) {
    $hanako = cleanupUser('hanako@example.com');
    cleanupUser('jiro@example.com');
    $token = cleanupDevice($hanako);
    withCookie(PushDevice::COOKIE, $token);
    $client = new SessionClient;
    if (! $isLogin) {
        cleanupLogin($client, 'hanako@example.com');
    }
    breakCleanup();

    [$response, $log] = TraceLog::capture(fn (): TestResponse => $isLogin ? cleanupLogin($client, 'jiro@example.com') : $client->post('/logout'));

    $response->assertRedirect($isLogin ? '/' : route('login'));
    expect($client->isAuthenticated())->toBe($isLogin)
        ->and(cleanupLeft())->toBe(cleanupHashes($token))
        ->and($log)->toContain('端末の通知の登録を消せなかった', json_encode(QueryException::class, JSON_THROW_ON_ERROR))
        ->and(substr_count(trim($log), "\n"))->toBe(0)
        ->and($response->getCookie(PushDevice::COOKIE)?->isCleared() ?? false)->toBeFalse();
    PushDevices::assertHasNone($log, [$token, PushSubscription::fingerprint($token), 'https://fcm', 'delete from', 'hanako@example.com']);
})->with(['ログアウト' => false, 'ログイン' => true]);

test('クッキーの無い人のログインとログアウトは、登録の表を読まず、問い合わせが増えない', function (UserRole $role, int $login, int $logout) {
    $user = cleanupUser('user@example.com', $role);
    if ($role === UserRole::ClientContact) {
        ClientContact::factory()->for($user)->createOne();
    }
    $client = new SessionClient;
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    cleanupLogin($client, $user->email)->assertRedirect('/');
    $counts = [count($sql)];
    $client->post('/logout')->assertRedirect(route('login'));
    $counts[] = count($sql) - $counts[0];

    expect($counts)->toBe([$login, $logout])->and(implode("\n", $sql))->not->toContain('push_subscriptions');
})->with([
    // この機能を足す前の実測と同じ。担当者のログアウトだけは、ログインの要るまとまりの外へ出て、無効かを読む1回が減った（前は3）
    [UserRole::Engineer, 1, 2], [UserRole::Agent, 1, 2], [UserRole::Owner, 1, 2], [UserRole::ClientContact, 2, 2],
]);

test('花子が再設定リンクでパスワードを決め直すと、花子の登録は全部消え、次郎の分は残る。決め直せなかったときは消えない', function () {
    [$hanako, $jiro] = [cleanupUser('hanako@example.com'), cleanupUser('jiro@example.com')];
    $hanakos = [cleanupDevice($hanako), cleanupDevice($hanako)];
    $jiros = cleanupDevice($jiro);
    $path = ResetLink::path('hanako@example.com');
    $input = ['email' => 'hanako@example.com', 'password' => CLEANUP_PASSWORD, 'password_confirmation' => CLEANUP_PASSWORD];

    foreach ([['/reset-password/'.str_repeat('0', 64), $input], [$path, [...$input, 'email' => 'jiro@example.com']], [$path, [...$input, 'password_confirmation' => 'x']]] as [$to, $sent]) {
        post($to, $sent)->assertSessionHasErrors();
        expect(cleanupLeft())->toBe(cleanupHashes(...[...$hanakos, $jiros]));
    }

    post($path, $input)->assertRedirect('/login');

    expect(cleanupLeft())->toBe(cleanupHashes($jiros))
        ->and(Hash::check(CLEANUP_PASSWORD, $hanako->refresh()->password))->toBeTrue();
});

test('決め直しの途中で失敗したら、パスワードも登録も元のまま残る', function (Closure $break) {
    $hanako = cleanupUser('hanako@example.com');
    $token = cleanupDevice($hanako);
    $path = ResetLink::path('hanako@example.com');
    $before = $hanako->refresh()->password;
    $break();

    [$response, $log] = TraceLog::capture(fn (): TestResponse => post($path, ['email' => 'hanako@example.com', 'password' => CLEANUP_PASSWORD, 'password_confirmation' => CLEANUP_PASSWORD]));

    $response->assertStatus(500);
    expect($hanako->refresh()->password)->toBe($before)
        ->and(cleanupLeft())->toBe(cleanupHashes($token))
        ->and(DB::table('password_reset_tokens')->count())->toBe(1)
        ->and($log)->toContain('PasswordResetFailedException');
    PushDevices::assertHasNone($log, [PushSubscription::fingerprint($token), CLEANUP_PASSWORD]);
})->with([
    '登録を消すとき' => [fn () => breakCleanup()],
    '登録を消した後' => [fn () => Event::listen('eloquent.creating: '.PasswordResetEvent::class, fn () => throw new RuntimeException('記録の失敗（テスト）'))],
]);
