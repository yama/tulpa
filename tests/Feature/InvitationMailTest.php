<?php

use App\Actions\CancelInvitation;
use App\Actions\DeactivateClientContact;
use App\Actions\InviteAgent;
use App\Actions\InviteClientContact;
use App\Actions\InviteEngineer;
use App\Actions\RegisterInvitedAgent;
use App\Actions\RegisterInvitedClientContact;
use App\Actions\RegisterInvitedEngineer;
use App\Actions\ReissueInvitation;
use App\Enums\InvitationMailOutcome;
use App\Enums\InvitationMailReason;
use App\Enums\InvitationMailResult;
use App\Enums\MailFailureKind;
use App\Enums\UserRole;
use App\Exceptions\InvitationGoneException;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\OutboundMailBlockedException;
use App\Http\Controllers\Agent\EngineerInvitationController;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use App\Services\LinkIssuance;
use App\Services\MailSettings;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\HeaderInterface;
use Tests\Support\FakeSmtpServer;
use Tests\Support\InviteForm;
use Tests\Support\MailConfig;
use Tests\Support\SessionClient;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withHeaders;
use function Pest\Laravel\withSession;

// 招待を作るか再発行すると、登録リンクのメールが本人に届き、送れたかがリンクと同じ画面で分かる（ExecPlan 035 U1〜U3。access-control-and-roles.md「6.17」、open-questions.md「2.22」）。
// メールは、メモリに溜める array のメーラーか、127.0.0.1 の偽の送信先だけへ渡す。確定と送信の順番は InvitationMailCommitTest、ボタンの動きは tests/Browser/InvitationMailTest

uses(RefreshDatabase::class);

const INVITATION_MAIL_URL = 'https://tulpa.example.com';

const INVITATION_MAIL_CREATE = '/agent/engineers/invitations/create';

const INVITATION_MAIL_CSRF = 'invitation-mail-csrf';

const INVITATION_MAIL_SENT = '登録リンクのメールを、本人へ送りました。';

const INVITATION_MAIL_FAILED = '登録リンクのメールを送れませんでした。';

const INVITATION_MAIL_SKIPPED = '登録リンクのメールは送っていません。';

const INVITATION_MAIL_NOTICE = '登録リンクのメールが送られます。';

const INVITATION_MAIL_NO_NOTICE = '今の設定では、本人へのメールは送られません。';

const INVITATION_MAIL_KINDS = ['engineer', 'lead', 'contact', 'existing-contact', 'agent'];

/** どの招待でも同じ、メールの文（リンクだけが変わる） */
const INVITATION_MAIL_TEXT = <<<'TEXT'
    見本エージェント への登録に招待されました。

    次のリンクを開くと、登録の画面が出ます。

    {リンク}

    ・リンクを使えるのは 2027-01-12 10:00 までで、登録に1回だけです。
    ・リンクを開いた人は、あなたの代わりに登録できます。ほかの人に渡さないでください。
    ・新しいリンクが届いたら、このリンクは使えません。新しいほうを開いてください。

    心当たりが無ければ、何もしなくて構いません。
    TEXT;

const INVITATION_MAIL_REISSUE_NOTICE = '再発行すると、本人のメールアドレスへ、新しい登録リンクのメールが送られます。';

const INVITATION_MAIL_REISSUE_NO_NOTICE = '今の設定では、再発行しても、本人へのメールは送られません。';

dataset('招待中の種類', [
    'エンジニア' => ['engineer', '山田 花子', 'hanako@example.com'],
    '担当者' => ['contact', '鈴木 一郎', 'ichiro@example.com'],
    'エージェント' => ['agent', '高橋 三郎', 'saburo@example.com'],
]);

dataset('招待の種類', [
    'エンジニア' => ['engineer', '山田 花子', 'hanako@example.com'],
    '見込みエンジニア' => ['lead', '山田 花子', 'hanako@example.com'],
    '新しい担当者' => ['contact', '鈴木 一郎', 'ichiro@example.com'],
    '既にいる担当者' => ['existing-contact', '鈴木 一郎', 'ichiro@example.com'],
    'エージェント' => ['agent', '高橋 三郎', 'saburo@example.com'],
]);

beforeEach(function () {
    invitationMailAt('10:00:00');
    config(['app.name' => '見本エージェント']);
    MailConfig::use('array', environment: 'testing', url: INVITATION_MAIL_URL);
});

function invitationMailAt(string $time): void
{
    travelTo(CarbonImmutable::parse("2027-01-05 {$time}", 'Asia/Tokyo'));
}

function invitationMailLogin(UserRole $role = UserRole::Agent): User
{
    $user = User::factory()->createOne(['role' => $role, 'name' => '佐藤', 'email' => 'sato-'.$role->value.'@example.com']);
    actingAs($user);

    return $user;
}

/**
 * 招待の種類の入力の画面。相手の行が要る種類では、それも作る
 */
function invitationMailScreen(string $kind): string
{
    $client = fn (): Client => Client::factory()->createOne(['name' => '株式会社みほん']);

    return match ($kind) {
        'engineer' => INVITATION_MAIL_CREATE,
        'lead' => '/agent/engineer-leads/'.EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com'])->id.'/invitations/create',
        'contact' => "/agent/clients/{$client()->id}/contacts/invitations/create",
        'existing-contact' => '/agent/client-contacts/'.ClientContact::factory()->for($client())->createOne(['user_id' => null, 'name' => '鈴木 一郎', 'email' => 'ichiro@example.com'])->id.'/invitations/create',
        'agent' => '/owner/agents/invitations/create',
        default => throw new InvalidArgumentException("知らない種類: {$kind}"),
    };
}

/**
 * 画面を開き、そこから送る（本番では、テストでも CSRF の値が要る）
 *
 * @return TestResponse<Response>
 */
function invitationMailInvite(string $email = 'hanako@example.com', string $name = '山田 花子', string $screen = INVITATION_MAIL_CREATE): TestResponse
{
    withSession(['_token' => INVITATION_MAIL_CSRF]);

    return post($screen, ['name' => $name, 'email' => $email, '_token' => INVITATION_MAIL_CSRF, ...InviteForm::key(get($screen)->assertOk())]);
}

/**
 * 発行の画面を確かめ、画面の登録リンクの元の値を返す。どの結果でも、リンクは1つだけで、結果はその下に文で出て、誤りとしては読み上げない
 *
 * @param  TestResponse<Response>  $response
 */
function invitationMailToken(TestResponse $response, InvitationMailOutcome $outcome): string
{
    $html = (string) $response->assertOk()->getContent();
    preg_match_all('~https?://[^<\s"]*/invitations/([A-Za-z0-9]{40})~', $html, $links);
    [$summary, $guide] = match ($outcome) {
        InvitationMailOutcome::Sent => [INVITATION_MAIL_SENT, '届かないときは、上のリンクを写して'],
        InvitationMailOutcome::Refused, InvitationMailOutcome::Undelivered, InvitationMailOutcome::Unencrypted, InvitationMailOutcome::Error => [INVITATION_MAIL_FAILED, '画面を閉じる前に上のリンクを写して'],
        InvitationMailOutcome::Unsendable, InvitationMailOutcome::LimitReached, InvitationMailOutcome::Uncountable => [INVITATION_MAIL_SKIPPED, '画面を閉じる前に上のリンクを写して'],
    };
    $token = $links[1][0] ?? '';

    $response->assertSeeInOrder(['登録リンクを作りました', $token, $summary, $outcome->reason() ?? '', $guide]);
    expect($links[1])->toHaveCount(1)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($html)->not->toContain('role="alert"');
    foreach (InvitationMailOutcome::cases() as $other) {
        $other->summary() === $summary || expect($html)->not->toContain($other->summary());
        $other === $outcome || $other->reason() === null || expect($html)->not->toContain($other->reason());
    }

    return $token;
}

/**
 * array のメーラーに溜まったメール（送った順）
 *
 * @return list<Email>
 */
function invitationMails(): array
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
    $mails = [];
    foreach ($transport instanceof ArrayTransport ? $transport->messages() : throw new LogicException('array のメーラーでない') as $sent) {
        $mail = $sent instanceof SentMessage ? $sent->getOriginalMessage() : null;
        $mails[] = $mail instanceof Email ? $mail : throw new LogicException('知らないメール');
    }

    return $mails;
}

/**
 * @return list<string> メールの宛先（送った順）
 */
function invitationMailRecipients(): array
{
    return array_map(fn (Email $mail): string => implode(',', array_map(fn ($address): string => $address->getAddress(), $mail->getTo())), invitationMails());
}

function invitationMailLink(Email $mail): string
{
    expect(preg_match_all('~https?://\S+~', (string) $mail->getTextBody(), $links))->toBe(1);

    return $links[0][0] ?? '';
}

/**
 * 登録リンクを開いて登録し、ログインできる
 */
function invitationMailRegister(string $token, string $name, string $email): void
{
    $visitor = new SessionClient;
    $visitor->get("/invitations/{$token}")->assertOk()->assertSee($email);
    $csrf = ['_token' => app('session.store')->token()];
    $password = ['password' => 'himitsu-no-aikotoba'];
    $visitor->post("/invitations/{$token}", [...$csrf, ...$password, 'name' => $name, 'password_confirmation' => $password['password']])->assertRedirect(route('login'));
    $visitor->get('/login')->assertSee('登録が済みました。');
    $visitor->post('/login', ['_token' => app('session.store')->token(), ...$password, 'email' => $email])->assertRedirect(route('home'));

    expect($visitor->isAuthenticated())->toBeTrue()
        ->and(Invitation::query()->where('email', $email)->exists())->toBeFalse();
}

/**
 * 招待を取り消す（同じメールアドレスを、もう一度招待できるようにする）
 */
function invitationMailCancel(string $email = 'hanako@example.com'): void
{
    expect(Invitation::query()->where('email', $email)->delete())->toBe(1);
}

test('正常系の通し: 招待すると本人だけに1通届き、画面のリンクとメールのリンクは同じ値で、メールのリンクから登録してログインできる', function (string $kind, string $name, string $email) {
    invitationMailLogin(UserRole::Owner);
    $screen = invitationMailScreen($kind);
    get($screen)->assertOk()->assertSee(INVITATION_MAIL_NOTICE)->assertDontSee(INVITATION_MAIL_NO_NOTICE)->assertDontSee('role="alert"', false);
    expect(invitationMails())->toBe([]);

    $token = invitationMailToken(invitationMailInvite($email, $name, $screen), InvitationMailOutcome::Sent);

    expect(invitationMailRecipients())->toBe([$email])
        ->and(invitationMailLink(invitationMails()[0]))->toBe(INVITATION_MAIL_URL.'/invitations/'.$token);
    invitationMailRegister($token, $name, $email);
    expect(invitationMails())->toHaveCount(1);
})->with('招待の種類');

test('エージェントが招待しても、同じように届く', function (string $kind, string $name, string $email) {
    invitationMailLogin();

    invitationMailToken(invitationMailInvite($email, $name, invitationMailScreen($kind)), InvitationMailOutcome::Sent);

    expect(invitationMailRecipients())->toBe([$email]);
})->with([
    'エンジニア' => ['engineer', '山田 花子', 'hanako@example.com'],
    '見込みエンジニア' => ['lead', '山田 花子', 'hanako@example.com'],
    '新しい担当者' => ['contact', '鈴木 一郎', 'ichiro@example.com'],
    '既にいる担当者' => ['existing-contact', '鈴木 一郎', 'ichiro@example.com'],
]);

test('メールは、リンクのほかはどの種類の招待も同じ文で、氏名・会社名・招待した人・招待の種類が、件名・本文・ヘッダーのどこにも無い', function (string $kind, string $name, string $email) {
    invitationMailLogin(UserRole::Owner);

    $token = invitationMailToken(invitationMailInvite($email, $name, invitationMailScreen($kind)), InvitationMailOutcome::Sent);

    $mail = invitationMails()[0];
    $headers = [];
    foreach ($mail->getPreparedHeaders()->all() as $header) {
        $headers[] = $header instanceof HeaderInterface ? strtolower($header->getName()) : throw new LogicException('知らないヘッダー');
    }
    sort($headers);
    expect(trim(str_replace(INVITATION_MAIL_URL.'/invitations/'.$token, '{リンク}', (string) $mail->getTextBody())))->toBe(INVITATION_MAIL_TEXT)
        ->and($mail->getSubject())->toBe('登録への招待')
        ->and($mail->getHtmlBody())->toBeNull()
        ->and($mail->getAttachments())->toBe([])
        ->and($headers)->toBe(['date', 'from', 'message-id', 'mime-version', 'subject', 'to'])
        ->and($mail->getFrom()[0]->toString())->toBe('"Tulpa" <noreply@tulpa.example.net>')
        ->and($mail->getTo()[0]->toString())->toBe($email);
    $whole = mb_decode_mimeheader($mail->getPreparedHeaders()->toString()).$mail->getSubject().$mail->getTextBody();
    foreach (['山田', '花子', '鈴木', '一郎', '高橋', '三郎', 'みほん', '佐藤', 'sato-', 'エンジニア', '担当者'] as $private) {
        expect($whole)->not->toContain($private);
    }
})->with('招待の種類');

test('氏名にリンクやタグや改行を入れても、メールの文・件名・ヘッダーは変わらない', function (string $name) {
    invitationMailLogin();

    $token = invitationMailToken(invitationMailInvite(name: $name), InvitationMailOutcome::Sent);

    $mail = invitationMails()[0];
    expect(trim(str_replace(INVITATION_MAIL_URL.'/invitations/'.$token, '{リンク}', (string) $mail->getTextBody())))->toBe(INVITATION_MAIL_TEXT)
        ->and($mail->toString())->not->toContain('evil.example')
        ->and($mail->getSubject())->toBe('登録への招待')
        ->and($mail->getBcc())->toBe([]);
})->with(['<b>x</b> https://evil.example', "x\r\nBcc: evil@evil.example"]);

test('要求の Host と X-Forwarded-Host を変えても、メールのリンクは APP_URL から作る。本番以外でも同じ', function (string $environment) {
    invitationMailLogin();
    $server = $environment === 'production' ? FakeSmtpServer::start() : null;
    $server === null || MailConfig::use('smtp', url: INVITATION_MAIL_URL, port: $server->port);
    // 手前のプロキシを信頼する構成でも
    TrustProxies::at('*');
    withHeaders(['Host' => 'evil.example', 'X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'http']);

    invitationMailInvite(screen: 'http://evil.example'.INVITATION_MAIL_CREATE)->assertOk()->assertSee(INVITATION_MAIL_SENT);

    $text = $server === null ? (string) invitationMails()[0]->getTextBody() : quoted_printable_decode($server->received());
    expect($text)->toMatch('~^https://tulpa\.example\.com/invitations/[A-Za-z0-9]{40}\r?$~m')
        ->and($text)->not->toContain('evil.example');
})->with(['production', 'testing']);

test('送れなくても応答は 200 で、招待は残り、理由の種類が画面に出て、画面のリンクから登録できる。ログは招待の id・種類・番号だけ', function (string $mode, InvitationMailOutcome $outcome, string $code, string $email) {
    invitationMailLogin();
    $server = match ($mode) {
        'closed' => null,
        'plain' => FakeSmtpServer::start(encryption: 'none'),
        'reject', 'silent', 'auth' => FakeSmtpServer::start($mode),
        default => FakeSmtpServer::start(),
    };
    MailConfig::use('smtp', url: INVITATION_MAIL_URL, port: $server === null ? FakeSmtpServer::closedPort() : $server->port);
    $started = hrtime(true);

    [$response, $log] = TraceLog::capture(fn (): TestResponse => invitationMailInvite($email));

    expect((hrtime(true) - $started) / 1e9)->toBeLessThan(15.0);
    $token = invitationMailToken($response, $outcome);
    $id = Invitation::query()->sole()->id;
    expect(trim($log))->toEndWith('登録リンクのメールを送れなかった {"invitation_id":'.$id.',"kind":"'.$outcome->name.'","code":'.$code.'}')
        ->and(substr_count(trim($log), "\n"))->toBe(0);
    foreach ([$token, 'hanako', '花子', 'invitations/', 'unknown', 'denied', 'himitsu', '127.0.0.1'] as $secret) {
        expect(stripos($log, $secret))->toBeFalse($secret);
    }
    $mode === 'compose' && expect($server?->received())->toBe('');
    invitationMailRegister($token, '山田 花子', $email);
})->with([
    '宛先を断られた' => ['reject', InvitationMailOutcome::Refused, '550', 'hanako@example.com'],
    '認証を断られた' => ['auth', InvitationMailOutcome::Refused, '535', 'hanako@example.com'],
    'つながらない' => ['closed', InvitationMailOutcome::Undelivered, 'null', 'hanako@example.com'],
    '応答しない' => ['silent', InvitationMailOutcome::Undelivered, 'null', 'hanako@example.com'],
    '暗号化を始められない' => ['plain', InvitationMailOutcome::Unencrypted, 'null', 'hanako@example.com'],
    // 入力の検査は通るが、メールの宛先にはできない形
    '宛先の形のためにメールを組み立てられない' => ['compose', InvitationMailOutcome::Error, 'null', 'hanako(x)@example.com'],
]);

test('失敗の種類はどれも、別々の結果と理由になる', function () {
    $outcomes = array_map(InvitationMailOutcome::fromFailure(...), MailFailureKind::cases());
    $reasons = array_map(fn (InvitationMailOutcome $outcome): ?string => $outcome->reason(), InvitationMailOutcome::cases());

    expect(array_column($outcomes, 'name'))->toBe(array_column(MailFailureKind::cases(), 'name'))
        ->and(array_unique($reasons))->toHaveCount(count($reasons));
});

test('ログに書けなくても、登録リンクと結果の画面は出る', function (bool $isCacheBroken) {
    invitationMailLogin();
    MailConfig::use('smtp', url: INVITATION_MAIL_URL, port: FakeSmtpServer::closedPort());
    $isCacheBroken && config(['cache.default' => 'nashi']);
    $broken = 0;
    Event::listen(MessageLogged::class, function () use (&$broken): void {
        $broken++;
        throw new RuntimeException('ログに書けない');
    });

    invitationMailToken(invitationMailInvite(), $isCacheBroken ? InvitationMailOutcome::Uncountable : InvitationMailOutcome::Undelivered);
    expect($broken)->toBe(1);
})->with(['送れなかった' => [false], '数えられなかった' => [true]]);

test('送れない設定では、入力の画面に送られないことと理由が出て、招待とリンクだけが作られる。送信先には何も届かず、回数にも数えない', function (string $environment, string $mailer, string $url, string $reason) {
    invitationMailLogin();
    $server = FakeSmtpServer::start();
    MailConfig::use($mailer, environment: $environment, url: $url, port: $server->port);

    // 上限より多く繰り返す
    foreach (range(1, 6) as $time) {
        $page = (string) get(INVITATION_MAIL_CREATE)->assertOk()->assertSee(INVITATION_MAIL_NO_NOTICE)->assertSee('登録リンクを作る')->getContent();
        expect($page)->toContain('<li>'.$reason.'</li>')
            ->and($page)->not->toContain(INVITATION_MAIL_NOTICE)
            ->and($page)->not->toContain('role="alert"');
        foreach ([MailConfig::PASSWORD, 'tulpa-smtp', '127.0.0.1', (string) $server->port, 'noreply@tulpa.example.net'] as $setting) {
            expect($page)->not->toContain($setting);
        }
        $token = invitationMailToken(invitationMailInvite(), InvitationMailOutcome::Unsendable);
        $time === 6 || invitationMailCancel();
    }

    expect($server->received())->toBe('');
    MailConfig::use('array', environment: 'testing', url: INVITATION_MAIL_URL);
    expect(invitationMails())->toBe([]);
    // 1通も数えていないので、同じメールアドレスへ5通送れる
    foreach (range(1, 5) as $time) {
        invitationMailCancel();
        $token = invitationMailToken(invitationMailInvite(), InvitationMailOutcome::Sent);
    }
    invitationMailRegister($token, '山田 花子', 'hanako@example.com');
})->with([
    '本番以外の smtp' => ['local', 'smtp', INVITATION_MAIL_URL, OutboundMailBlockedException::MESSAGE],
    'localhost の本番' => ['production', 'smtp', 'https://localhost', MailSettings::LOCALHOST_REFUSAL],
]);

test('http:// の本番では、登録リンクを出せない理由だけが1つ出て、招待は作られず、メールも送られない', function (string $kind, string $name, string $email) {
    invitationMailLogin(UserRole::Owner);
    $screen = invitationMailScreen($kind);
    withSession(['_token' => INVITATION_MAIL_CSRF]);
    $key = InviteForm::key(get($screen)->assertOk());
    $server = FakeSmtpServer::start();
    MailConfig::use('smtp', url: 'http://tulpa.example.com', port: $server->port);

    post($screen, ['name' => $name, 'email' => $email, '_token' => INVITATION_MAIL_CSRF, ...$key])->assertRedirect($screen);

    $page = (string) get($screen)->assertOk()->getContent();
    expect(substr_count($page, 'role="alert"'))->toBe(1)
        ->and($page)->toContain(LinkIssuance::REFUSAL)
        ->and($page)->not->toContain(INVITATION_MAIL_NOTICE)
        ->and($page)->not->toContain(INVITATION_MAIL_NO_NOTICE)
        ->and($page)->not->toContain(MailSettings::HTTPS_REFUSAL)
        ->and(Invitation::query()->count())->toBe(0)
        ->and($server->received())->toBe('');
})->with('招待の種類');

test('登録済み・招待中・入力の誤り・使い終わった印での発行は、今と同じ応答で断られ、何も送られず、回数も増えない', function () {
    invitationMailLogin();
    $input = ['name' => '山田 花子', 'email' => 'hanako@example.com'];
    $refused = function (array $input, string $field, string $message): void {
        $before = count(invitationMails());
        post(INVITATION_MAIL_CREATE, $input)->assertRedirect(INVITATION_MAIL_CREATE)->assertSessionHasErrors([$field => $message]);
        expect(invitationMails())->toHaveCount($before);
    };
    $key = fn (): array => InviteForm::key(get(INVITATION_MAIL_CREATE));

    $registered = User::factory()->engineerRoleOnly()->createOne(['email' => 'hanako@example.com']);
    $refused([...$input, ...$key()], 'email', InviteEngineer::REGISTERED);
    $registered->update(['email' => 'moved@example.com']);
    $refused([...$input, 'name' => '', ...$key()], 'name', '氏名を入力してください。');
    $refused([...$input, 'form_key' => 'x'], 'resent', EngineerInvitationController::RESENT);
    $used = $key();
    post(INVITATION_MAIL_CREATE, [...$input, ...$used])->assertOk()->assertSee(INVITATION_MAIL_SENT);
    $refused([...$input, ...$used], 'resent', EngineerInvitationController::RESENT);
    $refused([...$input, ...$key()], 'email', InviteEngineer::INVITED);
    invitationMailCancel();
    // 取り消した後に読み込み直しても、もう1通は送られない
    $refused([...$input, ...$used], 'resent', EngineerInvitationController::RESENT);

    // 数えたのは1通だけなので、あと4通送れる
    foreach (range(2, 5) as $number) {
        invitationMailToken(invitationMailInvite(), InvitationMailOutcome::Sent);
        invitationMailCancel();
        expect(invitationMails())->toHaveCount($number);
    }
    invitationMailToken(invitationMailInvite(), InvitationMailOutcome::LimitReached);
});

test('同じメールアドレスへは1時間に5通まで。大文字の綴り・別の種類の招待・別の人の発行も同じ数に入る。超えると、招待とリンクだけが作られる', function (string $store) {
    config(['cache.stores.file.path' => $directory = storage_path('framework/testing/invitation-mail-'.getmypid()), 'cache.default' => $store]);
    try {
        invitationMailLogin();
        invitationMailToken(invitationMailInvite(), InvitationMailOutcome::Sent);
        invitationMailCancel();
        invitationMailAt('10:10:00');
        invitationMailToken(invitationMailInvite('HANAKO@example.com'), InvitationMailOutcome::Sent);
        invitationMailCancel();
        invitationMailToken(invitationMailInvite(screen: invitationMailScreen('contact')), InvitationMailOutcome::Sent);
        invitationMailCancel();
        invitationMailLogin(UserRole::Owner);
        invitationMailToken(invitationMailInvite(screen: invitationMailScreen('agent')), InvitationMailOutcome::Sent);
        invitationMailCancel();
        invitationMailToken(invitationMailInvite('Hanako@Example.COM'), InvitationMailOutcome::Sent);
        invitationMailCancel();

        $token = invitationMailToken(invitationMailInvite(), InvitationMailOutcome::LimitReached);
        expect(invitationMails())->toHaveCount(5);
        get("/invitations/{$token}")->assertRedirect();
        // ほかのメールアドレスは止めない
        invitationMailToken(invitationMailInvite('jiro@example.com'), InvitationMailOutcome::Sent);

        invitationMailCancel();
        invitationMailAt('11:00:00');
        invitationMailToken(invitationMailInvite(), InvitationMailOutcome::LimitReached);
        invitationMailCancel();
        // 空くのは、10:00:00 の1通の分だけ。どの1時間を見ても5通を超えない
        invitationMailAt('11:00:01');
        invitationMailToken(invitationMailInvite(), InvitationMailOutcome::Sent);
        invitationMailCancel();
        invitationMailToken(invitationMailInvite(), InvitationMailOutcome::LimitReached);
        invitationMailCancel();
        invitationMailAt('11:10:01');
        invitationMailToken(invitationMailInvite(), InvitationMailOutcome::Sent);

        // キャッシュを読める人にも、誰に送ったかが分からない
        $names = $store === 'file' ? implode("\n", array_map(fn (SplFileInfo $file): string => $file->getPathname().$file->getContents(), File::allFiles($directory))) : '';
        expect($names === '')->toBe($store !== 'file')
            ->and(stripos($names, 'hanako'))->toBeFalse()
            ->and($names)->not->toContain($token)
            ->and($names)->not->toContain(hash('sha256', 'hanako@example.com'));
    } finally {
        File::deleteDirectory($directory);
    }
})->with(['array', 'file']);

test('送れなかった分も、上限の数に入る', function () {
    invitationMailLogin();
    MailConfig::use('smtp', url: INVITATION_MAIL_URL, port: FakeSmtpServer::closedPort());
    foreach (range(1, 5) as $time) {
        invitationMailToken(invitationMailInvite(), InvitationMailOutcome::Undelivered);
        invitationMailCancel();
    }
    $server = FakeSmtpServer::start();
    MailConfig::use('smtp', url: INVITATION_MAIL_URL, port: $server->port);

    invitationMailToken(invitationMailInvite(), InvitationMailOutcome::LimitReached);

    expect($server->received())->toBe('');
});

test('回数を数えられなければ、送らずに理由を出す。招待とリンクは作られ、ログに宛先とキーは残らない', function (string $failure) {
    invitationMailLogin();
    $store = new class($failure) extends ArrayStore
    {
        public function __construct(private readonly string $failure)
        {
            parent::__construct();
        }

        /**
         * つながらないキャッシュは、例外を投げるものと、何も取れないと答えるだけのものがある
         */
        public function add(string $key, mixed $value, int $seconds): bool
        {
            return $this->failure === '例外' ? throw new RuntimeException("hanako@example.com {$key}") : false;
        }
    };
    Cache::extend('broken', fn () => Cache::repository($store));
    config(['cache.stores.broken' => ['driver' => 'broken'], 'cache.default' => $failure === '設定の誤り' ? 'nashi' : 'broken']);

    [$response, $log] = TraceLog::capture(fn (): TestResponse => invitationMailInvite());

    $token = invitationMailToken($response, InvitationMailOutcome::Uncountable);
    $isThrown = $failure !== '取れない';
    expect(invitationMails())->toBe([])
        ->and(str_contains($log, '登録リンクのメールの回数を数えられなかった {"invitation_id":'.Invitation::query()->sole()->id.','))->toBe($isThrown);
    foreach (['hanako', '花子', 'invitation-mail:', $token] as $secret) {
        expect($log)->not->toContain($secret);
    }
    config(['cache.default' => 'array']);
    invitationMailRegister($token, '山田 花子', 'hanako@example.com');
})->with(['例外', '取れない', '設定の誤り']);

test('ボタンは、JavaScript が動かなくても押せる形で出る。入力の誤りで戻った画面でも同じ', function () {
    invitationMailLogin();
    $assertPressable = function (): void {
        preg_match('~<button([^>]*)>登録リンクを作る</button>~', (string) get(INVITATION_MAIL_CREATE)->assertOk()->getContent(), $button);
        expect($button[1] ?? '')->toContain('type="submit"')
            ->and($button[1] ?? '')->not->toMatch('/(^|\s)disabled/');
    };

    $assertPressable();
    invitationMailInvite('x')->assertRedirect(INVITATION_MAIL_CREATE);
    $assertPressable();
});

test('送信している間に同じ送信がもう1つ届いても、招待は1件、メールは1通', function () {
    invitationMailLogin();
    $second = null;
    Event::listen(MessageSending::class, function () use (&$second): void {
        try {
            app(InviteEngineer::class)->handle('山田 花子', 'hanako@example.com');
        } catch (InvitationRefusedException $exception) {
            $second = $exception->getMessage();
        }
    });

    invitationMailToken(invitationMailInvite(), InvitationMailOutcome::Sent);

    expect($second)->toBe(InviteEngineer::INVITED)
        ->and(Invitation::query()->count())->toBe(1)
        ->and(invitationMails())->toHaveCount(1);
});

test('リンクの元の値は、DB・セッション・キャッシュ・キューのどこにも残らない', function (string $queue) {
    config(['queue.default' => $queue]);
    Queue::fake();
    $agent = invitationMailLogin();
    $client = new SessionClient;
    $client->get('/login');
    $client->post('/login', ['email' => $agent->email, 'password' => 'password'])->assertRedirect(route('home'));
    $key = InviteForm::key($client->get(INVITATION_MAIL_CREATE));

    $token = invitationMailToken($client->post(INVITATION_MAIL_CREATE, ['name' => '山田 花子', 'email' => 'hanako@example.com', ...$key]), InvitationMailOutcome::Sent);

    $rows = '';
    foreach (Schema::getTableListing(schemaQualified: false) as $table) {
        $rows .= DB::table($table)->get()->toJson();
    }
    $store = Cache::store()->getStore();
    $cache = $store instanceof ArrayStore ? serialize($store->all()) : throw new LogicException('array のキャッシュでない');
    // 探す場所が空振りしていない
    expect($rows)->toContain(hash('sha256', $token))
        ->and($client->storedSession())->toContain('one_time_forms')
        ->and($cache)->toContain('invitation-mail:')
        ->and($rows.$client->storedSession().$cache)->not->toContain($token)
        ->and(stripos($cache, 'hanako'))->toBeFalse()
        // 鍵を混ぜないハッシュだと、メールアドレスを当てはめて宛先を確かめられる
        ->and($cache)->not->toContain(hash('sha256', 'hanako@example.com'));
    Queue::assertNothingPushed();
})->with(['sync', 'database']);

test('招待できない人の画面と発行は、今と同じ応答で断られ、メールも送られない', function (?UserRole $role, array $kinds) {
    foreach (array_filter($kinds, is_string(...)) as $kind) {
        $screen = invitationMailScreen($kind);
        $role === null || actingAs(User::factory()->createOne(['role' => $role]));
        foreach ([get($screen), post($screen, ['name' => '山田 花子', 'email' => 'jiro@example.com'])] as $response) {
            $role === null ? $response->assertRedirect(route('login')) : $response->assertForbidden();
        }
    }

    expect(invitationMails())->toBe([])
        ->and(Invitation::query()->count())->toBe(0);
})->with([
    'エージェントは、エージェントを招待できない' => [UserRole::Agent, ['agent']],
    'エンジニア' => [UserRole::Engineer, INVITATION_MAIL_KINDS],
    'クライアント担当者' => [UserRole::ClientContact, INVITATION_MAIL_KINDS],
    '未ログイン' => [null, INVITATION_MAIL_KINDS],
]);

/**
 * 招待中の人の載る画面
 */
function invitationMailList(string $kind): string
{
    return match ($kind) {
        'engineer' => '/agent/engineers',
        'contact' => '/agent/clients/'.ClientContact::query()->orderBy('id')->firstOrFail()->client_id,
        'agent' => '/owner/agents',
        default => throw new InvalidArgumentException("知らない種類: {$kind}"),
    };
}

/**
 * 招待中の1人の、再発行のフォームの送り先と版（開いた画面に出ているもの）
 *
 * @return array{string, array<string, string>}
 */
function invitationMailReissueForm(string $kind): array
{
    withSession(['_token' => INVITATION_MAIL_CSRF]);
    $html = (string) get(invitationMailList($kind))->assertOk()->getContent();
    expect(preg_match_all('~action="([^"]+/reissue)">.*?name="version" value="(\d+)"~s', $html, $forms))->toBe(1);

    return [$forms[1][0] ?? '', ['version' => $forms[2][0] ?? '', '_token' => INVITATION_MAIL_CSRF]];
}

/**
 * @return TestResponse<Response>
 */
function invitationMailReissue(string $kind = 'engineer'): TestResponse
{
    return post(...invitationMailReissueForm($kind));
}

test('[U2] 正常系の通し: 再発行すると、新しいリンクと期限のメールが1通届き、結果がその場に出る。前のメールのリンクは使えず、新しいリンクで登録できる', function (string $kind, string $name, string $email) {
    invitationMailLogin(UserRole::Owner);
    $old = invitationMailToken(invitationMailInvite($email, $name, invitationMailScreen($kind)), InvitationMailOutcome::Sent);
    travelTo(CarbonImmutable::parse('2027-01-06 09:00:00', 'Asia/Tokyo'));

    $response = invitationMailReissue($kind);

    $token = invitationMailToken($response->assertSee('前に渡したリンクは、もう使えません。')->assertSee('2027-01-13 09:00'), InvitationMailOutcome::Sent);
    $text = str_replace('2027-01-12 10:00', '2027-01-13 09:00', INVITATION_MAIL_TEXT);
    expect(invitationMailRecipients())->toBe([$email, $email])
        ->and(trim(str_replace(INVITATION_MAIL_URL.'/invitations/'.$token, '{リンク}', (string) invitationMails()[1]->getTextBody())))->toBe($text)
        ->and($token)->not->toBe($old);
    (new SessionClient)->get("/invitations/{$old}")->assertNotFound();
    invitationMailRegister($token, $name, $email);
    expect(invitationMails())->toHaveCount(2);
})->with('招待中の種類');

test('[U2] 「招待中」の再発行の説明に、メールが送られることか、送られない理由が出る。登録リンクを出せない設定では、その理由だけが出る', function (string $kind, string $name, string $email) {
    invitationMailLogin(UserRole::Owner);
    invitationMailInvite($email, $name, invitationMailScreen($kind))->assertOk();
    $list = invitationMailList($kind);

    get($list)->assertOk()->assertSeeInOrder(['再発行できます。', INVITATION_MAIL_REISSUE_NOTICE, '再発行する'])
        ->assertDontSee(INVITATION_MAIL_REISSUE_NO_NOTICE)->assertDontSee('role="alert"', false);

    MailConfig::use('smtp', environment: 'local', url: INVITATION_MAIL_URL);
    get($list)->assertOk()->assertSeeInOrder(['再発行できます。', INVITATION_MAIL_REISSUE_NO_NOTICE, OutboundMailBlockedException::MESSAGE, '再発行する'])
        ->assertDontSee(INVITATION_MAIL_REISSUE_NOTICE)->assertDontSee('role="alert"', false)->assertDontSee('127.0.0.1');

    MailConfig::use('smtp', url: 'http://tulpa.example.com');
    $html = (string) get($list)->assertOk()->assertSee(LinkIssuance::REFUSAL)->assertDontSee('再発行する（')
        ->assertDontSee(INVITATION_MAIL_REISSUE_NOTICE)->assertDontSee(INVITATION_MAIL_REISSUE_NO_NOTICE)->assertDontSee(MailSettings::HTTPS_REFUSAL)->getContent();
    expect(substr_count($html, 'role="alert"'))->toBe(1);
})->with('招待中の種類');

test('[U2] 送れなくても、送らなくても、再発行は済み、新しいリンクと結果が出て、登録できる。ログは招待の id・種類・番号だけ', function (string $mode, InvitationMailOutcome $outcome, ?string $code) {
    invitationMailLogin();
    $old = invitationMailToken(invitationMailInvite(), InvitationMailOutcome::Sent);
    $server = match ($mode) {
        'closed' => null,
        'plain' => FakeSmtpServer::start(encryption: 'none'),
        'reject', 'silent' => FakeSmtpServer::start($mode),
        default => FakeSmtpServer::start(),
    };
    MailConfig::use('smtp', environment: $mode === 'local' ? 'local' : 'production', url: INVITATION_MAIL_URL, port: $server === null ? FakeSmtpServer::closedPort() : $server->port);
    $mode === 'cache' && config(['cache.default' => 'nashi']);

    [$response, $log] = TraceLog::capture(fn (): TestResponse => invitationMailReissue());

    $token = invitationMailToken($response, $outcome);
    $invitation = Invitation::query()->sole();
    expect($invitation->version)->toBe(2)
        ->and($invitation->token_hash)->toBe(hash('sha256', $token));
    $code === null || expect(trim($log))->toEndWith('登録リンクのメールを送れなかった {"invitation_id":'.$invitation->id.',"kind":"'.$outcome->name.'","code":'.$code.'}')
        ->and(substr_count(trim($log), "\n"))->toBe(0);
    foreach ([$token, $old, 'hanako', '花子', 'invitations/', 'unknown', '127.0.0.1'] as $secret) {
        expect(stripos($log, $secret))->toBeFalse($secret);
    }
    in_array($mode, ['local', 'cache'], true) && expect($server?->received())->toBe('');
    config(['cache.default' => 'array']);
    (new SessionClient)->get("/invitations/{$old}")->assertNotFound();
    invitationMailRegister($token, '山田 花子', 'hanako@example.com');
})->with([
    '宛先を断られた' => ['reject', InvitationMailOutcome::Refused, '550'],
    'つながらない' => ['closed', InvitationMailOutcome::Undelivered, 'null'],
    '応答しない' => ['silent', InvitationMailOutcome::Undelivered, 'null'],
    '暗号化を始められない' => ['plain', InvitationMailOutcome::Unencrypted, 'null'],
    '送れない設定' => ['local', InvitationMailOutcome::Unsendable, null],
    '回数を数えられない' => ['cache', InvitationMailOutcome::Uncountable, null],
]);

test('[U2] 再発行も、発行と同じ上限の数に入る。超えると、再発行だけが済み、時間がたてばまた送れる', function () {
    invitationMailLogin();
    invitationMailToken(invitationMailInvite(), InvitationMailOutcome::Sent);
    invitationMailCancel();
    invitationMailAt('10:10:00');
    invitationMailToken(invitationMailInvite('HANAKO@example.com'), InvitationMailOutcome::Sent);
    foreach (range(3, 5) as $number) {
        invitationMailToken(invitationMailReissue(), InvitationMailOutcome::Sent);
    }

    $token = invitationMailToken(invitationMailReissue(), InvitationMailOutcome::LimitReached);
    expect(invitationMails())->toHaveCount(5)
        ->and(Invitation::query()->sole()->token_hash)->toBe(hash('sha256', $token));
    invitationMailCancel('hanako@example.com');
    invitationMailToken(invitationMailInvite(), InvitationMailOutcome::LimitReached);

    invitationMailAt('11:00:01');
    invitationMailToken(invitationMailReissue(), InvitationMailOutcome::Sent);
    invitationMailToken(invitationMailReissue(), InvitationMailOutcome::LimitReached);
});

test('[U2] 続けて2回押しても、送られるのは1通だけで、2回目は再発行済みと出て、届いたリンクは使えるまま', function (string $kind, string $name, string $email) {
    invitationMailLogin(UserRole::Owner);
    invitationMailInvite($email, $name, invitationMailScreen($kind))->assertOk();
    [$action, $input] = invitationMailReissueForm($kind);

    $token = invitationMailToken(post($action, $input), InvitationMailOutcome::Sent);
    post($action, $input)->assertRedirect(invitationMailList($kind));

    get(invitationMailList($kind))->assertOk()->assertSee(ReissueInvitation::ALREADY_REISSUED);
    expect(invitationMails())->toHaveCount(2)
        ->and(invitationMailLink(invitationMails()[1]))->toBe(INVITATION_MAIL_URL.'/invitations/'.$token);
    invitationMailRegister($token, $name, $email);
})->with('招待中の種類');

test('[U2] 送信している間に同じ再発行がもう1つ届いても、メールは1通で、リンクは1回だけ変わる', function () {
    invitationMailLogin();
    invitationMailInvite()->assertOk();
    $second = null;
    Event::listen(MessageSending::class, function () use (&$second): void {
        try {
            app(ReissueInvitation::class)->handle(Invitation::query()->sole(), 1);
        } catch (InvitationRefusedException $exception) {
            $second = $exception->getMessage();
        }
    });

    $token = invitationMailToken(invitationMailReissue(), InvitationMailOutcome::Sent);

    expect($second)->toBe(ReissueInvitation::ALREADY_REISSUED)
        ->and(invitationMails())->toHaveCount(2)
        ->and(Invitation::query()->sole()->token_hash)->toBe(hash('sha256', $token));
});

test('[U2] 登録済み・取り消し済みの招待と、無効の担当者への再発行は、今と同じ理由で断られ、何も送られず、回数も増えない', function (string $kind, string $state, string $message) {
    invitationMailLogin(UserRole::Owner);
    [$name, $email] = $kind === 'contact' ? ['鈴木 一郎', 'ichiro@example.com'] : ['山田 花子', 'hanako@example.com'];
    invitationMailInvite($email, $name, invitationMailScreen($kind))->assertOk();
    [$action, $input] = invitationMailReissueForm($kind);
    $contact = ClientContact::query()->first();
    match ($state) {
        '登録済み' => User::factory()->engineerRoleOnly()->createOne(['email' => $email]),
        '取り消し済み' => invitationMailCancel($email),
        default => app(DeactivateClientContact::class)->handle($contact ?? throw new LogicException('担当者がいない')),
    };

    // 上限より多く繰り返す
    foreach (range(1, 6) as $time) {
        post($action, $input)->assertRedirect(invitationMailList($kind));
        get(invitationMailList($kind))->assertOk()->assertSee($message);
    }

    expect(invitationMails())->toHaveCount(1);
    Invitation::query()->delete();
    User::query()->where('email', $email)->update(['email' => 'moved@example.com']);
    foreach (range(2, 5) as $number) {
        invitationMailToken(invitationMailInvite($email), InvitationMailOutcome::Sent);
        invitationMailCancel($email);
    }
    invitationMailToken(invitationMailInvite($email), InvitationMailOutcome::LimitReached);
})->with([
    '登録済み' => ['engineer', '登録済み', ReissueInvitation::REGISTERED],
    '取り消し済み' => ['engineer', '取り消し済み', (new InvitationGoneException)->getMessage()],
    '無効の担当者' => ['contact', '無効', ReissueInvitation::CONTACT_DEACTIVATED],
]);

test('[U2] 送った後に、取り消す・期限が切れる・担当者を無効にすると、メールのリンクは使えないリンクの画面になる', function (string $state) {
    invitationMailLogin(UserRole::Owner);
    invitationMailInvite('ichiro@example.com', '鈴木 一郎', invitationMailScreen('contact'))->assertOk();
    invitationMailToken(invitationMailReissue('contact'), InvitationMailOutcome::Sent);
    $path = (string) parse_url(invitationMailLink(invitationMails()[1]), PHP_URL_PATH);
    auth()->logout();
    get($path)->assertOk();

    match ($state) {
        '取り消す' => invitationMailCancel('ichiro@example.com'),
        '期限が切れる' => travelTo(CarbonImmutable::parse('2027-01-12 10:00:00', 'Asia/Tokyo')),
        default => app(DeactivateClientContact::class)->handle(ClientContact::query()->sole()),
    };

    get($path)->assertNotFound()->assertSee('この登録リンクは使えません');
})->with(['取り消す', '期限が切れる', '担当者を無効にする']);

test('[U2] 再発行できない人には、今と同じ応答で断り、メールも送らず、招待も変えない', function (?UserRole $role, array $kinds) {
    invitationMailLogin(UserRole::Owner);
    $forms = [];
    foreach (['engineer' => 'hanako@example.com', 'contact' => 'ichiro@example.com', 'agent' => 'saburo@example.com'] as $kind => $email) {
        invitationMailInvite($email, '招待した人', invitationMailScreen($kind))->assertOk();
        $forms[$kind] = invitationMailReissueForm($kind);
    }
    $before = DB::table('invitations')->orderBy('id')->get()->toJson();
    auth()->logout();
    $role === null || actingAs(User::factory()->createOne(['role' => $role]));

    foreach (array_intersect_key($forms, array_flip(array_filter($kinds, is_string(...)))) as $form) {
        $response = post(...$form);
        $role === null ? $response->assertRedirect(route('login')) : $response->assertForbidden();
    }

    expect(invitationMails())->toHaveCount(3)
        ->and(DB::table('invitations')->orderBy('id')->get()->toJson())->toBe($before);
})->with([
    'エージェントは、エージェントの招待を再発行できない' => [UserRole::Agent, ['agent']],
    'エンジニア' => [UserRole::Engineer, ['engineer', 'contact', 'agent']],
    'クライアント担当者' => [UserRole::ClientContact, ['engineer', 'contact', 'agent']],
    '未ログイン' => [null, ['engineer', 'contact', 'agent']],
]);

test('[U2] エージェントは、エンジニアと担当者の招待を再発行でき、メールも届く', function (string $kind, string $email) {
    invitationMailLogin();
    invitationMailInvite($email, '招待した人', invitationMailScreen($kind))->assertOk();

    invitationMailToken(invitationMailReissue($kind), InvitationMailOutcome::Sent);

    expect(invitationMailRecipients())->toBe([$email, $email]);
})->with([['engineer', 'hanako@example.com'], ['contact', 'ichiro@example.com']]);

/**
 * 招待の行に残った、メールの記録
 *
 * @return array{string|null, string|null, string|null}
 */
function invitationMailRecord(): array
{
    $row = DB::table('invitations')->sole(['mail_result', 'mail_reason', 'mail_recorded_at']);
    $text = fn (mixed $value): ?string => is_string($value) ? $value : null;

    return [$text($row->mail_result), $text($row->mail_reason), $text($row->mail_recorded_at)];
}

/**
 * 「招待中」の画面に、招待が1件だけあり、メールの結果が $expected と完全に同じ文で出る
 */
function invitationMailAssertListed(string $kind, string $expected): void
{
    $html = (string) get(invitationMailList($kind))->assertOk()->getContent();
    expect(preg_match_all('~<dt[^>]*>\s*登録リンクのメール\s*</dt>\s*<dd[^>]*>\s*(.*?)\s*</dd>~su', $html, $results))->toBe(1)
        ->and($results[1][0] ?? '')->toBe($expected);
}

/**
 * メールを送る操作を通さずに、招待だけを確定させる（送信の途中で処理が止まったのと同じ）。リンクの元の値を返す
 */
function invitationMailStopped(string $kind, string $name, string $email): string
{
    $issued = match ($kind) {
        'engineer' => app(InviteEngineer::class)->handle($name, $email),
        'contact' => app(InviteClientContact::class)->handle(Client::factory()->createOne(), $name, $email),
        'agent' => app(InviteAgent::class)->handle($name, $email),
        default => throw new InvalidArgumentException("知らない種類: {$kind}"),
    };

    return $issued->token;
}

test('[U3] 「招待中」に、送った結果と日時が出る。再発行すると新しい結果に替わり、登録か取り消しで行ごと消える', function (string $kind, string $name, string $email) {
    invitationMailLogin(UserRole::Owner);
    invitationMailToken(invitationMailInvite($email, $name, invitationMailScreen($kind)), InvitationMailOutcome::Sent);
    invitationMailAssertListed($kind, '送った（2027-01-05 10:00）');
    expect(invitationMailRecord())->toBe(['sent', null, '2027-01-05 10:00:00']);

    invitationMailAt('11:00:00');
    $server = FakeSmtpServer::start('reject');
    MailConfig::use('smtp', url: INVITATION_MAIL_URL, port: $server->port);
    invitationMailToken(invitationMailReissue($kind), InvitationMailOutcome::Refused);
    invitationMailAssertListed($kind, '送れなかった（2027-01-05 11:00）。送信サーバーが断りました。');

    invitationMailAt('12:00:00');
    MailConfig::use('smtp', environment: 'local', url: INVITATION_MAIL_URL);
    invitationMailToken(invitationMailReissue($kind), InvitationMailOutcome::Unsendable);
    invitationMailAssertListed($kind, '送らなかった（2027-01-05 12:00）。メールを送れない設定です。');

    invitationMailAt('13:00:00');
    MailConfig::use('array', environment: 'testing', url: INVITATION_MAIL_URL);
    $token = invitationMailToken(invitationMailReissue($kind), InvitationMailOutcome::Sent);
    // 前の理由は残らない
    invitationMailAssertListed($kind, '送った（2027-01-05 13:00）');
    expect(invitationMailRecord())->toBe(['sent', null, '2027-01-05 13:00:00']);

    $cancel = str_replace('/reissue', '', invitationMailReissueForm($kind)[0]);
    if ($kind === 'contact') {
        delete($cancel, ['_token' => INVITATION_MAIL_CSRF])->assertRedirect(invitationMailList($kind));
        get(invitationMailList($kind))->assertOk()->assertDontSee('登録リンクのメール</dt>', false);
        expect(DB::table('invitations')->count())->toBe(0);

        return;
    }
    invitationMailRegister($token, $name, $email);
    expect(DB::table('invitations')->count())->toBe(0);
})->with('招待中の種類');

test('[U3] どの結果でも、理由の種類が行に残って「招待中」に出る。行に、リンクの元の値・本文・送信サーバーの応答の文は無い', function (string $mode, InvitationMailOutcome $outcome, string $result, ?string $reason, string $listed) {
    invitationMailLogin();
    if ($mode === 'limit') {
        foreach (range(1, 5) as $number) {
            invitationMailInvite()->assertOk();
            invitationMailCancel();
        }
    }
    $server = match ($mode) {
        'reject', 'silent' => FakeSmtpServer::start($mode),
        'plain' => FakeSmtpServer::start(encryption: 'none'),
        'compose', 'local' => FakeSmtpServer::start(),
        default => null,
    };
    $server === null || MailConfig::use('smtp', environment: $mode === 'local' ? 'local' : 'production', url: INVITATION_MAIL_URL, port: $server->port);
    $mode === 'cache' && config(['cache.default' => 'nashi']);
    // 送信に1分かかったとする。日時は、結果が付いたとき
    Event::listen(MessageSending::class, fn () => invitationMailAt('10:01:00'));

    $token = invitationMailToken(invitationMailInvite($mode === 'compose' ? 'hanako(x)@example.com' : 'hanako@example.com'), $outcome);

    config(['cache.default' => 'array']);
    $recordedAt = in_array($mode, ['sent', 'reject', 'silent', 'plain'], true) ? '10:01' : '10:00';
    expect(invitationMailRecord())->toBe([$result, $reason, "2027-01-05 {$recordedAt}:00"]);
    $row = (string) json_encode(DB::table('invitations')->sole(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    // 行にはでたらめな uuid とハッシュが入るので、応答の番号だけ（550）では探さない
    foreach ([$token, 'invitations/', '招待されました', '550 5.1.1 User unknown', 'unknown', 'denied', '127.0.0.1'] as $secret) {
        expect(stripos($row, $secret))->toBeFalse($secret);
    }
    invitationMailAssertListed('engineer', str_replace('{時刻}', "2027-01-05 {$recordedAt}", $listed));
})->with([
    '送った' => ['sent', InvitationMailOutcome::Sent, 'sent', null, '送った（{時刻}）'],
    '断られた' => ['reject', InvitationMailOutcome::Refused, 'failed', 'refused', '送れなかった（{時刻}）。送信サーバーが断りました。'],
    '渡せない' => ['silent', InvitationMailOutcome::Undelivered, 'failed', 'undelivered', '送れなかった（{時刻}）。送信サーバーへ渡せませんでした。'],
    '暗号化できない' => ['plain', InvitationMailOutcome::Unencrypted, 'failed', 'unencrypted', '送れなかった（{時刻}）。送信サーバーと、暗号化した通信を始められませんでした。'],
    '組み立てられない' => ['compose', InvitationMailOutcome::Error, 'failed', 'error', '送れなかった（{時刻}）。メールを作れないなど、ほかの理由です。'],
    '送れない設定' => ['local', InvitationMailOutcome::Unsendable, 'skipped', 'mail_unsendable', '送らなかった（{時刻}）。メールを送れない設定です。'],
    '上限' => ['limit', InvitationMailOutcome::LimitReached, 'skipped', 'limit_reached', '送らなかった（{時刻}）。同じメールアドレスへ送る上限に達しています。'],
    '数えられない' => ['cache', InvitationMailOutcome::Uncountable, 'skipped', 'uncounted', '送らなかった（{時刻}）。同じメールアドレスへ送った回数を数えられませんでした。'],
]);

test('[U3] 送信の間は「送信前」で、発行でも再発行でも、前の結果は残っていない', function (string $kind, string $name, string $email) {
    invitationMailLogin(UserRole::Owner);
    $during = [];
    Event::listen(MessageSending::class, function () use (&$during): void {
        $during[] = invitationMailRecord();
    });
    invitationMailInvite($email, $name, invitationMailScreen($kind))->assertOk();
    DB::table('invitations')->update(['mail_result' => 'failed', 'mail_reason' => 'refused']);
    invitationMailAt('10:30:00');

    invitationMailToken(invitationMailReissue($kind), InvitationMailOutcome::Sent);

    expect($during)->toBe([['pending', null, '2027-01-05 10:00:00'], ['pending', null, '2027-01-05 10:30:00']]);
})->with('招待中の種類');

test('[U3] 送信の途中で処理が止まると、10:10:00 までは「送信前」、10:10:01 からは送れたか分からないことと、再発行できることが出る', function (string $kind, string $name, string $email) {
    invitationMailLogin(UserRole::Owner);
    invitationMailStopped($kind, $name, $email);

    foreach (['10:00:00', '10:10:00', '10:10:00.999999'] as $time) {
        invitationMailAt($time);
        invitationMailAssertListed($kind, '送信前（2027-01-05 10:00）');
    }
    invitationMailAt('10:10:01');
    invitationMailAssertListed($kind, '送れたか分からない（2027-01-05 10:00）。10分たっても結果が付いていません。本人に届いていなければ、再発行できます。');

    $token = invitationMailToken(invitationMailReissue($kind), InvitationMailOutcome::Sent);
    invitationMailAssertListed($kind, '送った（2027-01-05 10:10）');
    // 送ったと分かっていれば、時間がたっても変わらない
    invitationMailAt('18:00:00');
    invitationMailAssertListed($kind, '送った（2027-01-05 10:10）');
    invitationMailRegister($token, $name, $email);
})->with('招待中の種類');

test('[U3] 前からある招待は「記録なし」と出て、そのまま登録でき、再発行すると結果が付く', function (string $kind, string $name, string $email, bool $reissues) {
    invitationMailLogin(UserRole::Owner);
    $token = invitationMailStopped($kind, $name, $email);
    DB::table('invitations')->update(['mail_result' => null, 'mail_reason' => null, 'mail_recorded_at' => null]);
    invitationMailAt('10:30:00');
    invitationMailAssertListed($kind, '記録なし');

    if ($reissues) {
        $token = invitationMailToken(invitationMailReissue($kind), InvitationMailOutcome::Sent);
        invitationMailAssertListed($kind, '送った（2027-01-05 10:30）');
    }
    invitationMailRegister($token, $name, $email);
})->with('招待中の種類')->with(['再発行する' => true, 'しない' => false]);

test('[U3] 送信している間に、再発行・取り消し・登録が済んでも、応答は 200 で、新しい版の記録を上書きせず、行を作り直さない', function (string $kind, string $name, string $email, string $interruption, bool $isReissue) {
    invitationMailLogin(UserRole::Owner);
    $isReissue && invitationMailInvite($email, $name, invitationMailScreen($kind))->assertOk();
    $interrupted = 0;
    $after = null;
    Event::listen(MessageSending::class, function (MessageSending $event) use ($kind, $interruption, &$interrupted, &$after): void {
        $interrupted++;
        preg_match('~/invitations/([A-Za-z0-9]{40})~', (string) $event->message->getTextBody(), $link);
        $invitation = Invitation::query()->sole();
        invitationMailAt('10:03:00');
        match ($interruption) {
            '再発行' => app(ReissueInvitation::class)->handle($invitation, $invitation->version),
            '取り消し' => app(CancelInvitation::class)->handle($invitation),
            default => app(match ($kind) {
                'engineer' => RegisterInvitedEngineer::class,
                'contact' => RegisterInvitedClientContact::class,
                default => RegisterInvitedAgent::class,
            })->handle($link[1] ?? '', '登録した人', 'himitsu-no-aikotoba'),
        };
        invitationMailAt('10:04:00');
        $after = DB::table('invitations')->get()->toJson();
    });

    $response = $isReissue ? invitationMailReissue($kind) : invitationMailInvite($email, $name, invitationMailScreen($kind));

    invitationMailToken($response, InvitationMailOutcome::Sent);
    expect($interrupted)->toBe(1)
        ->and(DB::table('invitations')->get()->toJson())->toBe($after)
        ->and(User::query()->where('email', $email)->count())->toBe($interruption === '登録' ? 1 : 0);
    $interruption === '再発行'
        ? expect(invitationMailRecord())->toBe(['pending', null, '2027-01-05 10:03:00'])
        : expect(DB::table('invitations')->count())->toBe(0);
})->with('招待中の種類')->with(['再発行', '取り消し', '登録'])->with(['発行の間' => false, '再発行の間' => true]);

test('[U3] 結果を書けなくても、登録リンクと送った結果が出る。「招待中」では「送信前」のまま残り、ログとトレースに、リンクの元の値と宛先は無い', function (bool $isReissue, bool $isSent) {
    invitationMailLogin();
    $isReissue && invitationMailInvite()->assertOk();
    $isSent || MailConfig::use('smtp', url: INVITATION_MAIL_URL, port: FakeSmtpServer::closedPort());
    $failed = 0;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$failed): void {
        if (str_starts_with($sql, 'update `invitations` set `mail_result`')) {
            $failed++;
            // DB の例外の文には、束縛した値も入る
            throw new QueryException('mysql', $sql, [...array_values($bindings), 'hanako@example.com'], new RuntimeException('切れた'));
        }
    });

    [$response, $log] = TraceLog::capture(fn (): TestResponse => $isReissue ? invitationMailReissue() : invitationMailInvite());

    $token = invitationMailToken($response, $isSent ? InvitationMailOutcome::Sent : InvitationMailOutcome::Undelivered);
    $invitation = Invitation::query()->sole();
    expect($failed)->toBe(1)
        ->and($log)->toContain('登録リンクのメールの結果を記録できなかった {"invitation_id":'.$invitation->id.',')
        ->and($invitation->token_hash)->toBe(hash('sha256', $token));
    foreach ([$token, substr($token, 0, 15), $invitation->token_hash, 'hanako', '花子', 'update `'] as $secret) {
        expect(stripos($log, $secret))->toBeFalse($secret);
    }
    invitationMailAssertListed('engineer', '送信前（2027-01-05 10:00）');
    invitationMailRegister($token, '山田 花子', 'hanako@example.com');
})->with(['発行' => false, '再発行' => true])->with(['送った' => true, '送れなかった' => false]);

test('[U3] オーナーの会社をまたぐ一覧とダッシュボードには、担当者の招待の結果を出さず、読まない', function () {
    invitationMailLogin(UserRole::Owner);
    invitationMailInvite('ichiro@example.com', '鈴木 一郎', invitationMailScreen('contact'))->assertOk();
    invitationMailInvite()->assertOk();

    DB::enableQueryLog();
    get('/owner/agents')->assertOk()->assertSee('鈴木 一郎')->assertDontSee('登録リンクのメール</dt>', false)->assertDontSee('送った（');
    $contacts = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'from `invitations`') && str_contains($sql, '`client_contact_id` in'));
    DB::disableQueryLog();
    expect($contacts)->toHaveCount(1)
        ->and(implode('', $contacts))->not->toContain('mail_');
    get('/agent')->assertOk()->assertDontSee('登録リンクのメール')->assertDontSee('送った（');
});

test('[U3] 結果を見られるのは、招待と再発行ができる人だけ', function (?UserRole $role, array $visible, array $forbidden) {
    invitationMailLogin(UserRole::Owner);
    foreach (['engineer' => 'hanako@example.com', 'contact' => 'ichiro@example.com', 'agent' => 'saburo@example.com'] as $kind => $email) {
        invitationMailInvite($email, '招待した人', invitationMailScreen($kind))->assertOk();
    }
    auth()->logout();
    $role === null || actingAs(User::factory()->createOne(['role' => $role]));

    foreach (array_filter($visible, is_string(...)) as $kind) {
        invitationMailAssertListed($kind, '送った（2027-01-05 10:00）');
    }
    foreach (array_filter($forbidden, is_string(...)) as $kind) {
        $response = get(invitationMailList($kind))->assertDontSee('送った（');
        $role === null ? $response->assertRedirect(route('login')) : $response->assertForbidden();
    }
})->with([
    'オーナー' => [UserRole::Owner, ['engineer', 'contact', 'agent'], []],
    'エージェント' => [UserRole::Agent, ['engineer', 'contact'], ['agent']],
    'エンジニア' => [UserRole::Engineer, [], ['engineer', 'contact', 'agent']],
    'クライアント担当者' => [UserRole::ClientContact, [], ['engineer', 'contact', 'agent']],
    '未ログイン' => [null, [], ['engineer', 'contact', 'agent']],
]);

test('[U3] 「招待中」の問い合わせの数は、招待が増えても変わらず、招待の表を全列で読まない', function (string $kind) {
    invitationMailLogin(UserRole::Owner);
    $client = Client::factory()->createOne();
    $add = function () use ($kind, $client): void {
        $factory = Invitation::factory()->mailed(InvitationMailResult::Failed, InvitationMailReason::Refused);
        match ($kind) {
            'engineer' => $factory->createOne(),
            'agent' => $factory->forAgent()->createOne(),
            default => $factory->forContact(ClientContact::factory()->for($client)->createOne(['user_id' => null]))->createOne(),
        };
    };
    $count = function () use ($kind): int {
        $list = invitationMailList($kind);
        DB::flushQueryLog();
        DB::enableQueryLog();
        get($list)->assertOk()->assertSee('送信サーバーが断りました');
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $reads = array_values(preg_grep('/^select [^(]*from `invitations`/', $queries) ?: []);
        expect($reads)->toHaveCount(1)
            ->and($reads[0] ?? '')->toContain('`mail_result`')
            ->and($reads[0] ?? '')->not->toContain('*')
            ->and($reads[0] ?? '')->not->toContain('token_hash');

        return count($queries);
    };
    $add();
    $one = $count();
    foreach (range(1, 4) as $number) {
        $add();
    }

    expect($count())->toBe($one)
        ->and(substr_count((string) get(invitationMailList($kind))->getContent(), '送信サーバーが断りました'))->toBe(5);
})->with(['engineer', 'contact', 'agent']);
