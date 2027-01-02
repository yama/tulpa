<?php

use App\Console\Commands\MailTestCommand;
use App\Exceptions\OutboundMailBlockedException;
use App\Models\DemoRun;
use App\Services\DemoMode;
use App\Services\MailSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\FakeSmtpServer;
use Tests\Support\MailConfig;

use function Pest\Laravel\travelTo;

// 本番以外では外へ送らない守りの、開発環境の Mailpit だけの例外（open-questions.md「7.40」）。
// Sail では mailpit という名前が本物の Mailpit に届くので、ここでは送らない。守りは送信の仕組みを作る所で見て、送るときは 127.0.0.1 の偽の送信先へ向け直す

// デモ中かを DB から読む
uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse('2027-02-12 10:00', 'Asia/Tokyo'));
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function mailpitMailer(array $overrides = []): array
{
    return [...MailConfig::smtp(1025), 'host' => 'mailpit', 'username' => null, 'password' => null, ...$overrides];
}

function mailpitTransport(?string $mailer = null): EsmtpTransport
{
    $transport = Mail::mailer($mailer)->getSymfonyTransport();

    return $transport instanceof EsmtpTransport ? $transport : throw new LogicException('SMTP の送る仕組みの形が変わった');
}

function mailpitStream(EsmtpTransport $transport): SocketStream
{
    $stream = $transport->getStream();

    return $stream instanceof SocketStream ? $stream : throw new LogicException('SMTP の送る仕組みの形が変わった');
}

/** 「送れる設定」の判定でも、既定・名前で選ぶ・その場で組む・直に取り出す、のどの作り方でも断る。作るだけで、つながない */
function assertMailpitRefused(string $mailer): void
{
    /** @var array<string, mixed> $config */
    $config = config()->array("mail.mailers.{$mailer}");

    expect(app(MailSettings::class)->refusals())->toBe([OutboundMailBlockedException::MESSAGE])
        ->and(fn () => Mail::mailer())->toThrow(OutboundMailBlockedException::class)
        ->and(fn () => Mail::mailer($mailer))->toThrow(OutboundMailBlockedException::class);
    if (! isset($config['url'])) {
        expect(fn () => Mail::build($config))->toThrow(OutboundMailBlockedException::class)
            ->and(fn () => Mail::createSymfonyTransport($config))->toThrow(OutboundMailBlockedException::class);
    }
}

test('local で、ホストがちょうど mailpit の smtp なら「送れる設定」で、暗号化を求めずに Mailpit へつなぐ', function (array $mailer) {
    /** @var array<string, mixed> $mailer */
    MailConfig::use('smtp', ['smtp' => $mailer], 'local', 'http://localhost', 'hello@example.com');

    $transport = mailpitTransport();

    expect(app(MailSettings::class)->refusals())->toBe([])
        ->and(app(MailSettings::class)->isMailpit())->toBeTrue()
        ->and(mailpitStream($transport)->getHost())->toBe('mailpit')
        ->and(mailpitStream($transport)->getPort())->toBe(1025)
        ->and($transport->isTlsRequired())->toBeFalse();
})->with([
    'MAIL_HOST' => [fn (): array => mailpitMailer()],
    'MAIL_URL' => [fn (): array => mailpitMailer(['host' => '127.0.0.1', 'url' => 'smtp://mailpit:1025'])],
]);

test('local でも、つなぐ先が mailpit でなければ断る', function (array $mailer) {
    /** @var array<string, mixed> $mailer */
    MailConfig::use('main', ['main' => $mailer], 'local');

    assertMailpitRefused('main');
})->with([
    'localhost' => [fn (): array => mailpitMailer(['host' => 'localhost'])],
    '127.0.0.1' => [fn (): array => mailpitMailer(['host' => '127.0.0.1'])],
    '大文字' => [fn (): array => mailpitMailer(['host' => 'MAILPIT'])],
    '後ろに続く名前' => [fn (): array => mailpitMailer(['host' => 'mailpit.example.com'])],
    '前に続く名前' => [fn (): array => mailpitMailer(['host' => 'smtp.mailpit'])],
    '末尾の点' => [fn (): array => mailpitMailer(['host' => 'mailpit.'])],
    '空白' => [fn (): array => mailpitMailer(['host' => ' mailpit'])],
    'つなぎ方の付いた名前' => [fn (): array => mailpitMailer(['host' => 'ssl://mailpit'])],
    '配列' => [fn (): array => mailpitMailer(['host' => ['mailpit']])],
    'ホストが無い' => [fn (): array => mailpitMailer(['host' => null])],
    'MAIL_URL のホストが違う' => [fn (): array => mailpitMailer(['url' => 'smtp://smtp.example.com:1025'])],
    'MAIL_URL の名前の所だけ mailpit' => [fn (): array => mailpitMailer(['url' => 'smtp://mailpit@smtp.example.com:1025'])],
    'MAIL_URL の後ろの host で変える' => [fn (): array => mailpitMailer(['url' => 'smtp://mailpit:1025?host=smtp.example.com'])],
    'MAIL_URL で送り方を変える' => [fn (): array => mailpitMailer(['url' => 'sendmail://mailpit'])],
    'smtp でない' => [fn (): array => mailpitMailer(['transport' => 'ses'])],
    '綴りの違う smtp' => [fn (): array => mailpitMailer(['transport' => 'SMTP'])],
]);

test('local の failover・roundrobin は、中がすべて Mailpit か log・array のときだけ通す', function (string $group) {
    MailConfig::use('main', ['main' => MailConfig::group($group, ['pit', 'log']), 'pit' => mailpitMailer()], 'local');
    expect(app(MailSettings::class)->refusals())->toBe([])
        ->and(app(MailSettings::class)->isMailpit())->toBeFalse();
    Mail::mailer();

    foreach ([mailpitMailer(['host' => 'localhost']), mailpitMailer(['url' => 'smtp://smtp.example.com'])] as $other) {
        MailConfig::use('main', ['main' => MailConfig::group($group, ['pit', 'inner']), 'inner' => MailConfig::group('failover', ['log', 'other']), 'pit' => mailpitMailer(), 'other' => $other], 'local');
        assertMailpitRefused('main');
    }
})->with(['failover', 'roundrobin']);

test('local でも、smtp を extend で差し替えていれば、ホストが mailpit でも断る', function () {
    MailConfig::use('smtp', ['smtp' => mailpitMailer()], 'local');
    Mail::extend('smtp', fn (): TransportInterface => new NullTransport);

    expect(fn () => Mail::mailer())->toThrow(OutboundMailBlockedException::class);
});

test('local と production のほかでは、ホストが mailpit でも断る', function (string $environment) {
    MailConfig::use('smtp', ['smtp' => mailpitMailer()], $environment);

    assertMailpitRefused('smtp');
})->with(['testing', 'staging', 'development', 'Local', 'local2']);

test('本番では、ホストが mailpit でも暗号化が必須のままで、切る設定も、見本の送信元と URL も断る', function () {
    MailConfig::use('smtp', ['smtp' => mailpitMailer()], trustsFake: false);
    expect(mailpitTransport()->isTlsRequired())->toBeTrue()
        ->and(mailpitTransport()->isAutoTls())->toBeTrue()
        ->and(app(MailSettings::class)->isMailpit())->toBeFalse();

    MailConfig::use('smtp', ['smtp' => mailpitMailer(['require_tls' => false])], url: 'http://localhost', from: 'hello@example.com', trustsFake: false);
    expect(mailpitTransport()->isTlsRequired())->toBeTrue()
        ->and(app(MailSettings::class)->refusals())->toHaveCount(4)->toContain(MailSettings::FROM_REFUSAL, MailSettings::LOCALHOST_REFUSAL, MailSettings::HTTPS_REFUSAL);
});

test('local の Mailpit へは、暗号化の無いまま1通渡り、tulpa:mail-test が、Mailpit の画面で見られると出す。デモの間は渡さない', function () {
    $server = FakeSmtpServer::start(encryption: 'none');
    MailConfig::use('smtp', ['smtp' => mailpitMailer()], 'local', 'http://localhost', 'hello@example.com');
    mailpitStream(mailpitTransport())->setHost('127.0.0.1')->setPort($server->port);

    $code = Artisan::call('tulpa:mail-test', ['email' => 'hanako@example.com']);
    $output = Artisan::output();
    expect($code)->toBe(0)
        ->and($output)->toContain('Mailpit へ渡しました')->toContain('外へ送っていません')
        ->and($output)->not->toContain('storage/logs')
        ->and(substr_count($server->received(), 'RCPT TO:<hanako@example.com>'))->toBe(1)
        ->and(quoted_printable_decode($server->received()))->toContain(MailTestCommand::BODY);

    (new DemoRun)->forceFill(['id' => 1, 'owner_user_id' => 1, 'run_key' => 'k', 'initial_counts' => [], 'started_at' => now()])->save();

    expect(Artisan::call('tulpa:mail-test', ['email' => 'hanako@example.com']))->toBe(1)
        ->and(Artisan::output())->toContain(DemoMode::SENDING_REFUSAL)
        ->and(fn () => Mail::raw('試し', fn (Message $message) => $message->to('hanako@example.com')))->toThrow(OutboundMailBlockedException::class, DemoMode::SENDING_REFUSAL)
        ->and(substr_count($server->received(), 'RCPT TO:'))->toBe(1);
});

test('compose.yaml の mailpit は、版を固定し、画面だけをホストへ公開し、外へ転送する設定を持たず、アプリの起動の条件にしない', function () {
    /** @var array{services: array<string, array<string, mixed>>} $compose */
    $compose = Yaml::parseFile(base_path('compose.yaml'));
    $mailpit = $compose['services']['mailpit'];

    expect($mailpit['image'])->toMatch('/\Aaxllent\/mailpit:v\d+\.\d+\.\d+\z/')
        // SMTP（1025）は公開しない
        ->and($mailpit['ports'])->toBe(['${FORWARD_MAILPIT_DASHBOARD_PORT:-0}:8025'])
        // 転送（relay・forward）は、環境変数・起動の引数・設定のファイルのどれかで入れる
        ->and(array_keys($mailpit))->toEqualCanonicalizing(['image', 'ports', 'networks'])
        ->and($compose['services']['laravel.test']['depends_on'])->toBe(['mysql']);
});
