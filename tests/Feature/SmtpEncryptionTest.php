<?php

use App\Actions\IssuePasswordResetLink;
use App\Actions\SendPasswordChangedNotice;
use App\Actions\SendPasswordResetMail;
use App\Console\Commands\MailTestCommand;
use App\Enums\MailFailureKind;
use App\Exceptions\MailSendFailedException;
use App\Models\PasswordResetEvent;
use App\Models\User;
use App\Services\MailSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeSmtpServer;
use Tests\Support\MailConfig;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;

// 本番では、暗号化できない送信サーバーへ、認証の値もメールも送らない（open-questions.md「7.31」）。
// 送信先は 127.0.0.1 の偽のサーバーだけ。証明書は、テストのプロセスが作ったものを信じさせ、確かめを外さない

uses(RefreshDatabase::class);

const TLS_BODY = '暗号化の確かめの本文';

/** 送る道。smtp のメーラー1つと、MAIL_URL と、ほかのメーラーへ渡すものの中 */
const TLS_ROUTES = ['smtp', 'MAIL_URL', 'failover', 'roundrobin', 'failover の入れ子'];

/**
 * @param  array<string, mixed>  $options  メーラーの設定に足す項目
 */
function useTlsRoute(string $route, int $port, array $options = [], string $scheme = 'smtp', bool $trustsFake = false): void
{
    $smtp = [...MailConfig::smtp($port), 'scheme' => $scheme, ...$options];
    $url = $scheme.'://tulpa-smtp:'.rawurlencode(MailConfig::PASSWORD)."@127.0.0.1:{$port}".($options === [] ? '' : '?'.http_build_query(array_map(fn (mixed $value): mixed => is_bool($value) ? ($value ? 'true' : 'false') : $value, $options)));
    [$default, $mailers] = match ($route) {
        'smtp' => ['smtp', ['smtp' => $smtp]],
        // Laravel が URL から決める送り方の名前は smtp だけ。つなぐときからの TLS は、scheme の項目か 465 番で決まる
        'MAIL_URL' => ['smtp', ['smtp' => [...MailConfig::smtp(1), 'scheme' => $scheme, 'username' => null, 'password' => null, 'url' => (string) preg_replace('/^smtps:/', 'smtp:', $url)]]],
        'failover', 'roundrobin' => ['main', ['smtp' => $smtp, 'main' => MailConfig::group($route, ['smtp'])]],
        default => ['main', ['smtp' => $smtp, 'inner' => MailConfig::group('roundrobin', ['smtp']), 'main' => MailConfig::group('failover', ['inner'])]],
    };
    MailConfig::use($default, $mailers, url: 'https://tulpa.example.com', trustsFake: $trustsFake);
}

function sendTlsMail(): ?MailSendFailedException
{
    try {
        MailSendFailedException::guard(fn () => Mail::raw(TLS_BODY, fn (Message $message) => $message->to('hanako@example.com')->subject('確かめ')));
    } catch (MailSendFailedException $exception) {
        return $exception;
    }

    return null;
}

/**
 * 相手に、暗号化の前の挨拶のほかは何も届いていない
 */
function assertNothingLeaked(string $received): void
{
    // 記録の行（接続・暗号化した・できない）を除いた、受け取った命令
    $commands = array_values(array_filter(preg_split('/\R/', $received) ?: [], fn (string $line): bool => preg_match('/^[\x20-\x7E]+$/', $line) === 1));

    expect($received)->toContain('接続')
        ->and($received)->not->toContain('暗号化した')
        ->and(array_values(array_diff($commands, ['EHLO tulpa.example.net', 'STARTTLS'])))->toBe([]);
}

test('暗号化を申し出ない・断る・途中で黙る・証明書を確かめられない相手には、どの送り方でも、挨拶のほかは何も届かず、暗号化できなかったと分かる', function (string $encryption, string $certificate, string $route) {
    /** @var 'starttls'|'none'|'refuse'|'hang'|'no-ehlo' $encryption */
    /** @var 'trusted'|'untrusted'|'wrong-name' $certificate */
    $server = FakeSmtpServer::start(encryption: $encryption, certificate: $certificate);
    // 名前だけが合わない場合を見るには、証明書そのものは信じさせる。ほかは、送る仕組みに手を加えない
    useTlsRoute($route, $server->port, trustsFake: $certificate === 'wrong-name');
    expect(app(MailSettings::class)->refusals())->toBe([]);
    $started = hrtime(true);

    [$exception, $log] = TraceLog::capture(fn (): ?MailSendFailedException => sendTlsMail());

    assertNothingLeaked($server->received());
    expect((hrtime(true) - $started) / 1e9)->toBeLessThan(15.0)
        ->and($exception)->not->toBeNull();
    // ほかのメーラーへ渡すものは「どれでも送れない」になり、中の失敗の種類はログに残る
    in_array($route, ['smtp', 'MAIL_URL'], true)
        ? expect($exception?->kind)->toBe(MailFailureKind::Unencrypted)
        : expect($exception?->kind)->toBe(MailFailureKind::Undelivered)->and($log)->toContain('"kind":"Unencrypted"');
    foreach (['hanako', 'himitsu', TLS_BODY, 'TLS not available'] as $secret) {
        expect($log)->not->toContain($secret);
    }
})->with([
    '申し出ない' => ['none', 'trusted'],
    '申し出るのに断る' => ['refuse', 'trusted'],
    '受けた後に黙る' => ['hang', 'trusted'],
    'EHLO を断る古いサーバー' => ['no-ehlo', 'trusted'],
    '知らない自己署名の証明書' => ['starttls', 'untrusted'],
    '名前の合わない証明書' => ['starttls', 'wrong-name'],
])->with(TLS_ROUTES);

test('つなぐときからの TLS（smtps）でも、証明書を確かめられないか、相手が TLS を話さなければ、何も届かない', function (string $encryption, string $certificate, string $route) {
    /** @var 'starttls'|'implicit' $encryption */
    /** @var 'trusted'|'untrusted'|'wrong-name' $certificate */
    $server = FakeSmtpServer::start(encryption: $encryption, certificate: $certificate);
    useTlsRoute($route, $server->port, scheme: 'smtps', trustsFake: $certificate === 'wrong-name');

    $exception = sendTlsMail();

    // TLS を話さない相手には、TLS の始まりの記号だけが届く
    foreach (['EHLO', 'AUTH', 'MAIL FROM', 'RCPT', 'DATA', 'himitsu', '暗号化した'] as $sent) {
        expect($server->received())->not->toContain($sent);
    }
    expect($exception?->kind)->toBe(MailFailureKind::Unencrypted);
})->with([
    '知らない自己署名の証明書' => ['implicit', 'untrusted'],
    '名前の合わない証明書' => ['implicit', 'wrong-name'],
    'TLS を話さない' => ['starttls', 'trusted'],
])->with(['smtp', 'MAIL_URL']);

test('つながらない・混雑で断られた失敗は、暗号化できなかった失敗と取り違えない', function (string $scheme) {
    useTlsRoute('smtp', FakeSmtpServer::closedPort(), scheme: $scheme);
    expect(sendTlsMail()?->kind)->toBe(MailFailureKind::Undelivered);

    $server = FakeSmtpServer::start(encryption: 'busy');
    useTlsRoute('smtp', $server->port);
    $exception = sendTlsMail();
    expect($exception?->kind)->toBe(MailFailureKind::Refused)->and($exception?->number)->toBe(421);
    assertNothingLeaked($server->received());

    useTlsRoute('failover', $server->port);
    [, $log] = TraceLog::capture(fn (): ?MailSendFailedException => sendTlsMail());
    expect($log)->toContain('"code":421,"kind":"Refused"');
})->with(['smtp', 'smtps']);

test('暗号化できて、証明書を確かめられる相手には送れる。認証の値とメールは、暗号化した後にだけ届く', function (string $scheme, string $encryption, string $route) {
    /** @var 'starttls'|'implicit' $encryption */
    $server = FakeSmtpServer::start(encryption: $encryption);
    useTlsRoute($route, $server->port, scheme: $scheme, trustsFake: true);

    expect(sendTlsMail())->toBeNull();

    [$before, $after] = explode("暗号化した\n", $server->received(), 2) + [1 => ''];
    expect($after)->toContain('RCPT TO:<hanako@example.com>')->toContain('DATA')
        ->and(trim((string) preg_replace('/^(接続|EHLO tulpa\.example\.net|STARTTLS)\s*$/mu', '', $before)))->toBe('');
})->with(['STARTTLS' => ['smtp', 'starttls'], 'smtps' => ['smtps', 'implicit']])->with(TLS_ROUTES);

test('暗号化か証明書の確かめを切る設定は、送れない設定として、値を出さずに断る。確かめずに送っても、切れない', function (string $option, mixed $value, string $route) {
    $isCertificate = $option === 'verify_peer';
    $server = FakeSmtpServer::start(encryption: $isCertificate ? 'starttls' : 'none', certificate: $isCertificate ? 'untrusted' : 'trusted');
    useTlsRoute($route, $server->port, [$option => $value]);

    $refusals = app(MailSettings::class)->refusals();
    expect($refusals)->toHaveCount(1)
        ->and($refusals[0])->toContain('暗号化か証明書の確かめを切る設定（'.$option.'）')->toContain('MAIL_URL')
        ->and($refusals[0])->not->toContain('himitsu')
        ->and($refusals[0])->not->toContain('127.0.0.1');
    expect(Artisan::call('tulpa:mail-test', ['email' => 'hanako@example.com']))->toBe(1)
        ->and(Artisan::output())->toContain($option)
        ->and($server->received())->toBe('');

    expect(sendTlsMail())->not->toBeNull();
    assertNothingLeaked($server->received());
})->with(['auto_tls', 'require_tls', 'verify_peer'])->with(['false' => [false], '0' => ['0'], 'off' => ['off'], '読めない値' => ['nai']])->with(['smtp', 'MAIL_URL', 'failover の入れ子']);

test('空の値と、有効にする値は、今までどおり送れる設定', function (mixed $value) {
    useTlsRoute('smtp', 1, ['auto_tls' => $value, 'require_tls' => $value, 'verify_peer' => $value]);

    expect(app(MailSettings::class)->refusals())->toBe([]);
})->with([null, '', true, '1', 'true']);

test('本番以外の log・array と、本番の sendmail などは、暗号化の設定によらず、今までどおり', function (string $environment, string $transport) {
    MailConfig::use('main', ['main' => ['transport' => $transport, 'auto_tls' => false, 'require_tls' => false, 'verify_peer' => false]], environment: $environment);

    expect(app(MailSettings::class)->refusals())->toBe([]);
    if ($environment !== 'production') {
        expect(sendTlsMail())->toBeNull();
    }
})->with([
    ['local', 'log'], ['testing', 'array'], ['staging', 'log'],
    ['production', 'sendmail'], ['production', 'ses'], ['production', 'postmark'], ['production', 'resend'],
]);

test('試しのメールのコマンドは、暗号化できなかったことと直し方を端末に出し、ほかの失敗では出さない', function () {
    $server = FakeSmtpServer::start(encryption: 'none');
    useTlsRoute('smtp', $server->port);
    expect(Artisan::call('tulpa:mail-test', ['email' => 'hanako@example.com']))->toBe(1)
        ->and(Artisan::output())->toContain(MailTestCommand::UNENCRYPTED_GUIDE);
    assertNothingLeaked($server->received());

    foreach ([FakeSmtpServer::start('reject')->port, FakeSmtpServer::closedPort()] as $port) {
        useTlsRoute('smtp', $port, trustsFake: true);
        Artisan::call('tulpa:mail-test', ['email' => 'hanako@example.com']);
        $output = Artisan::output();
        expect($output)->toContain('送れませんでした')
            ->and($output)->not->toContain(MailTestCommand::UNENCRYPTED_GUIDE);
    }
});

test('再設定のメールと知らせが、暗号化できずに送れなければ、その種類が記録とログに残り、オーナーの一覧に出る', function (string $encryption, string $code) {
    /** @var 'none'|'refuse' $encryption */
    $hanako = User::factory()->engineer()->createOne(['email' => 'hanako@example.com'])->refresh();
    $server = FakeSmtpServer::start(encryption: $encryption);
    useTlsRoute('smtp', $server->port);

    [, $log] = TraceLog::capture(function () use ($hanako): void {
        app(SendPasswordResetMail::class)->handle('hanako@example.com');
        PasswordResetEvent::factory()->createOne(['user_id' => $hanako->id, 'type' => 'completed']);
        app(SendPasswordChangedNotice::class)->handle($hanako, CarbonImmutable::now());
    });

    assertNothingLeaked($server->received());
    expect(PasswordResetEvent::query()->orderBy('id')->get()->map(fn (PasswordResetEvent $event): string => $event->type->value)->all())
        ->toBe(['link_requested', 'link_mail_unencrypted', 'completed', 'notice_mail_unencrypted'])
        ->and($log)->toContain('"type":"link_mail_unencrypted","code":'.$code.'}')->toContain('"type":"notice_mail_unencrypted","code":'.$code.'}');
    foreach (['hanako', 'himitsu', 'not available', 'reset-password', '127.0.0.1'] as $secret) {
        expect($log)->not->toContain($secret);
    }
    expect(app(IssuePasswordResetLink::class)->screenRefusal())->toBeNull();
    $html = (string) actingAs(User::factory()->owner()->createOne())->get('/owner/password-resets')->assertOk()->getContent();
    expect(substr_count($html, '送れませんでした（送信サーバーと、暗号化した通信を始められませんでした）'))->toBe(2);
})->with(['申し出ない' => ['none', 'null'], '断る' => ['refuse', '454']]);

test('設定の確かめを通らずに送っても、auto_tls=false は効かず、申し出る相手へは暗号化して送る', function () {
    $server = FakeSmtpServer::start();
    useTlsRoute('smtp', $server->port, ['auto_tls' => false], trustsFake: true);

    expect(sendTlsMail())->toBeNull()
        ->and($server->received())->toContain('暗号化した');
});
