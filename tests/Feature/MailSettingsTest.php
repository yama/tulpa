<?php

use App\Exceptions\MailSendFailedException;
use App\Exceptions\OutboundMailBlockedException;
use App\Services\MailSecrets;
use App\Services\MailSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\FakeSmtpServer;
use Tests\Support\MailConfig;
use Tests\Support\TraceLog;

// メールを「送れる設定」かの判定と、本番以外では外へ送らない守り（ExecPlan 026 U2。open-questions.md「2.12」「7.26」）。
// 送信先は、別のプロセスの偽の SMTP サーバー（127.0.0.1）と、印のファイルを作るだけの偽の sendmail だけ

// デモ中かを DB から読む（ExecPlan 040 U2）
uses(RefreshDatabase::class);

/**
 * @return list<string>
 */
function mailRefusals(): array
{
    return app(MailSettings::class)->refusals();
}

function sendProbeMail(?string $mailer = null): void
{
    Mail::mailer($mailer)->raw('本文', function (Message $message): void {
        $message->to('hanako@example.com')->subject('件名');
    });
}

/**
 * 名前で選んだメーラーか既定のメーラーで送ると、どちらも守りの例外になる
 */
function assertMailBlocked(string $mailer): void
{
    foreach ([null, $mailer] as $name) {
        expect(fn () => sendProbeMail($name))->toThrow(OutboundMailBlockedException::class);
    }
}

// ---- 本番の「送れる設定」

test('本番で、外へ送るメーラー・実際の送信元・https:// の実際の URL がそろうと「送れる設定」になる', function (string $default, array $mailers) {
    /** @var array<string, array<string, mixed>> $mailers */
    MailConfig::use($default, $mailers);

    expect(mailRefusals())->toBe([])
        ->and(app(MailSettings::class)->isSendable())->toBeTrue();
})->with([
    'smtp' => ['smtp', []],
    'sendmail' => ['sendmail', []],
    '名前は log で、transport は smtp' => ['log', ['log' => MailConfig::group('smtp', [])]],
    'MAIL_URL が smtp を指す' => ['mail', ['mail' => ['transport' => 'log', 'url' => 'smtp://u:p@127.0.0.1:1']]],
    'failover の中がすべて外へ送る' => ['main', ['main' => MailConfig::group('failover', ['smtp', 'ses'])]],
    'roundrobin の入れ子がすべて外へ送る' => ['main', ['main' => MailConfig::group('roundrobin', ['inner', 'smtp']), 'inner' => MailConfig::group('failover', ['ses', 'smtp'])]],
    '同じメーラーを2回使う（循環ではない）' => ['main', ['main' => MailConfig::group('failover', ['smtp', 'smtp'])]],
]);

test('本番で、実際に使われる transport のどれか1つでも log か array なら、どのメーラーかを出して送れない', function (string $default, array $mailers, string $culprit) {
    /** @var array<string, array<string, mixed>> $mailers */
    MailConfig::use($default, $mailers);

    $refusals = mailRefusals();

    expect($refusals)->toHaveCount(1)
        ->and($refusals[0])->toContain("メーラー {$culprit} は、メールを外へ送りません")->toContain('MAIL_MAILER');
})->with([
    'log' => ['log', [], 'log'],
    'array' => ['array', [], 'array'],
    '名前は smtp で、transport は log' => ['smtp', ['smtp' => ['transport' => 'log']], 'smtp'],
    'MAIL_URL が log を指す' => ['smtp', ['smtp' => ['transport' => 'smtp', 'url' => 'log://default']], 'smtp'],
    'MAIL_URL の値が log を指す' => ['smtp', ['smtp' => ['transport' => 'smtp', 'url' => 'smtp://127.0.0.1?driver=log']], 'smtp'],
    '大文字の LOG' => ['main', ['main' => ['transport' => 'LOG']], 'main'],
    'failover の2番目' => ['main', ['main' => MailConfig::group('failover', ['smtp', 'log'])], 'log'],
    'roundrobin の1番目' => ['main', ['main' => MailConfig::group('roundrobin', ['array', 'smtp'])], 'array'],
    '2段の入れ子の奥' => ['main', [
        'main' => MailConfig::group('failover', ['smtp', 'middle']),
        'middle' => MailConfig::group('roundrobin', ['smtp', 'inner']),
        'inner' => MailConfig::group('failover', ['smtp', 'log']),
    ], 'log'],
]);

test('中が空・自分自身を含む・定義が無い・送り方が決まらない・URL が読めないメーラーは、本番でも本番以外でも、止まらずに理由が出て送れない', function (string $environment, array $mailers, string $message) {
    /** @var array<string, array<string, mixed>> $mailers */
    MailConfig::use('main', $mailers, $environment);

    $refusals = mailRefusals();

    expect($refusals)->toHaveCount(1)
        ->and($refusals[0])->toContain($message)
        ->and($refusals[0])->not->toContain('himitsu');
})->with(['production', 'local'])->with([
    '空の failover' => [['main' => MailConfig::group('failover', [])], 'main の中に、送るためのメーラーがありません'],
    '空の roundrobin' => [['main' => MailConfig::group('roundrobin', [])], 'main の中に、送るためのメーラーがありません'],
    'mailers の行が無い' => [['main' => ['transport' => 'failover']], 'main の中に、送るためのメーラーがありません'],
    '入れ子の中が空' => [['main' => MailConfig::group('failover', ['inner']), 'inner' => MailConfig::group('roundrobin', [])], 'inner の中に、送るためのメーラーがありません'],
    '自分自身を含む' => [['main' => MailConfig::group('failover', ['inner']), 'inner' => MailConfig::group('failover', ['main'])], '自分自身を中に含んでいます'],
    'MAIL_MAILER の指すメーラーが無い' => [[], 'メーラー main の定義がありません'],
    '定義が無い' => [['main' => MailConfig::group('failover', ['nashi'])], 'メーラー nashi の定義がありません'],
    'MAIL_URL が空の行' => [['main' => ['transport' => 'smtp', 'url' => '']], 'MAIL_URL を使わないなら'],
    'MAIL_URL の形が正しくない' => [['main' => ['transport' => 'smtp', 'url' => 'smtp://u:himitsu@127.0.0.1:99999']], 'URL の形が正しくありません'],
]);

test('本番で、送信元が空か example.com なら送れない', function (?string $from) {
    MailConfig::use('smtp', from: $from);

    expect(mailRefusals())->toBe([MailSettings::FROM_REFUSAL]);
})->with([null, '', ' ', 'hello@example.com', 'hello@EXAMPLE.com', 'hello@mail.example.com']);

test('送信元は、メーラーの設定にあれば、それを見る', function () {
    MailConfig::use('main', ['main' => ['transport' => 'smtp', 'from' => ['address' => 'hello@example.com']]]);
    expect(mailRefusals())->toBe([MailSettings::FROM_REFUSAL]);

    MailConfig::use('main', ['main' => ['transport' => 'smtp', 'from' => ['address' => 'noreply@tulpa.example.net']]], from: 'hello@example.com');
    expect(mailRefusals())->toBe([]);
});

test('本番の APP_URL のホストが localhost か、https:// で始まらないなら、理由と直し方を出して送れない', function (string $url, array $expected) {
    MailConfig::use('smtp', url: $url);

    expect(mailRefusals())->toBe($expected);
})->with([
    ['https://localhost', [MailSettings::LOCALHOST_REFUSAL]],
    ['http://tulpa.example.net', [MailSettings::HTTPS_REFUSAL]],
    ['http://localhost', [MailSettings::LOCALHOST_REFUSAL, MailSettings::HTTPS_REFUSAL]],
]);

// ---- 本番以外の守り

test('本番以外では、log・array と、中がすべてそれだけの failover・roundrobin だけが送れる。見本の送信元と http://localhost でもよい', function (string $environment, string $default) {
    MailConfig::use($default, [
        'failover' => MailConfig::group('failover', ['log', 'array']),
        'nested' => MailConfig::group('roundrobin', ['failover', 'array']),
    ], $environment, 'http://localhost', 'hello@example.com');

    expect(mailRefusals())->toBe([]);
    sendProbeMail();
    sendProbeMail($default);
})->with(['local', 'testing', 'staging'])->with(['log', 'array', 'failover', 'nested']);

test('本番以外では、smtp は、既定でも、名前で選んでも、failover・roundrobin の中でも例外になり、送信先へ接続しない', function (string $environment, string $name) {
    $server = FakeSmtpServer::start();
    $mailers = [
        'named-log' => MailConfig::smtp($server->port),
        'by-url' => ['transport' => 'log', 'url' => "smtp://127.0.0.1:{$server->port}"],
        'smtp-first' => MailConfig::group('failover', ['smtp', 'log']),
        'smtp-last' => MailConfig::group('failover', ['log', 'smtp']),
        'round' => MailConfig::group('roundrobin', ['log', 'smtp']),
        'nested' => MailConfig::group('failover', ['log', 'middle']),
        'middle' => MailConfig::group('roundrobin', ['log', 'smtp-last']),
    ];
    MailConfig::use($name, $mailers, $environment, port: $server->port);

    expect(mailRefusals())->toBe([OutboundMailBlockedException::MESSAGE]);
    assertMailBlocked($name);
    expect($server->received())->toBe('');
})->with(['local', 'testing', 'staging'])->with(['smtp', 'named-log', 'by-url', 'smtp-first', 'smtp-last', 'round', 'nested']);

test('偽の送信先は、本番の設定なら接続を受ける（上のテストが、壊れた送信先で通っていない）', function () {
    $server = FakeSmtpServer::start();
    MailConfig::use('smtp', port: $server->port);

    sendProbeMail();

    expect($server->received())->toContain('接続')->toContain('RCPT TO:<hanako@example.com>');
});

test('本番以外では、sendmail のプログラムを動かさない。本番の設定なら動く', function () {
    $mark = sys_get_temp_dir().'/tulpa-sendmail-'.getmypid();
    $script = $mark.'.sh';
    file_put_contents($script, "#!/bin/sh\n: > {$mark}\n");
    $mailers = ['sendmail' => ['transport' => 'sendmail', 'path' => "/bin/sh {$script} -t"]];

    try {
        MailConfig::use('sendmail', $mailers, 'local');
        assertMailBlocked('sendmail');
        expect(file_exists($mark))->toBeFalse();

        MailConfig::use('sendmail', $mailers);
        rescue(fn () => sendProbeMail(), report: false);
        expect(file_exists($mark))->toBeTrue();
    } finally {
        foreach ([$mark, $script] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }
});

test('本番以外では、外部のサービスも、知らない transport も、extend で足したものも、どれも例外になる', function (string $environment, string $transport) {
    $created = 0;
    MailConfig::use('main', ['main' => ['transport' => $transport]], $environment);
    Mail::extend('kakuu-tsuika', function () use (&$created): TransportInterface {
        $created++;

        return new NullTransport;
    });

    expect(mailRefusals())->toBe([OutboundMailBlockedException::MESSAGE]);
    assertMailBlocked('main');
    expect($created)->toBe(0);
})->with(['local', 'testing', 'staging'])->with(['sendmail', 'mail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun', 'cloudflare', 'LOG', 'kakuu', 'kakuu-tsuika']);

test('本番以外では、log を extend で差し替えても、その場で組んだ設定でも、外へ送る道にならない', function () {
    MailConfig::use('log', environment: 'local');
    Mail::extend('log', fn (): TransportInterface => new NullTransport);

    assertMailBlocked('log');
    expect(fn () => Mail::build(MailConfig::smtp(1)))->toThrow(OutboundMailBlockedException::class);
});

// ---- 値を漏らさない

test('base64 の認証の値は、直前と直後に英数字が続いても伏せる。関係の無い文は変えない', function (string $before, string $encoded) {
    MailConfig::use('smtp');

    expect(MailSecrets::redact("denied {$before}{$encoded}abc end"))->toStartWith('denied （伏せた値）')->toEndWith(' end')
        ->and(MailSecrets::redact('550 5.1.1 User unknown <hanako@example.com>'))->toBe('550 5.1.1 User unknown <hanako@example.com>');
})->with(['', 'x', 'xy', 'xyz', 'wxyz'])->with([
    'AUTH PLAIN' => [base64_encode("tulpa-smtp\0tulpa-smtp\0".MailConfig::PASSWORD)],
    'AUTH LOGIN' => [base64_encode(MailConfig::PASSWORD)],
]);

test('送信の失敗をログに書いても、failover の中の失敗も含めて種類と番号だけが残り、宛先・送信サーバーの応答・認証の値は残らない', function (string $default, string $expected) {
    $server = FakeSmtpServer::start('auth');
    MailConfig::use($default, ['main' => MailConfig::group('failover', ['smtp', 'smtp'])], port: $server->port);

    [$exception, $log] = TraceLog::capture(function (): Throwable {
        try {
            MailSendFailedException::guard(fn () => sendProbeMail());
        } catch (Throwable $exception) {
            report($exception);

            return $exception;
        }

        throw new LogicException('送れてしまった');
    });

    expect($exception)->toBeInstanceOf(MailSendFailedException::class)
        ->and($exception->getPrevious())->toBeNull()
        ->and($log)->toContain('メールの送信に失敗した')->toContain($expected);
    // トレースは文字列の先頭だけを残すので、先頭で探す
    foreach (['hanako', 'himitsu', 'denied', 'AUTH PLAIN', substr(base64_encode("tulpa-smtp\0tulpa-smtp\0"), 0, 8)] as $secret) {
        expect($log)->not->toContain($secret);
    }
    expect($server->received())->toContain('AUTH PLAIN');
})->with([
    'smtp' => ['smtp', '番号: 535'],
    'failover' => ['main', '"code":535'],
]);

test('形の正しくない MAIL_URL の例外とトレースに、URL の値が無い', function () {
    MailConfig::use('main', ['main' => ['transport' => 'smtp', 'url' => 'smtp://u:himitsu@127.0.0.1:99999']]);

    [, $log] = TraceLog::capture(fn () => rescue(fn () => sendProbeMail()));

    expect($log)->toContain('MAIL_URL の形が正しくない')->toContain('OutboundMailManager')
        ->and($log)->not->toContain('smtp://u')
        ->and($log)->not->toContain('himitsu');
});
