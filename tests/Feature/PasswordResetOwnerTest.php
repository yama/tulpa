<?php

use App\Actions\IssuePasswordResetLink;
use App\Enums\PasswordResetEventType as Type;
use App\Enums\UserRole;
use App\Http\Controllers\Owner\PasswordResetLinkController;
use App\Mail\PasswordChangedMail;
use App\Models\ClientContact;
use App\Models\PasswordResetEvent;
use App\Models\User;
use App\Services\LinkIssuance;
use App\View\PasswordResetDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\SetCacheHeaders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MailConfig;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;
use Tests\Support\PolicyProbe;
use Tests\Support\ResetLink;
use Tests\Support\SessionClient;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\flushSession;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withSession;

// オーナーが、パスワードの再設定の記録を見て、代わりに再設定リンクを出す（ExecPlan 026 U4。access-control-and-roles.md「6.9」、open-questions.md「2.12」「2.15」「7.26」）。
// 決め直すところの細かい場合分けは PasswordResetTest、メールは PasswordResetMailTest

uses(RefreshDatabase::class);

const RESET_LIST = '/owner/password-resets';

const RESET_LIST_PASSWORD = 'himitsu-no-aikotoba';

const RESET_LIST_BUTTON = '再設定リンクを出す</button>';

beforeEach(function () {
    resetListAt('10:00:00');
    Mail::fake();
});

function resetListAt(string $time): void
{
    travelTo(CarbonImmutable::parse("2027-02-01 {$time}", 'Asia/Tokyo'));
}

function resetListHanako(): User
{
    return User::factory()->engineer()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com'])->refresh();
}

function resetListOwner(): User
{
    return User::factory()->owner()->createOne(['name' => '大田 社長', 'email' => 'owner@example.com'])->refresh();
}

/**
 * フォームからログインした利用者（クッキーだけでつなぐ。未ログインの本人と行き来するため）
 */
function resetListLogin(User $user, string $password = 'password', string $ip = '10.0.0.1'): SessionClient
{
    $client = new SessionClient($ip);
    $client->post('/login', ['email' => $user->email, 'password' => $password])->assertRedirect('/');

    return $client;
}

function resetListPath(User $user): string
{
    return RESET_LIST.'/'.$user->id;
}

/**
 * その人として送る（$user が null なら未ログイン）。本番の設定では、テストでも CSRF の値が要る
 *
 * @param  array<string, mixed>  $input
 * @return TestResponse<Response>
 */
function resetListPost(?User $user, string $path, array $input): TestResponse
{
    flushSession();
    app('auth')->forgetGuards();
    $user === null || actingAs($user);
    withSession(['_token' => 'reset-list-csrf']);

    return post($path, ['_token' => 'reset-list-csrf', ...$input]);
}

/**
 * @return TestResponse<Response>
 */
function resetListGet(?User $user, string $path = RESET_LIST): TestResponse
{
    flushSession();
    app('auth')->forgetGuards();
    $user === null || actingAs($user);

    return get($path);
}

/**
 * 一覧の、その人のカード
 */
function resetListCard(string $html, string $email): string
{
    $cards = array_values(array_filter(preg_split('~(?=<div class="card)~', $html) ?: [], fn (string $card): bool => str_contains($card, '>'.$email.'</dd>')));
    expect($cards)->toHaveCount(1);

    return $cards[0] ?? '';
}

/**
 * 一覧が、その人の送信に付けた版（空もそのまま）
 */
function resetListVersion(string $html, User $user): string
{
    $card = resetListCard($html, $user->email);
    expect($card)->toContain('action="'.url(resetListPath($user)).'"')
        ->and(preg_match_all('~<input type="hidden" name="version" value="([^"]*)">~', $card, $matches))->toBe(1);

    return $matches[1][0] ?? '';
}

/**
 * 応答の画面に出た再設定リンク（1つだけ）
 *
 * @param  TestResponse<Response>  $response
 */
function resetListLink(TestResponse $response): string
{
    $html = (string) $response->assertOk()->getContent();
    expect(preg_match_all('~>(https?://[^<\s]*/reset-password/[0-9a-f]{64})</p>~', $html, $matches))->toBe(1)
        ->and(substr_count($html, '/reset-password/'))->toBe(1);

    return $matches[1][0] ?? '';
}

/**
 * 変わっていないことを見る行のすべて
 */
function resetListRows(): string
{
    return json_encode(array_map(fn (string $table) => DB::table($table)->orderBy('email')->get(), ['users', 'password_reset_tokens']), JSON_THROW_ON_ERROR)
        .PasswordResetEvent::query()->orderBy('id')->get()->toJson();
}

/**
 * 本人として、リンクから決め直す
 *
 * @return TestResponse<Response>
 */
function resetListComplete(string $link): TestResponse
{
    return resetListPost(null, (string) parse_url($link, PHP_URL_PATH), ['email' => 'hanako@example.com', 'password' => RESET_LIST_PASSWORD, 'password_confirmation' => RESET_LIST_PASSWORD]);
}

/**
 * 一覧へ戻され、開くと、その文だけが誤りとして出る
 *
 * @param  TestResponse<Response>  $response
 */
function assertResetListRefused(TestResponse $response, SessionClient $client, string $message): void
{
    $response->assertRedirect(RESET_LIST);
    $html = (string) $client->get(RESET_LIST)->assertOk()->getContent();
    expect(substr_count($html, 'role="alert"'))->toBe(1)
        ->and($html)->toContain('role="alert" class="alert alert-error">'.$message.'</p>');
}

// ---- who can do it

test('開ける人と、リンクを出せる相手は表のとおり。出せないときは、リンクも記録も作られない', function (?UserRole $role) {
    $user = $role === null ? null : User::factory()->createOne(['role' => $role])->refresh();
    $denied = fn (TestResponse $response): TestResponse => $role === null ? $response->assertRedirect(route('login')) : $response->assertForbidden();
    $targets = array_map(fn (UserRole $of): User => User::factory()->createOne(['role' => $of])->refresh(), UserRole::cases());
    $before = resetListRows();

    foreach ([RESET_LIST, resetListPath($targets[1])] as $path) {
        $opened = resetListGet($user, $path);
        match (true) {
            $role !== UserRole::Owner => $denied($opened),
            $path === RESET_LIST => $opened->assertOk(),
            default => $opened->assertRedirect(RESET_LIST),
        };
    }
    expect(resetListRows())->toBe($before);

    foreach ($role === UserRole::Owner ? [...$targets, $user] : $targets as $target) {
        $before = resetListRows();
        $sent = resetListPost($user, resetListPath($target), ['version' => '']);
        if ($role === UserRole::Owner && $target->role !== UserRole::Owner) {
            resetListLink($sent);
            expect(PasswordResetEvent::query()->where('user_id', $target->id)->sole()->issued_by_user_id)->toBe($user->id);
        } else {
            $denied($sent);
            expect(resetListRows())->toBe($before);
        }
        expect($user === null || PolicyProbe::status($user, 'issuePasswordResetLink', $target) === ($role === UserRole::Owner && $target->role !== UserRole::Owner ? 200 : 403))->toBeTrue();
    }
    // 番号の有無が、オーナーのほかに分からない
    $role === UserRole::Owner
        ? resetListPost($user, RESET_LIST.'/999999', ['version' => ''])->assertNotFound()
        : $denied(resetListPost($user, RESET_LIST.'/999999', ['version' => '']));
    expect($user === null || PolicyProbe::status($user, 'viewPasswordResets', User::class) === ($role === UserRole::Owner ? 200 : 403))->toBeTrue();
})->with([null, ...UserRole::cases()]);

test('一覧への入口は、エージェントの一覧にリンク1つで出て、誰の分も出せることが分かる', function () {
    resetListGet(resetListOwner(), '/owner/agents')->assertOk()
        ->assertSee('<a href="'.url(RESET_LIST).'"', false)->assertSee('パスワードを忘れた人に再設定リンクを出す（エンジニア・クライアント担当者も）');
});

// ---- the whole way

test('正常系の通し: 一覧で花子の分を出すと、リンクと期限が応答の画面に1回だけ出て、花子が決め直してログインできる。一覧には、出した人と日時、済んだ日時が出る', function () {
    $hanako = resetListHanako();
    $owner = resetListLogin(resetListOwner());
    $list = (string) $owner->get(RESET_LIST)->assertOk()->getContent();
    PageHeading::assertOne($list, 'パスワードの再設定');
    expect(resetListCard($list, 'hanako@example.com'))->toContain('再設定の記録はありません。')->toContain(UserRole::Engineer->label());

    [$issued, $log] = TraceLog::capture(fn (): TestResponse => $owner->post(resetListPath($hanako), ['version' => resetListVersion($list, $hanako)]));

    $link = resetListLink($issued);
    $token = ResetLink::token($link);
    PageHeading::assertOne((string) $issued->getContent(), '再設定リンクを出しました');
    $issued->assertSee('2027-02-01 11:00')->assertSee('山田 花子')->assertSee('この画面でしか見られません');
    foreach ([$owner->storedSession(), $log, resetListRows(), json_encode(session()->all())] as $kept) {
        expect($kept)->not->toContain($token);
    }
    expect($owner->storedSession())->toContain('_token');
    $owner->get(RESET_LIST)->assertOk()->assertDontSee('/reset-password/');
    // 応答の画面の URL を開き直しても、何も変わらない
    $owner->get(resetListPath($hanako))->assertRedirect(RESET_LIST);

    resetListAt('10:20:00');
    $client = new SessionClient('10.0.0.2');
    $path = (string) parse_url($link, PHP_URL_PATH);
    $client->get($path)->assertOk();
    $client->post($path, ['email' => 'hanako@example.com', 'password' => RESET_LIST_PASSWORD, 'password_confirmation' => RESET_LIST_PASSWORD])->assertRedirect('/login');
    resetListLogin($hanako, RESET_LIST_PASSWORD, '10.0.0.3')->get('/engineer')->assertOk();

    $card = resetListCard((string) $owner->get(RESET_LIST)->assertOk()->getContent(), 'hanako@example.com');
    expect($card)->toContain('2027-02-01 10:00（出した人: 大田 社長）')
        ->toContain('再設定が済んだ日時')->toContain('>2027-02-01 10:20</dd>')
        ->toContain('2027-02-01 10:20 送れました');
});

test('リンクを出した応答は、グループの指定が無くても、自分で no-store を持つ', function () {
    withoutMiddleware(SetCacheHeaders::class);
    $owner = resetListOwner();
    expect(resetListGet($owner)->headers->get('Cache-Control'))->not->toContain('no-store');

    $response = resetListPost($owner, resetListPath(resetListHanako()), ['version' => '']);

    resetListLink($response);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

// ---- the same request twice

test('同じ送信をもう一度送っても、前から開いていた別の一覧から送っても、2つ目のリンクは作られず、先のリンクで決め直せる。開き直した一覧からは出せる', function () {
    $hanako = resetListHanako();
    $owner = resetListLogin(resetListOwner());
    $another = resetListLogin(User::factory()->owner()->createOne(), ip: '10.0.0.4');
    $version = resetListVersion((string) $owner->get(RESET_LIST)->getContent(), $hanako);
    $stale = resetListVersion((string) $another->get(RESET_LIST)->getContent(), $hanako);
    expect([$version, $stale])->toBe(['', '']);
    $first = resetListLink($owner->post(resetListPath($hanako), ['version' => $version]));
    $rows = resetListRows();

    resetListAt('10:05:00');
    assertResetListRefused($owner->post(resetListPath($hanako), ['version' => $version]), $owner, PasswordResetLinkController::ALREADY_ISSUED);
    assertResetListRefused($another->post(resetListPath($hanako), ['version' => $stale]), $another, PasswordResetLinkController::ALREADY_ISSUED);
    expect(resetListRows())->toBe($rows)
        ->and(PasswordResetLinkController::ALREADY_ISSUED)->toContain('既に出しています')->toContain('もう一度出してください');

    // 1つ出した後の版でも同じ
    $next = resetListVersion((string) $owner->get(RESET_LIST)->getContent(), $hanako);
    $second = resetListLink($owner->post(resetListPath($hanako), ['version' => $next]));
    assertResetListRefused($owner->post(resetListPath($hanako), ['version' => $next]), $owner, PasswordResetLinkController::ALREADY_ISSUED);
    expect($second)->not->toBe($first)->and(PasswordResetEvent::query()->count())->toBe(2);
    // オーナーのクッキーが残っているので、本人は別の利用者としてつなぐ
    $input = ['email' => 'hanako@example.com', 'password' => RESET_LIST_PASSWORD, 'password_confirmation' => RESET_LIST_PASSWORD];
    $complete = fn (string $link): TestResponse => (new SessionClient('10.0.0.2'))->post((string) parse_url($link, PHP_URL_PATH), $input);
    $complete($first)->assertRedirect((string) parse_url($first, PHP_URL_PATH));
    resetListAt('11:05:00');
    $complete($second)->assertRedirect('/login');
});

test('同じ送信をもう一度送った後も、先に出したリンクで、元の期限まで決め直せる', function (string $time, bool $usable) {
    $hanako = resetListHanako();
    $owner = resetListOwner();
    $link = resetListLink(resetListPost($owner, resetListPath($hanako), ['version' => '']));
    resetListAt('10:30:00');
    resetListPost($owner, resetListPath($hanako), ['version' => ''])->assertRedirect(RESET_LIST);

    resetListAt($time);
    $response = resetListComplete($link);

    $usable ? $response->assertRedirect(route('login')) : $response->assertSessionHasErrors('link');
})->with([['11:00:00', true], ['11:00:01', false]]);

test('版の欄が無いか、正しい番号でない送信は断る。まだ出していない人の空の版だけを受ける', function (array $input, bool $issuedBefore) {
    $hanako = resetListHanako();
    $owner = resetListOwner();
    $issuedBefore && ResetLink::path('hanako@example.com');
    $rows = resetListRows();

    /** @var array<string, mixed> $input */
    resetListPost($owner, resetListPath($hanako), $input)->assertRedirect(RESET_LIST)
        ->assertSessionHasErrors([PasswordResetLinkController::ACTION_ERROR => PasswordResetLinkController::ALREADY_ISSUED]);

    expect(resetListRows())->toBe($rows);
})->with([
    '欄が無い' => [[], false],
    '欄が無い（出した後）' => [[], true],
    '空（出した後）' => [['version' => ''], true],
    '0' => [['version' => '0'], false],
    '負の数' => [['version' => '-1'], false],
    '文字' => [['version' => 'x'], false],
    '配列' => [['version' => ['1']], false],
]);

test('同時の2つの送信で通るのは片方だけ。初めて出すときも同じ。版は、本人の行をロックした後に確かめる', function (bool $issuedBefore) {
    $hanako = resetListHanako();
    $owner = resetListOwner();
    $issuedBefore && ResetLink::path('hanako@example.com');
    $version = PasswordResetEvent::lastIssuedId($hanako);
    $events = PasswordResetEvent::query()->count();
    $interrupted = false;
    $inner = null;
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    Event::listen(TransactionBeginning::class, function () use (&$interrupted, &$inner, &$sql, $hanako, $owner, $version): void {
        if (! $interrupted) {
            $interrupted = true;
            $inner = app(IssuePasswordResetLink::class)->forOwner($hanako, $owner, $version);
            $sql = [];
        }
    });

    $outer = app(IssuePasswordResetLink::class)->forOwner($hanako, $owner, $version);

    expect($version > 0)->toBe($issuedBefore)
        ->and($outer)->toBeNull()
        ->and($sql[0] ?? '')->toContain('from `users`')->toContain('for update')
        ->and($sql[1] ?? '')->toContain('password_reset_events')
        ->and(PasswordResetEvent::query()->count())->toBe($events + 1);
    resetListComplete($inner->url ?? '')->assertRedirect(route('login'));
})->with(['初めて' => false, '2回目' => true]);

// ---- production settings

test('本番の URL が https:// でないか localhost なら、ボタンの代わりに理由と直し方が出て、直接送っても何も作られない。前のリンクは使え、ほかの人への応答は変わらない', function (string $url, string $refusal, string $hint) {
    $hanako = resetListHanako();
    $owner = resetListOwner();
    $before = resetListLink(resetListPost($owner, resetListPath($hanako), ['version' => '']));
    $version = PasswordResetEvent::lastIssuedId($hanako);
    MailConfig::use('smtp', url: $url);
    $rows = resetListRows();

    $assertListed = function (string $html) use ($refusal, $hint): void {
        expect(substr_count($html, 'role="alert"'))->toBe(1)
            ->and($html)->toContain('role="alert" class="alert alert-error">'.$refusal.'</p>')->toContain($hint)
            ->and($html)->not->toContain(RESET_LIST_BUTTON);
        expect($html)->not->toContain('name="version"')->toContain('（出した人: 大田 社長）');
    };
    $assertListed((string) resetListGet($owner)->assertOk()->getContent());
    resetListPost($owner, resetListPath($hanako), ['version' => $version])->assertRedirect(RESET_LIST);
    $assertListed((string) get(RESET_LIST)->assertOk()->getContent());
    resetListPost($owner, resetListPath($owner), ['version' => ''])->assertForbidden();
    resetListPost($hanako, resetListPath($hanako), ['version' => $version])->assertForbidden();
    resetListPost(null, resetListPath($hanako), ['version' => $version])->assertRedirect(route('login'));

    expect(resetListRows())->toBe($rows);
    resetListComplete($before)->assertRedirect(route('login'));
})->with([
    'http://' => ['http://tulpa.example.com', LinkIssuance::REFUSAL, 'HTTPS で公開し、.env の APP_URL を https:// で始まる URL に直す'],
    'https://localhost' => ['https://localhost', LinkIssuance::LOCALHOST_REFUSAL, '実際に公開している URL に直してください'],
    'http://localhost' => ['http://localhost', LinkIssuance::LOCALHOST_REFUSAL, '実際に公開している URL に直してください'],
]);

test('本番以外では、http://localhost でも出せる', function () {
    config(['app.url' => 'http://localhost']);

    $link = resetListLink(resetListPost(resetListOwner(), resetListPath(resetListHanako()), ['version' => '']));

    expect($link)->toStartWith('http://localhost');
    resetListComplete($link)->assertRedirect(route('login'));
});

test('https:// の本番なら、メールを送れない設定でも出せる。リンクは APP_URL から作る。知らせは、送れる設定のときだけ届く', function (string $mailer, string $from, bool $noticed) {
    $hanako = resetListHanako();
    MailConfig::use($mailer, url: 'https://tulpa.example.com', from: $from);

    $link = resetListLink(resetListPost(resetListOwner(), 'http://evil.example'.resetListPath($hanako), ['version' => '']));
    expect($link)->toStartWith('https://tulpa.example.com/reset-password/');
    resetListComplete($link)->assertRedirect(route('login'));

    $noticed
        ? Mail::assertSent(PasswordChangedMail::class, fn (PasswordChangedMail $mail): bool => $mail->hasTo('hanako@example.com'))
        : Mail::assertNothingSent();
    expect(PasswordResetEvent::query()->where('type', Type::NoticeMailSent)->count())->toBe($noticed ? 1 : 0)
        ->and(resetListCard((string) resetListGet(User::query()->where('role', UserRole::Owner)->sole())->getContent(), 'hanako@example.com'))
        ->toContain($noticed ? '2027-02-01 10:00 送れました' : '送った記録がありません（メールを送れない設定だったか、途中で止まりました）');
})->with([
    '送れる' => ['smtp', 'noreply@tulpa.example.net', true],
    'メーラーが log' => ['log', 'noreply@tulpa.example.net', false],
    '送信元が見本' => ['smtp', 'hello@example.com', false],
]);

test('ハッシュの設定が合わなければ、ボタンの代わりに理由が出て、直接送っても何も作られない', function (array $config, string $name, string $message) {
    $hanako = resetListHanako();
    $owner = resetListOwner();
    $rows = resetListRows();
    /** @var array<string, string> $config */
    config($config);

    resetListGet($owner)->assertOk()->assertSee($name)->assertSee('role="alert" class="alert alert-error">'.$message.'</p>', false)->assertDontSee(RESET_LIST_BUTTON, false);
    resetListPost($owner, resetListPath($hanako), ['version' => ''])->assertRedirect(RESET_LIST);

    expect(resetListRows())->toBe($rows);
})->with([
    '方式が bcrypt でない' => [['hashing.driver' => 'argon2id'], 'HASH_DRIVER', 'ハッシュの方式が bcrypt でないので、リンクを出せません。Tulpa を導入した人が、.env の HASH_DRIVER を bcrypt に直すと、出せるようになります。'],
    '重さが数でない' => [['hashing.bcrypt.rounds' => 'x'], 'BCRYPT_ROUNDS', 'ハッシュの重さが数でないので、リンクを出せません。Tulpa を導入した人が、.env の BCRYPT_ROUNDS を数に直すと、出せるようになります。'],
]);

// ---- together with the mail

test('メールを送った30秒後でも、5通の後でも、オーナーの画面と端末から出せて、決め直せる。5通には数えない', function () {
    $hanako = resetListHanako();
    $owner = resetListOwner();
    MailConfig::use('smtp', url: 'https://tulpa.example.com');
    $ask = fn (): TestResponse => resetListPost(null, '/forgot-password', ['email' => 'hanako@example.com']);
    $requested = fn (): int => PasswordResetEvent::query()->where('type', Type::LinkRequested)->count();
    $ask();
    // メールで頼んだ分は、版に入らない（頼まれる前に開いた一覧からも出せる）
    resetListAt('10:00:30');
    resetListLink(resetListPost($owner, resetListPath($hanako), ['version' => '']));
    expect(ResetLink::path('hanako@example.com'))->toStartWith('/reset-password/');

    foreach (['10:02:00', '10:03:00', '10:04:00', '10:05:00'] as $time) {
        resetListAt($time);
        $ask();
    }
    expect($requested())->toBe(5);
    resetListAt('10:07:00');
    $ask();
    expect($requested())->toBe(5);

    ResetLink::path('hanako@example.com');
    $link = resetListLink(resetListPost($owner, resetListPath($hanako), ['version' => PasswordResetEvent::lastIssuedId($hanako)]));
    resetListComplete($link)->assertRedirect(route('login'));
});

test('オーナーが出したリンクは、1分間は、本人の名前で頼まれても無効にならず、過ぎればメールで出し直せる', function () {
    $hanako = resetListHanako();
    MailConfig::use('smtp', url: 'https://tulpa.example.com');
    $link = resetListLink(resetListPost(resetListOwner(), resetListPath($hanako), ['version' => '']));
    $tokens = DB::table('password_reset_tokens')->get()->toJson();

    resetListAt('10:00:59');
    resetListPost(null, '/forgot-password', ['email' => 'hanako@example.com']);
    expect(DB::table('password_reset_tokens')->get()->toJson())->toBe($tokens);
    Mail::assertNothingSent();

    resetListAt('10:01:00');
    resetListPost(null, '/forgot-password', ['email' => 'hanako@example.com']);
    Mail::assertSentCount(1);
    resetListComplete($link)->assertSessionHasErrors('link');
});

// ---- the list

/**
 * @param  list<array{Type, string}>  $events  種類と時刻
 */
function resetListEvents(User $user, array $events): void
{
    foreach ($events as [$type, $time]) {
        PasswordResetEvent::factory()->createOne(['user_id' => $user->id, 'type' => $type, 'occurred_at' => "2027-02-01 {$time}"]);
    }
}

test('本人の行に、頼んだ日時とメールの結果、知らせの結果が出る。前の回の結果は出さない', function (array $events, array $seen, array $unseen) {
    $hanako = resetListHanako();
    /** @var list<array{Type, string}> $events */
    resetListEvents($hanako, $events);
    resetListEvents(User::factory()->agent()->createOne(), [[Type::LinkIssued, '05:55:00']]);

    $card = resetListCard((string) resetListGet(resetListOwner())->assertOk()->getContent(), 'hanako@example.com');

    /** @var list<string> $seen */
    foreach ($seen as $text) {
        expect($card)->toContain($text);
    }
    expect($card)->not->toContain('05:55');
    /** @var list<string> $unseen */
    foreach ($unseen as $text) {
        expect($card)->not->toContain($text);
    }
})->with([
    '断られた' => [[[Type::LinkRequested, '09:00:00'], [Type::LinkMailRefused, '09:01:00']], ['>2027-02-01 09:00</dd>', '2027-02-01 09:01 送れませんでした（送信サーバーが断りました）'], ['済んだ', '代わりに']],
    '渡せなかった' => [[[Type::LinkRequested, '09:00:00'], [Type::LinkMailUndelivered, '09:01:00']], ['2027-02-01 09:01 送れませんでした（送信サーバーへ渡せませんでした）'], []],
    'ほかの理由' => [[[Type::LinkRequested, '09:00:00'], [Type::LinkMailError, '09:01:00']], ['2027-02-01 09:01 送れませんでした（メールを作れないなど、ほかの理由です）'], []],
    '次は送れた' => [[[Type::LinkRequested, '09:00:00'], [Type::LinkMailRefused, '09:01:00'], [Type::LinkRequested, '09:05:00'], [Type::LinkMailSent, '09:06:00']], ['>2027-02-01 09:05</dd>', '2027-02-01 09:06 送れました'], ['09:00', '09:01', '送れませんでした']],
    '次の結果がまだ無い' => [[[Type::LinkRequested, '09:00:00'], [Type::LinkMailSent, '09:01:00'], [Type::LinkRequested, '09:05:00']], ['送った記録がありません（送っている途中か、途中で止まりました）'], ['送れました', '09:01']],
    '失敗の後に代わりに出した' => [[[Type::LinkRequested, '09:00:00'], [Type::LinkMailRefused, '09:01:00'], [Type::LinkIssued, '09:10:00']], ['09:01 送れませんでした', '2027-02-01 09:10（サーバーの端末から）'], []],
    '知らせを送れた' => [[[Type::Completed, '09:20:00'], [Type::NoticeMailSent, '09:21:00']], ['>2027-02-01 09:20</dd>', '2027-02-01 09:21 送れました'], ['送った記録がありません', '本人が頼んだ']],
    '知らせを断られた' => [[[Type::Completed, '09:20:00'], [Type::NoticeMailRefused, '09:21:00']], ['2027-02-01 09:21 送れませんでした（送信サーバーが断りました）'], []],
    '知らせを渡せなかった' => [[[Type::Completed, '09:20:00'], [Type::NoticeMailUndelivered, '09:21:00']], ['2027-02-01 09:21 送れませんでした（送信サーバーへ渡せませんでした）'], []],
    '知らせのほかの理由' => [[[Type::Completed, '09:20:00'], [Type::NoticeMailError, '09:21:00']], ['2027-02-01 09:21 送れませんでした（メールを作れないなど、ほかの理由です）'], []],
    '前の回だけ知らせた' => [[[Type::Completed, '09:20:00'], [Type::NoticeMailSent, '09:21:00'], [Type::Completed, '09:30:00']], ['>2027-02-01 09:30</dd>', '送った記録がありません（メールを送れない設定だったか、途中で止まりました）'], ['送れました', '09:21']],
]);

test('オーナーの行には記録だけが出て、ボタンは無い。氏名の記号は文字として出る', function () {
    $owner = User::factory()->owner()->createOne(['name' => '<b>大田</b>', 'email' => 'owner@example.com'])->refresh();
    $hanako = User::factory()->engineer()->createOne(['name' => '<b>花子</b>', 'email' => 'hanako@example.com'])->refresh();
    resetListEvents($owner, [[Type::LinkIssued, '09:00:00'], [Type::Completed, '09:20:00']]);
    PasswordResetEvent::factory()->createOne(['user_id' => $hanako->id, 'issued_by_user_id' => $owner->id]);

    $html = (string) resetListGet($owner)->assertOk()->getContent();
    $card = resetListCard($html, 'owner@example.com');
    $issued = resetListPost($owner, resetListPath($hanako), ['version' => PasswordResetEvent::lastIssuedId($hanako)]);

    expect($card)->toContain('2027-02-01 09:00（サーバーの端末から）')->toContain('>2027-02-01 09:20</dd>')
        ->and($card)->not->toContain('<form');
    expect(resetListCard($html, 'hanako@example.com'))->toContain('出した人: &lt;b&gt;大田&lt;/b&gt;')->toContain('>&lt;b&gt;花子&lt;/b&gt;</dd>')->toContain(RESET_LIST_BUTTON)
        ->and(substr_count($html, '<b>'))->toBe(0);
    $issued->assertOk()->assertSee('<b>花子</b>')->assertDontSee('<b>花子</b>', false);
});

test('無効の人も並び、（無効）は User の判定と同じ人に付く。リンクも出せる', function () {
    $contact = fn (string $email, ?bool $active): User => tap(User::factory()->clientContact()->createOne(['email' => $email]), function (User $user) use ($active): void {
        $active === null || ClientContact::factory()->for($user)->createOne(['is_active' => $active]);
    })->refresh();
    $people = [
        [$contact('inactive-contact@example.com', false), true],
        [$contact('active-contact@example.com', true), false],
        [$contact('no-row-contact@example.com', null), false],
        [User::factory()->agent()->createOne(['email' => 'inactive-agent@example.com', 'is_active' => false])->refresh(), true],
        [User::factory()->agent()->createOne(['email' => 'active-agent@example.com'])->refresh(), false],
        [resetListHanako(), false],
    ];
    $owner = resetListOwner();
    $html = (string) resetListGet($owner)->assertOk()->getContent();

    foreach ($people as [$user, $deactivated]) {
        expect($user->isDeactivated())->toBe($deactivated)
            ->and(PasswordResetDisplay::name($user->load('clientContact')))->toBe($user->name.($deactivated ? '（無効）' : ''))
            ->and(resetListCard($html, $user->email))->toContain('>'.e($user->name).($deactivated ? '（無効）' : '').'</dd>')->toContain(RESET_LIST_BUTTON);
        resetListLink(resetListPost($owner, resetListPath($user), ['version' => '']));
    }
});

test('一覧と送信は users を全列で読まない。一覧の問い合わせの数は、人数と記録の数で変わらない', function () {
    $owner = resetListOwner();
    $add = function (): void {
        ClientContact::factory()->for(User::factory()->clientContact())->createOne();
        foreach ([User::factory()->agent()->createOne(), User::factory()->engineer()->createOne()] as $user) {
            PasswordResetEvent::factory()->count(3)->create(['user_id' => $user->id, 'issued_by_user_id' => User::factory()->owner()->createOne()->id]);
        }
    };
    $count = function () use ($owner): int {
        actingAs($owner);
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        NarrowSelect::assertNarrow(fn (): TestResponse => get(RESET_LIST)->assertOk(), ['users', 'client_contacts']);

        return $queries;
    };
    $add();
    $few = $count();
    foreach (range(1, 5) as $ignored) {
        $add();
    }

    expect($count())->toBe($few);
    $hanako = resetListHanako();
    actingAs($owner);
    NarrowSelect::assertNarrow(fn (): TestResponse => post(resetListPath($hanako), ['version' => ''])->assertOk(), ['users']);
});
