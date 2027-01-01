<?php

use App\Console\Commands\MailTestCommand;
use App\Exceptions\OutboundMailBlockedException;
use App\Services\MailSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\FakeSmtpServer;
use Tests\Support\MailConfig;
use Tests\Support\TraceLog;

// 試しのメールを送る端末のコマンド（ExecPlan 026 U2）。送信先は 127.0.0.1 の偽の SMTP サーバーだけ

// デモ中かを DB から読む（ExecPlan 040 U2）
uses(RefreshDatabase::class);

/**
 * @return array{int, string}
 */
function runMailTest(string $email = 'hanako@example.com'): array
{
    $code = Artisan::call('tulpa:mail-test', ['email' => $email]);

    return [$code, Artisan::output()];
}

test('本番の送れる設定なら、試しのメールが宛先へ1通渡り、終了コード 0', function () {
    $server = FakeSmtpServer::start();
    MailConfig::use('smtp', port: $server->port);

    [$code, $output] = runMailTest();

    $received = $server->received();
    expect($code)->toBe(0)
        ->and($output)->toContain('送信サーバーへ渡しました')
        ->and(substr_count($received, 'RCPT TO:'))->toBe(1)
        ->and($received)->toContain('MAIL FROM:<noreply@tulpa.example.net>')->toContain('RCPT TO:<hanako@example.com>')
        ->and(quoted_printable_decode($received))->toContain(MailTestCommand::BODY);
});

test('本番の送れない設定なら、理由と直し方をすべて出し、終了コード 1 で何も送らない', function () {
    $server = FakeSmtpServer::start();
    MailConfig::use('main', ['main' => MailConfig::group('failover', ['smtp', 'log', 'array'])], url: 'http://localhost', from: 'hello@example.com', port: $server->port);

    [$code, $output] = runMailTest();

    expect($code)->toBe(1)
        ->and($output)->toContain('メーラー log は、メールを外へ送りません')->toContain('メーラー array は、メールを外へ送りません')
        ->and($output)->toContain(MailSettings::FROM_REFUSAL)
        ->and($output)->toContain(MailSettings::LOCALHOST_REFUSAL)
        ->and($output)->toContain(MailSettings::HTTPS_REFUSAL)
        ->and(MailSettings::HTTPS_REFUSAL)->toContain('証明書を入れて HTTPS で公開')->toContain('APP_URL を https://')
        ->and($output)->not->toContain('送信サーバーへ渡しました')
        ->and($server->received())->toBe('');
});

test('本番以外で外へ送る設定なら、理由を出して終了コード 1 で、送信先へ接続しない', function (string $environment) {
    $server = FakeSmtpServer::start();
    MailConfig::use('smtp', environment: $environment, port: $server->port);

    [$code, $output] = runMailTest();

    expect($code)->toBe(1)
        ->and($output)->toContain(OutboundMailBlockedException::MESSAGE)
        ->and($server->received())->toBe('');
})->with(['local', 'testing', 'staging']);

test('本番以外の log なら、送信元と APP_URL が見本のままでも、本文がログに出て、終了コード 0', function (string $environment) {
    MailConfig::use('log', environment: $environment, url: 'http://localhost', from: 'hello@example.com');

    [[$code, $output], $log] = TraceLog::capture(fn (): array => runMailTest());

    expect($code)->toBe(0)
        ->and($output)->toContain('メールは外へ送っていません')
        ->and($log)->toContain(MailTestCommand::BODY)->toContain('To: hanako@example.com');
})->with(['local', 'testing', 'staging']);

test('宛先の形が正しくなければ、理由を出して終了コード 1 で、送らない', function () {
    $server = FakeSmtpServer::start();
    MailConfig::use('smtp', port: $server->port);

    [$code, $output] = runMailTest('hanako');

    expect($code)->toBe(1)
        ->and($output)->toContain('メールアドレス')
        ->and($server->received())->toBe('');
});

test('送信先が宛先を断ると、その理由が端末に出て、終了コード 1。ログには何も書かない', function () {
    $server = FakeSmtpServer::start('reject');
    MailConfig::use('smtp', port: $server->port);

    [[$code, $output], $log] = TraceLog::capture(fn (): array => runMailTest());

    expect($code)->toBe(1)
        ->and($output)->toContain('送れませんでした')->toContain('550 5.1.1 User unknown')
        ->and($output)->not->toContain('himitsu')
        ->and(trim($log))->toBe('');
});

test('送信先につながらないと、その理由が端末に出て、終了コード 1', function () {
    MailConfig::use('smtp', port: FakeSmtpServer::closedPort());

    [$code, $output] = runMailTest();

    expect($code)->toBe(1)
        ->and($output)->toContain('送れませんでした')->toContain('Connection refused')
        ->and($output)->not->toContain('himitsu');
});

test('送信先が認証の値をそのまま返しても、パスワードは、読める形でも base64 でも端末に出ない。制御文字も出ない', function (bool $byUrl) {
    $server = FakeSmtpServer::start('auth');
    $url = 'smtp://tulpa-smtp:'.rawurlencode(MailConfig::PASSWORD)."@127.0.0.1:{$server->port}";
    MailConfig::use('smtp', ['smtp' => [...MailConfig::smtp($server->port), ...($byUrl ? ['password' => null, 'url' => $url] : [])]]);

    [$code, $output] = runMailTest();

    expect($server->received())->toContain('AUTH PLAIN '.base64_encode("tulpa-smtp\0tulpa-smtp\0".MailConfig::PASSWORD))
        ->and($code)->toBe(1)
        ->and($output)->toContain('535')->toContain('denied （伏せた値）')
        ->and($output)->not->toContain('himitsu')
        ->and($output)->not->toContain(substr(base64_encode("tulpa-smtp\0tulpa-smtp\0"), 0, 12))
        ->and($output)->not->toContain("\e");
})->with(['MAIL_PASSWORD' => [false], 'MAIL_URL' => [true]]);

test('応答しない送信先は、どこで止まっても15秒以内に諦め、理由を出して終了コード 1', function (string $mode) {
    /** @var 'silent'|'hang-ehlo'|'hang-mail' $mode */
    $server = FakeSmtpServer::start($mode);
    MailConfig::use('smtp', port: $server->port);
    $started = hrtime(true);

    [$code, $output] = runMailTest();

    expect((hrtime(true) - $started) / 1e9)->toBeLessThan(15.0)
        ->and($code)->toBe(1)
        ->and($output)->toContain('timed out')
        ->and($server->received())->toContain('接続');
})->with(['silent', 'hang-ehlo', 'hang-mail']);
