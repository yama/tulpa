<?php

use App\Actions\ChangeAgentActivation;
use App\Actions\IssuePasswordResetLink;
use App\Actions\PasswordResetRules;
use App\Actions\SendPasswordChangedNotice;
use App\Actions\SendPasswordResetMail;
use App\Mail\PasswordChangedMail;
use App\Mail\PasswordResetLinkMail;
use App\Models\ClientContact;
use App\Models\PasswordResetEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeSmtpServer;
use Tests\Support\MailConfig;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;
use Tests\Support\ResetLink;
use Tests\Support\TraceLog;

use function Pest\Laravel\assertAuthenticatedAs;
use function Pest\Laravel\assertGuest;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withSession;

// ログイン画面から頼むと、再設定リンクがメールで届く（ExecPlan 026 U3。access-control-and-roles.md「6.9」、open-questions.md「2.12」「2.15」「7.26」）。
// メールは Mail::fake() か、127.0.0.1 の偽の送信先だけへ渡す。リンクから決め直すところの細かい場合分けは PasswordResetTest

uses(RefreshDatabase::class);

const FORGOT_NEW_PASSWORD = 'himitsu-no-aikotoba';

const FORGOT_REQUESTED = 'そのメールアドレスが登録されていれば、パスワードを決め直すリンクをメールで送りました。';

const FORGOT_CONTACT = '普段やり取りしている担当者か、会社の管理者へ連絡してください。';

beforeEach(function () {
    forgotAt('10:00:00');
    // 本番の送れる設定。Mail::fake() の間は、どこへも接続しない
    MailConfig::use('smtp', url: 'https://tulpa.example.com');
    Mail::fake();
});

/**
 * Mail::fake() をやめ、実際のメーラーで送る（送信先は、この後に決める 127.0.0.1 の偽の送信先だけ）
 */
function useRealMailer(): void
{
    app()->forgetInstance('mail.manager');
    Mail::clearResolvedInstance('mail.manager');
}

function forgotAt(string $time): void
{
    travelTo(CarbonImmutable::parse("2027-02-01 {$time}", 'Asia/Tokyo'));
}

function forgotHanako(): User
{
    return User::factory()->engineer()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com'])->refresh();
}

/**
 * 本番の設定で送る（本番では、テストでも CSRF の値が要る）
 *
 * @param  array<string, mixed>  $input
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function forgotPost(string $path, array $input, array $headers = []): TestResponse
{
    withSession(['_token' => 'forgot-csrf']);

    return post($path, ['_token' => 'forgot-csrf', ...$input], $headers);
}

/**
 * @return TestResponse<Response>
 */
function askReset(string $email = 'hanako@example.com'): TestResponse
{
    return forgotPost('/forgot-password', ['email' => $email])->assertRedirect(route('password.request'))->assertSessionHasNoErrors();
}

/**
 * 送られたメールの、宛先・件名・本文（送った順）
 *
 * @param  class-string<Mailable>  $class
 * @return list<array{string, string, string}>
 */
function sentMails(string $class): array
{
    $mails = [];
    foreach (Mail::sent($class) as $mail) {
        if (! $mail instanceof PasswordResetLinkMail && ! $mail instanceof PasswordChangedMail) {
            throw new LogicException('知らないメール');
        }
        $to = array_map(fn (mixed $recipient): string => is_array($recipient) && is_string($recipient['address'] ?? null) ? $recipient['address'] : '', $mail->to);
        $mails[] = [implode(',', $to), (string) $mail->envelope()->subject, $mail->render()];
    }

    return $mails;
}

/**
 * 送られた再設定リンクのメールの、宛先とリンク（送った順）
 *
 * @return list<array{string, string}>
 */
function sentResetLinks(): array
{
    return array_map(function (array $mail): array {
        preg_match('~https?://\S+~', $mail[2], $url);

        return [$mail[0], $url[0] ?? ''];
    }, sentMails(PasswordResetLinkMail::class));
}

function lastResetPath(): string
{
    $links = sentResetLinks();

    return (string) parse_url($links[count($links) - 1][1] ?? '', PHP_URL_PATH);
}

/**
 * @return TestResponse<Response>
 */
function completeReset(string $path): TestResponse
{
    return forgotPost($path, ['email' => 'hanako@example.com', 'password' => FORGOT_NEW_PASSWORD, 'password_confirmation' => FORGOT_NEW_PASSWORD]);
}

/**
 * @return list<string>
 */
function resetEventTypes(): array
{
    return array_values(PasswordResetEvent::query()->orderBy('id')->get()->map(fn (PasswordResetEvent $event): string => $event->type->value)->all());
}

test('正常系の通し: ログイン画面から頼むと、日本語のメールが1通届き、そのリンクで決め直してログインできる。終わると、変わったことの知らせが1通届く', function () {
    $hanako = forgotHanako();
    $owner = User::factory()->owner()->createOne(['name' => '大田 社長', 'email' => 'owner@example.com']);
    get('/login')->assertOk()->assertSee('パスワードを忘れた')->assertSee('href="'.route('password.request').'"', false);
    PageHeading::assertOne((string) get('/forgot-password')->assertOk()->getContent(), 'パスワードを忘れたとき');

    askReset();
    $html = (string) get('/forgot-password')->assertOk()->getContent();
    PageHeading::assertOne($html, 'リンクの送信を受け付けました');
    expect($html)->toContain(FORGOT_REQUESTED)->toContain('届かないとき')->toContain('迷惑メール')->toContain(FORGOT_CONTACT);

    Mail::assertSentCount(1);
    [$to, $subject, $text] = sentMails(PasswordResetLinkMail::class)[0];
    expect($to)->toBe('hanako@example.com')
        ->and($subject)->toBe('パスワードの再設定')
        ->and($text)->toMatch('~^https://tulpa\.example\.com/reset-password/[0-9a-f]{64}$~m')
        ->and($text)->toContain('2027-02-01 11:00 まで（60分間）')->toContain('心当たりが無ければ')
        ->and($text)->not->toContain('&');

    $path = lastResetPath();
    get($path)->assertOk();
    completeReset($path)->assertRedirect(route('login'));
    forgotPost('/login', ['email' => 'hanako@example.com', 'password' => FORGOT_NEW_PASSWORD])->assertRedirect(route('home'));

    Mail::assertSentCount(2);
    [$to, $subject, $text] = sentMails(PasswordChangedMail::class)[0];
    expect($to)->toBe('hanako@example.com')
        ->and($subject)->toBe('パスワードが変わりました')
        ->and($text)->toContain('パスワードが変わりました（2027-02-01 10:00）')->toContain('普段やり取りしている担当者か、会社の管理者へ伝えてください')
        ->and($text)->not->toContain('://');
    foreach (['tulpa.example.com', 'reset-password', $owner->name, $owner->email, '@', FORGOT_NEW_PASSWORD] as $forbidden) {
        expect($text)->not->toContain($forbidden);
    }
    expect(resetEventTypes())->toBe(['link_requested', 'link_mail_sent', 'completed', 'notice_mail_sent'])
        ->and(PasswordResetEvent::query()->where('user_id', $hanako->id)->whereNull('issued_by_user_id')->count())->toBe(4);
});

test('登録のある・無い・大文字の綴り・1分以内の2回目・上限を超えた・送信の失敗・ハッシュの設定の誤りの、どれでも応答は同じ。応答を作り終えるまで、登録も調べず、送りもしない', function () {
    forgotHanako();
    $queries = [];
    $early = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    Event::listen(RequestHandled::class, function () use (&$queries, &$early): void {
        $early[] = [preg_grep('/users|password_reset/', $queries), Mail::sent(PasswordResetLinkMail::class)->count()];
    });
    $shape = function (string $email) use (&$queries, &$early): array {
        $before = Mail::sent(PasswordResetLinkMail::class)->count();
        [$queries, $early] = [[], []];
        $response = askReset($email);
        expect($early)->toBe([[[], $before]]);
        $screen = get('/forgot-password');
        $names = array_keys($response->headers->all());
        sort($names);

        return [
            $response->getStatusCode(), $response->getContent(), $names, $response->headers->get('Cache-Control'),
            $screen->getStatusCode(), preg_replace('/data-csrf="[^"]*"/', '', (string) $screen->getContent()),
        ];
    };
    // Livewire の読み込みのタグは、同じプロセスの最初の画面にだけ出る
    get('/forgot-password');

    $registered = $shape('hanako@example.com');
    expect($registered[5])->toContain(FORGOT_REQUESTED);
    Mail::assertSentCount(1);
    expect($shape('hanako@example.com'))->toBe($registered)
        ->and($shape('nobody@example.com'))->toBe($registered);
    Mail::assertSentCount(1);
    foreach (['10:01:00', '10:02:00', '10:03:00', '10:04:00'] as $time) {
        forgotAt($time);
        expect($shape('HANAKO@example.com'))->toBe($registered);
    }
    Mail::assertSentCount(5);
    forgotAt('10:05:00');
    expect($shape('hanako@example.com'))->toBe($registered);
    Mail::assertSentCount(5);

    forgotAt('12:00:00');
    config(['hashing.driver' => 'argon2id']);
    Hash::forgetDrivers();
    expect($shape('hanako@example.com'))->toBe($registered)
        ->and($shape('nobody@example.com'))->toBe($registered);
    Mail::assertSentCount(5);
});

test('応答の後に、登録のある人だけを調べている（上の確かめが空振りしていない）。users は要る列だけを読む', function () {
    forgotHanako();

    NarrowSelect::assertNarrow(fn () => askReset(), ['users']);

    expect(sentResetLinks())->toHaveCount(1);
});

test('登録の無いメールアドレスでは、何も送らず、記録もログも残らない', function () {
    forgotHanako();

    [, $log] = TraceLog::capture(fn () => askReset('nobody@example.com'));

    Mail::assertNothingSent();
    expect(resetEventTypes())->toBe([])
        ->and(DB::table('password_reset_tokens')->count())->toBe(0)
        ->and(trim($log))->toBe('');
});

test('メールアドレスの形が正しくなければ、理由を日本語で出し、入力を残して、何も送らない', function (string $email, string $message) {
    forgotHanako();

    forgotPost('/forgot-password', ['email' => $email])->assertRedirect(route('password.request'));

    $html = (string) get('/forgot-password')->assertOk()->assertDontSee(FORGOT_REQUESTED)->getContent();
    expect($html)->toMatch('/<p id="error-email" role="alert"[^>]*>[^<]*'.preg_quote($message, '/').'/')
        ->and($html)->toContain('value="'.$email.'"');
    Mail::assertNothingSent();
    expect(resetEventTypes())->toBe([]);
})->with([
    '空' => ['', 'メールアドレスを入力してください。'],
    '全角を含む' => ['ｈanako@example.com', 'メールアドレス'],
    '256文字' => [str_repeat('a', 244).'@example.com', '255'],
]);

test('10:00:59 には送らず、10:01:00 には2通目が届いて、1通目のリンクは使えない', function () {
    forgotHanako();
    askReset();
    $first = lastResetPath();
    forgotAt('10:00:59');
    askReset();
    expect(sentResetLinks())->toHaveCount(1);

    forgotAt('10:01:00');
    askReset();

    expect(sentResetLinks())->toHaveCount(2)
        ->and(lastResetPath())->not->toBe($first);
    completeReset($first)->assertSessionHasErrors('link');
    completeReset(lastResetPath())->assertRedirect(route('login'));
});

test('1時間に5通まで送る。10:05 には送らず、5通目のリンクは使えるまま。11:00:01 にはまた届く', function () {
    forgotHanako();
    foreach (['10:00:00', '10:01:00', '10:02:00', '10:03:00', '10:04:00'] as $index => $time) {
        forgotAt($time);
        askReset($index % 2 === 0 ? 'hanako@example.com' : 'HANAKO@EXAMPLE.COM');
    }
    $fifth = lastResetPath();
    foreach (['10:05:00', '11:00:00'] as $time) {
        forgotAt($time);
        askReset();
    }
    // 宛先は、頼んだ綴りでなく、登録されている綴り
    expect(array_column(sentResetLinks(), 0))->toBe(array_fill(0, 5, 'hanako@example.com'));
    get($fifth)->assertOk();
    expect(PasswordResetRules::usableHash(User::query()->sole()))->not->toBeNull();

    forgotAt('11:00:01');
    askReset();

    expect(sentResetLinks())->toHaveCount(6);
});

test('上限に達しても、5通目のリンクで決め直せる', function () {
    forgotHanako();
    foreach (['10:00:00', '10:01:00', '10:02:00', '10:03:00', '10:04:00', '10:05:00'] as $time) {
        forgotAt($time);
        askReset();
    }

    completeReset(lastResetPath())->assertRedirect(route('login'));
    expect(sentResetLinks())->toHaveCount(5);
});

test('端末で出したリンクは、出してから1分間は、頼まれても無効にならない。5通には数えない', function () {
    forgotHanako();
    $issued = ResetLink::path('hanako@example.com');
    forgotAt('10:00:59');
    askReset();
    expect(sentResetLinks())->toBe([]);
    completeReset($issued)->assertRedirect(route('login'));

    foreach (['10:02:00', '10:03:00', '10:04:00', '10:05:00', '10:06:00'] as $time) {
        forgotAt($time);
        askReset();
    }
    expect(sentResetLinks())->toHaveCount(5);
    // メールの間隔と上限は、端末のリンクを止めない
    expect(ResetLink::path('hanako@example.com'))->toStartWith('/reset-password/');
});

test('同じ IP から別々の40人が頼むと、40人全員に届く', function () {
    $emails = array_map(fn (int $number): string => "user{$number}@example.com", range(1, 40));
    foreach ($emails as $email) {
        User::factory()->engineerRoleOnly()->createOne(['email' => $email]);
    }

    foreach ($emails as $email) {
        askReset($email);
    }

    expect(array_column(sentResetLinks(), 0))->toBe($emails);
});

test('同じ人の2つの要求が同時に進んでも、送るのは1通。数えるのは、本人の行をロックした後', function () {
    forgotHanako();
    $interrupted = false;
    $inner = null;
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    Event::listen(TransactionBeginning::class, function () use (&$interrupted, &$inner, &$sql): void {
        if (! $interrupted) {
            $interrupted = true;
            $inner = app(IssuePasswordResetLink::class)->forMail('hanako@example.com');
            $sql = [];
        }
    });

    $outer = app(IssuePasswordResetLink::class)->forMail('hanako@example.com');

    expect($inner)->not->toBeNull()
        ->and($outer)->toBeNull()
        ->and($sql[0] ?? '')->toContain('from `users`')->toContain('for update')
        ->and($sql[1] ?? '')->toContain('password_reset_events');
});

test('要求の Host と X-Forwarded-Host を変えても、メールのリンクは APP_URL から作られる。本番以外でも同じ', function (string $environment) {
    forgotHanako();
    MailConfig::use($environment === 'production' ? 'smtp' : 'array', environment: $environment, url: 'https://tulpa.example.com');

    forgotPost('http://evil.example/forgot-password', ['email' => 'hanako@example.com'], ['Host' => 'evil.example', 'X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'http']);

    expect(sentResetLinks())->toHaveCount(1)
        ->and(sentResetLinks()[0][1])->toStartWith('https://tulpa.example.com/reset-password/')
        ->and(sentMails(PasswordResetLinkMail::class)[0][2])->not->toContain('evil');
})->with(['production', 'testing']);

test('送信に失敗しても応答は同じで、種類が記録に残る。ログは記録の番号・種類・応答コードだけ。1分後に頼み直せる', function (string $mode, string $type, string $code) {
    $hanako = forgotHanako();
    useRealMailer();
    $server = $mode === 'closed' ? null : FakeSmtpServer::start($mode === 'auth' ? 'auth' : 'reject');
    $port = $server === null ? FakeSmtpServer::closedPort() : $server->port;
    $mailers = $mode === 'broken' ? ['smtp' => ['transport' => 'nashi']] : [];
    MailConfig::use('smtp', $mailers, url: 'https://tulpa.example.com', port: $port);

    [, $log] = TraceLog::capture(fn () => askReset());

    get('/forgot-password')->assertSee(FORGOT_REQUESTED);
    expect(resetEventTypes())->toBe(['link_requested', $type]);
    $event = PasswordResetEvent::query()->orderByDesc('id')->firstOrFail();
    expect($event->user_id)->toBe($hanako->id)
        ->and($log)->toContain('パスワードの再設定のメールを送れなかった')
        ->and($log)->toContain('{"password_reset_event_id":'.$event->id.',"type":"'.$type.'","code":'.$code.'}')
        ->and(substr_count(trim($log), "\n"))->toBe(0);
    foreach (['hanako', '花子', 'reset-password', 'himitsu', 'unknown', 'denied', '127.0.0.1'] as $secret) {
        expect(strtolower($log))->not->toContain($secret);
    }

    forgotAt('10:01:00');
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: ($working = FakeSmtpServer::start())->port);
    askReset();
    expect(resetEventTypes())->toBe(['link_requested', $type, 'link_requested', 'link_mail_sent'])
        ->and(quoted_printable_decode($working->received()))->toContain('https://tulpa.example.com/reset-password/');
})->with([
    '宛先を断られた' => ['reject', 'link_mail_refused', '550'],
    '認証を断られた' => ['auth', 'link_mail_refused', '535'],
    'つながらない' => ['closed', 'link_mail_undelivered', 'null'],
    '送る仕組みを作れない' => ['broken', 'link_mail_error', 'null'],
]);

test('キューの設定によらず、溜めずにその場で送る（ワーカーの無い環境で届かなくなることも、リンクが DB のキューに残ることも無い）', function () {
    forgotHanako();
    useRealMailer();
    $server = FakeSmtpServer::start();
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: $server->port);
    config(['queue.default' => 'database']);
    Queue::fake();

    askReset();
    preg_match('~/reset-password/[0-9a-f]{64}~', quoted_printable_decode($server->received()), $path);
    completeReset($path[0] ?? '')->assertRedirect(route('login'));

    Queue::assertNothingPushed();
    expect(substr_count($server->received(), 'RCPT TO:<hanako@example.com>'))->toBe(2)
        ->and((new PasswordChangedMail(CarbonImmutable::now()))->connection)->toBe('sync')
        ->and((new PasswordResetLinkMail('https://tulpa.example.com/x', CarbonImmutable::now()))->connection)->toBe('sync');
});

test('応答の後の処理のどこで失敗しても、応答は同じで、ログにメールアドレスとリンクが無い', function (string $sql) {
    forgotHanako();
    DB::beforeExecuting(function (string $query, array $bindings) use ($sql): void {
        str_starts_with($query, $sql) && throw new RuntimeException($query.json_encode($bindings));
    });

    [, $log] = TraceLog::capture(function (): void {
        askReset();
        // 応答の後の仕組みに頼らず、操作そのものが例外を外へ投げない
        app(SendPasswordResetMail::class)->handle('hanako@example.com');
    });

    get('/forgot-password')->assertSee(FORGOT_REQUESTED);
    expect($log)->toContain('パスワードの再設定の処理に失敗した')
        ->and(strtolower($log))->not->toContain('hanako')
        ->and($log)->not->toContain('reset-password/')
        ->and($log)->not->toMatch('/[0-9a-f]{12}/');
})->with(['select `id` from `users`', 'insert into `password_reset_tokens`', 'insert into `password_reset_events`']);

test('済んだことの知らせが送れなくても、決め直しは成功のままで、失敗が記録に残る', function () {
    $hanako = forgotHanako();
    $path = ResetLink::path('hanako@example.com');
    useRealMailer();
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: FakeSmtpServer::closedPort());

    [$response, $log] = TraceLog::capture(fn (): TestResponse => completeReset($path));

    $response->assertRedirect(route('login'));
    expect(Hash::check(FORGOT_NEW_PASSWORD, $hanako->refresh()->password))->toBeTrue()
        ->and(resetEventTypes())->toBe(['link_issued', 'completed', 'notice_mail_undelivered'])
        ->and($log)->toContain('"type":"notice_mail_undelivered"')
        ->and(strtolower($log))->not->toContain('hanako');
});

test('知らせの成否の記録を書けなくても、決め直しは成功のままで、例外は外へ出ず、ログに値が無い', function (bool $delivered, string $type) {
    $hanako = forgotHanako();
    $path = ResetLink::path('hanako@example.com');
    if (! $delivered) {
        useRealMailer();
        MailConfig::use('smtp', url: 'https://tulpa.example.com', port: FakeSmtpServer::closedPort());
    }
    $broken = 0;
    DB::beforeExecuting(function (string $query, array $bindings) use ($type, &$broken): void {
        if (in_array($type, $bindings, true)) {
            $broken++;
            throw new RuntimeException($query.json_encode($bindings).'山田 花子 hanako@example.com');
        }
    });

    [$response, $log] = TraceLog::capture(function () use ($path, $hanako): TestResponse {
        $response = completeReset($path);
        // 応答の後の仕組みに頼らず、操作そのものが例外を外へ投げない
        app(SendPasswordChangedNotice::class)->handle($hanako, CarbonImmutable::now());

        return $response;
    });

    $response->assertRedirect(route('login'));
    expect($broken)->toBe(2)
        ->and(Hash::check(FORGOT_NEW_PASSWORD, $hanako->refresh()->password))->toBeTrue()
        ->and(resetEventTypes())->toBe(['link_issued', 'completed'])
        ->and(substr_count($log, 'パスワードの再設定の処理に失敗した（段: 送信の結果を記録する'))->toBeGreaterThanOrEqual(2)
        ->and(strtolower($log))->not->toContain('hanako')
        ->and($log)->not->toContain('花子')
        ->and($log)->not->toContain('reset-password/');
})->with([
    '送れた' => [true, 'notice_mail_sent'],
    '送れなかった' => [false, 'notice_mail_undelivered'],
]);

test('知らせのメールは、決め直しが確定し、応答を作り終えた後に送る。決め直せなければ送らない', function () {
    forgotHanako();
    $path = ResetLink::path('hanako@example.com');
    $early = [];
    Event::listen(RequestHandled::class, function () use (&$early): void {
        $early[] = [Mail::sent(PasswordChangedMail::class)->count(), resetEventTypes()];
    });

    completeReset('/reset-password/'.str_repeat('0', 64))->assertSessionHasErrors('link');
    Mail::assertNothingSent();
    completeReset($path)->assertRedirect(route('login'));

    expect($early)->toBe([[0, ['link_issued']], [0, ['link_issued', 'completed']]]);
    Mail::assertSent(PasswordChangedMail::class, 1);
});

test('送れない設定では、入力欄の代わりに連絡の案内が出て、直接送っても同じ画面になり、何も作られない。端末のリンクは使え、知らせは送らない', function (string $mailer, string $url, string $from) {
    forgotHanako();
    MailConfig::use($mailer, url: $url, from: $from);
    // Livewire の読み込みのタグは、同じプロセスの最初の画面にだけ出る
    get('/login');

    $html = (string) get('/forgot-password')->assertOk()->getContent();
    $strip = fn (string $html): string => (string) preg_replace('/data-csrf="[^"]*"/', '', $html);
    expect($html)->toContain(FORGOT_CONTACT)
        ->and($html)->not->toContain('<form')
        ->and($html)->not->toContain('<input');
    foreach (['@', 'メール', 'MAIL', '.env', 'HTTPS', 'サーバー', '設定', '花子'] as $forbidden) {
        expect(strip_tags((string) preg_replace('~<head>.*</head>|<script.*?</script>~s', '', $html)))->not->toContain($forbidden);
    }
    foreach (['hanako@example.com', 'nobody@example.com', 'x'] as $email) {
        forgotPost('/forgot-password', ['email' => $email])->assertRedirect(route('password.request'));
        expect($strip((string) get('/forgot-password')->assertOk()->getContent()))->toBe($strip($html));
    }
    app(SendPasswordResetMail::class)->handle('hanako@example.com');
    expect(resetEventTypes())->toBe([])
        ->and(DB::table('password_reset_tokens')->count())->toBe(0);

    completeReset(ResetLink::path('hanako@example.com'))->assertRedirect(route('login'));
    expect(resetEventTypes())->toBe(['link_issued', 'completed']);
    Mail::assertNothingSent();
})->with([
    'log' => ['log', 'https://tulpa.example.com', 'noreply@tulpa.example.net'],
    'http:// の本番' => ['smtp', 'http://tulpa.example.com', 'noreply@tulpa.example.net'],
    '送信元が見本' => ['smtp', 'https://tulpa.example.com', 'hello@example.com'],
]);

test('無効のクライアント担当者にも、同じように送る', function () {
    $contact = User::factory()->clientContact()->createOne(['email' => 'hanako@example.com']);
    ClientContact::factory()->for($contact)->createOne(['is_active' => false]);

    askReset();

    expect(array_column(sentResetLinks(), 0))->toBe(['hanako@example.com']);
});

test('無効のエージェントにも、再設定のメールと知らせが届く。決め直してもログインできず、有効に戻すと新しいパスワードで入れる', function () {
    $agent = User::factory()->agent()->createOne(['email' => 'hanako@example.com'])->refresh();
    app(ChangeAgentActivation::class)->handle($agent, isActive: false);
    $login = fn (string $password): TestResponse => forgotPost('/login', ['email' => 'hanako@example.com', 'password' => $password]);

    askReset();
    completeReset(lastResetPath())->assertRedirect(route('login'));

    expect(sentResetLinks())->toHaveCount(1)
        ->and(array_column(sentMails(PasswordChangedMail::class), 0))->toBe(['hanako@example.com'])
        ->and(resetEventTypes())->toBe(['link_requested', 'link_mail_sent', 'completed', 'notice_mail_sent']);
    $login(FORGOT_NEW_PASSWORD)->assertSessionHasErrors();
    assertGuest();

    app(ChangeAgentActivation::class)->handle($agent, isActive: true);
    $login('password')->assertSessionHasErrors();
    assertGuest();
    $login(FORGOT_NEW_PASSWORD)->assertRedirect(route('home'));
    assertAuthenticatedAs($agent);
});

test('ハッシュの設定が合わなければ、端末は理由を出して終了コード 1、画面は同じ応答でログにだけ理由を残す。登録の有無によらず、前のリンクは消えない', function (array $config, string $message) {
    $hanako = forgotHanako();
    ResetLink::path('hanako@example.com');
    $before = DB::table('password_reset_tokens')->get()->toJson();
    /** @var array<string, string> $config */
    config($config);
    Hash::forgetDrivers();
    forgotAt('10:05:00');

    foreach (['hanako@example.com', 'nobody@example.com'] as $email) {
        expect(Artisan::call(ResetLink::COMMAND, ['email' => $email]))->toBe(1)
            ->and(Artisan::output())->toContain($message);
        // トレースには、テストの関数へ渡した文字列も残る。配列で渡し、アプリの分だけを見る
        [, $log] = TraceLog::capture(fn () => forgotPost('/forgot-password', ['email' => $email])->assertRedirect(route('password.request')));
        expect($log)->toContain($message)
            ->and(strtolower($log))->not->toContain('hanako')
            ->and(strtolower($log))->not->toContain('nobody');
    }

    Mail::assertNothingSent();
    expect(resetEventTypes())->toBe(['link_issued'])
        ->and(DB::table('password_reset_tokens')->get()->toJson())->toBe($before)
        ->and(PasswordResetRules::usableHash($hanako))->not->toBeNull();
})->with([
    'bcrypt でない' => [['hashing.driver' => 'argon2id'], '.env の HASH_DRIVER を bcrypt にする'],
    '重さが数でない' => [['hashing.bcrypt.rounds' => 'abc'], '.env の BCRYPT_ROUNDS を数にする'],
]);
