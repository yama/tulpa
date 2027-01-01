<?php

use App\Actions\ResetDemo;
use App\Actions\StartDemo;
use App\Exceptions\MailSendFailedException;
use App\Exceptions\OutboundMailBlockedException;
use App\Mail\FailureNoticeMail;
use App\Models\User;
use App\Services\FailureDetails;
use App\Services\FailureNotices;
use App\Services\FailureNoticeSender;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Events\CacheEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Illuminate\View\ViewException;
use Livewire\Livewire;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\DemoData;
use Tests\Support\EnvValues;
use Tests\Support\FakeSmtpServer;
use Tests\Support\MailConfig;
use Tests\Support\ReceivedMails;
use Tests\Support\RepositoryFiles;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// 予期しないエラーが起きると、オーナーへメールが届く（ExecPlan 041 U2。access-control-and-roles.md「6.22」、open-questions.md「2.29」）。
// 送信先は、Mail::fake() か 127.0.0.1 の偽の送信サーバーだけ。Mail::fake() の間も、送れる設定かの判定は本物

uses(RefreshDatabase::class);

const FAILURE_OWNER = 'takahashi@example.net';

/** 例外の文・URL・引数に入れて、知らせとログのどこにも出ないことを見る値 */
const FAILURE_SECRET = '山田 花子 hanako@example.com';

beforeEach(function () {
    failureAt('10:00:00');
    // ログは null へ送る。書かれた行は MessageLogged で数える
    config(['app.debug' => false, 'app.name' => '架空エージェント', 'failure_notice.address' => null, 'logging.default' => 'null', 'cache.default' => 'array']);
    Cache::flush();
    Mail::fake();
    MailConfig::use('smtp');
    User::factory()->owner()->createOne(['name' => '高橋 一郎', 'email' => FAILURE_OWNER]);
});

function failureAt(string $time): void
{
    travelTo(CarbonImmutable::parse("2027-02-12 {$time}", 'Asia/Tokyo'));
}

/**
 * 本物の送り方で、偽の送信サーバーへつなぐ
 *
 * @param  array<string, mixed>  $smtp  送信の設定に足すもの
 */
function failureServer(string $mode = 'accept', string $certificate = 'trusted', array $smtp = []): FakeSmtpServer
{
    /** @var 'accept'|'reject'|'silent'|'hang-first' $mode */
    /** @var 'trusted'|'untrusted' $certificate */
    $server = FakeSmtpServer::start($mode, certificate: $certificate);
    app()->forgetInstance('mail.manager');
    Mail::clearResolvedInstance('mail.manager');
    MailConfig::use('smtp', ['smtp' => [...MailConfig::smtp($server->port), ...$smtp]]);

    return $server;
}

/**
 * /extra を開くと $action が動くようにする
 */
function failureRoute(Closure $action, string $uri = '/extra'): void
{
    Route::get($uri, $action)->middleware('web');
}

/**
 * /extra を開き、500 の画面になることを見る
 *
 * @return TestResponse<Response>
 */
function failureOpen(string $uri = '/extra'): TestResponse
{
    return get($uri)->assertStatus(500)->assertSee('<title>サーバーのエラー</title>', false);
}

/**
 * 500 の画面の中身。開くたびに変わる CSRF の値は除く
 */
function failureScreen(): string
{
    // Livewire は、同じプロセスの2つ目の画面に自分の CSS を出さない。別々の要求と同じ状態に戻す
    Livewire::flushState();

    return (string) preg_replace('/data-csrf="[^"]*"/', '', (string) failureOpen()->getContent());
}

/**
 * この後に書かれるログの行。中身は「例外の文か、ログの文と値」
 *
 * @return ArrayObject<int, string>
 */
function failureLogs(): ArrayObject
{
    /** @var ArrayObject<int, string> $lines */
    $lines = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($lines): void {
        $context = $event->context;
        $exception = $context['exception'] ?? null;
        $lines[] = "{$event->level}: {$event->message} ".($exception instanceof Throwable ? '例外 '.$exception::class : json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    });

    return $lines;
}

/**
 * Mail::fake() が受け取った知らせの宛先
 *
 * @return list<string>
 */
function failureRecipients(): array
{
    $recipients = [];
    foreach (Mail::sent(FailureNoticeMail::class) as $mail) {
        $recipients[] = $mail instanceof FailureNoticeMail ? collect($mail->to)->pluck('address')->implode(',') : '';
    }

    return $recipients;
}

function failureText(): string
{
    $mail = Mail::sent(FailureNoticeMail::class)->last();

    return $mail instanceof FailureNoticeMail ? $mail->render() : '';
}

/**
 * 端末から打ったのと同じに、コマンドを動かす。終了コードと、端末に出た文を返す
 *
 * @param  list<string>  $arguments
 * @return array{int, string}
 */
function failureCommand(array $arguments): array
{
    $saved = $_SERVER['argv'] ?? [];
    $_SERVER['argv'] = ['artisan', ...$arguments];
    try {
        $kernel = app(ConsoleKernel::class);
        $input = new ArgvInput;
        $output = new BufferedOutput;
        $status = $kernel->handle($input, $output);
        $kernel->terminate($input, $status);

        return [$status, $output->fetch()];
    } finally {
        $_SERVER['argv'] = $saved;
    }
}

test('[041 U2] エラーになると、いつもの 500 の画面とログのほかに、オーナーへ1通届く', function () {
    $server = failureServer();
    $line = __LINE__ + 1;
    failureRoute(fn () => throw new RuntimeException(FAILURE_SECRET), '/extra/{number}');
    actingAs(User::factory()->engineer()->createOne());
    $logs = failureLogs();

    failureOpen('/extra/123');

    $mails = ReceivedMails::of($server);
    expect($mails)->toHaveCount(1)
        ->and($logs->getArrayCopy())->toBe(['error: '.FAILURE_SECRET.' 例外 RuntimeException'])
        ->and($mails[0]->headers)->toContain('To: '.FAILURE_OWNER)
        ->and($mails[0]->subject)->toBe('エラーが起きました')
        ->and(trim($mails[0]->body))->toBe(<<<TEXT
            架空エージェント で、エラーが起きました。

            日時: 2027-02-12 10:00:00
            エラーの種類: RuntimeException
            場所: tests/Feature/FailureNoticeTest.php:{$line}
            動いていた処理: 画面 /extra/{number}

            くわしい内容は、サーバーのログにあります。storage/logs の laravel-2027-02-12.log を開き、上の日時の行を見てください。このファイルが無ければ、laravel.log を見てください。

            同じエラーが続いても、知らせは1時間に1通だけです。起きた回数も、ログで分かります。
            TEXT);
});

test('[041 U2] リンクの画面で DB のエラーが起きても、氏名・メールアドレス・リンクの値・SQL・例外の文・絶対パスは、どこにも無い', function (string $path, string $shape) {
    $server = failureServer();
    Event::listen(RouteMatched::class, fn () => DB::select('select * from no_such_table where written_by = ?', [FAILURE_SECRET]));
    $token = str_repeat('himitsu', 9);

    $response = failureOpen(str_replace('{token}', $token, $path).'?email=hanako@example.com');

    expect($response->exception)->toBeInstanceOf(QueryException::class)
        ->and($response->exception?->getMessage())->toContain(FAILURE_SECRET);
    $mails = ReceivedMails::of($server);
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->body)->toContain("動いていた処理: 画面 {$shape}\n")
        ->and($mails[0]->body)->toContain("エラーの種類: Illuminate\\Database\\QueryException\n元のエラー: PDOException\n")
        ->and(substr_count($mails[0]->all(), 'takahashi'))->toBe(1)
        ->and($mails[0]->headers)->toMatch('/^To: '.preg_quote(FAILURE_OWNER).'\s*$/m');
    foreach (['山田', '花子', '高橋', 'hanako', 'himitsu', 'no_such_table', 'written_by', 'select', 'SQLSTATE', base_path(), 'tulpa.example.net/', '127.0.0.1'] as $hidden) {
        // 接続した側の名前と番号は、メールのヘッダーに付かないことも見る
        expect($mails[0]->all())->not->toContain($hidden);
    }
})->with([
    '招待' => ['/invitations/{token}', '/invitations/{token}'],
    'パスワードの再設定' => ['/reset-password/{token}', '/reset-password/{token}'],
    '面談の補足' => ['/interview-supplements/{token}', '/interview-supplements/{token}'],
]);

test('[041 U2] 控える処理そのものが失敗しても、元の例外がログに残り、500 の画面が出る', function () {
    app()->bind(FailureNotices::class, fn () => throw new LogicException(FAILURE_SECRET));
    failureRoute(fn () => throw new RuntimeException('元のエラー'));
    $logs = failureLogs();

    failureOpen();

    expect($logs->getArrayCopy())->toBe(['error: エラーの知らせのための記録に失敗した {"exception":"LogicException"}', 'error: 元のエラー 例外 RuntimeException'])
        ->and(failureRecipients())->toBe([]);
});

test('[041 U2] 名前の無いクラスの例外でも、絶対パスが出ない', function () {
    failureRoute(fn () => throw new class(FAILURE_SECRET) extends RuntimeException {});

    failureOpen();

    expect(failureText())->toContain("エラーの種類: RuntimeException@anonymous\n")
        ->and(failureText())->not->toContain(base_path());
});

test('[041 U2] Tulpa の外のファイルで起きた例外は、呼んだ Tulpa のファイルか、外であることだけを書く', function () {
    $outside = tempnam(sys_get_temp_dir(), 'tulpa-outside-');
    file_put_contents((string) $outside, '<?php return fn () => throw new RuntimeException("外の例外");');
    try {
        $broken = require $outside;
        expect($broken)->toBeInstanceOf(Closure::class);
        $line = __LINE__ + 1;
        failureRoute(fn () => $broken instanceof Closure ? $broken() : null);

        failureOpen();

        expect(failureText())->toContain("場所: tests/Feature/FailureNoticeTest.php:{$line}\n")
            ->and(failureText())->not->toContain('tulpa-outside-');

        // 呼び出しの記録にも Tulpa のファイルが無いとき
        $exception = new RuntimeException('外の例外');
        (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, $outside);
        (new ReflectionProperty(Exception::class, 'trace'))->setValue($exception, []);
        expect(FailureDetails::of($exception, null)->place)->toBe('Tulpa の外のファイル');
    } finally {
        unlink((string) $outside);
    }
});

test('[041 U2] vendor/ の中だけのエラーは、入口のファイルを、それも無ければ発生場所を書く', function () {
    $exception = new RuntimeException('部品の例外');
    (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, base_path('vendor/laravel/framework/src/Foo.php'));
    (new ReflectionProperty(Exception::class, 'line'))->setValue($exception, 7);
    $trace = new ReflectionProperty(Exception::class, 'trace');

    $trace->setValue($exception, []);
    expect(FailureDetails::of($exception, null)->place)->toBe('vendor/laravel/framework/src/Foo.php:7');
    $trace->setValue($exception, [['function' => 'a'], ['file' => base_path('artisan'), 'line' => 16, 'function' => 'b']]);
    expect(FailureDetails::of($exception, null)->place)->toBe('artisan:16');
});

test('[041 U2] 画面の部品の中の例外では、元の例外のクラス名も出て、場所は部品の中になる', function (string $code, string $causes) {
    failureRoute(fn () => Blade::render("<p>@php({$code})</p>"));

    $response = failureOpen();

    expect($response->exception)->toBeInstanceOf(ViewException::class)
        ->and(failureText())->toContain("エラーの種類: Illuminate\\View\\ViewException\n元のエラー: {$causes}\n場所: storage/framework/views/")
        ->and(failureText())->not->toContain(base_path())
        ->and(failureText())->not->toContain('hanako');
})->with([
    '部品が投げた例外' => ['throw new DomainException("'.FAILURE_SECRET.'")', 'DomainException'],
    'vendor/ の中で起きた DB のエラー' => ['Illuminate\Support\Facades\DB::select("select * from no_such_table where a = ?", ["'.FAILURE_SECRET.'"])', 'Illuminate\Database\QueryException、PDOException'],
]);

test('[041 U2] 元の例外がいくつつながっていても、書くのは初めの5個まで。切ったときは「ほか」と書く', function (int $count, string $causes) {
    $exception = new DomainException('いちばん元');
    foreach (range(1, $count) as $number) {
        $exception = new RuntimeException("{$number}", previous: $exception);
    }
    failureRoute(fn () => throw $exception);

    failureOpen();

    expect(failureText())->toContain("元のエラー: {$causes}\n");
})->with([
    'ちょうど5個' => [5, 'RuntimeException、RuntimeException、RuntimeException、RuntimeException、DomainException'],
    '300個' => [300, 'RuntimeException、RuntimeException、RuntimeException、RuntimeException、RuntimeException、ほか'],
]);

test('[041 U2] コマンドのエラーでも届き、出るのはコマンドの名前だけ。終了コードと端末の表示は変わらない', function () {
    Artisan::command('extra:broken {address}', fn () => throw new RuntimeException('コマンドのエラー'));
    config(['failure_notice.address' => 'off']);
    $silent = failureCommand(['extra:broken', 'hanako@example.com']);
    expect(failureRecipients())->toBe([]);
    config(['failure_notice.address' => null]);

    $noticed = failureCommand(['extra:broken', 'hanako@example.com']);

    expect(failureRecipients())->toBe([FAILURE_OWNER])
        ->and(failureText())->toContain("動いていた処理: コマンド extra:broken\n")
        ->and(failureText())->not->toContain('hanako')
        ->and($noticed)->toBe($silent)
        ->and($noticed[0])->toBe(1)
        ->and($noticed[1])->toContain('コマンドのエラー');

    // 短く打った名前は、打った文字を書かない
    failureAt('11:00:00');
    failureCommand(['extra:bro', 'hanako@example.com']);
    expect(failureRecipients())->toHaveCount(2)
        ->and(failureText())->toContain("動いていた処理: コマンド（名前は分からない）\n")
        ->and(failureText())->not->toContain('extra:bro');
});

test('[041 U2] 定期のコマンドが失敗の終了コードを返すと、schedule:run から届く', function () {
    // 面談のリマインダー（15分ごと）を動かさない時刻にする
    failureAt('10:01:00');
    app(Schedule::class)->exec('exit 3')->everyMinute();

    failureCommand(['schedule:run']);

    expect(failureRecipients())->toBe([FAILURE_OWNER])
        ->and(failureText())->toContain("エラーの種類: Exception\n")
        ->and(failureText())->toContain("動いていた処理: コマンド schedule:run\n");
});

test('[041 U2] 利用者の側の誤り・未ログイン・端末の打ち間違いでは、届かない', function () {
    foreach ([404, 403, 429, 503] as $status) {
        failureRoute(fn () => abort($status), "/extra/{$status}");
        get("/extra/{$status}")->assertStatus($status);
    }
    failureRoute(fn () => throw new TokenMismatchException, '/extra/419');
    get('/extra/419')->assertStatus(419);
    failureRoute(fn () => throw ValidationException::withMessages(['name' => '誤り']), '/extra/422');
    get('/extra/422', ['Accept' => 'application/json'])->assertStatus(422);
    get('/engineer')->assertRedirect();
    expect(failureCommand(['tulpa:no-such-command'])[0])->toBe(1)
        ->and(failureCommand(['list', '--no-such-option'])[0])->toBe(1)
        ->and(failureRecipients())->toBe([]);

    // 同じ設定のまま、予期しないエラーなら届く
    failureRoute(fn () => throw new RuntimeException('エラー'));
    failureOpen();
    expect(failureRecipients())->toHaveCount(1);
});

test('[041 U2] 同じエラーは1時間に1通。1時間たってから起きると、もう1通届く', function () {
    failureRoute(fn () => throw new RuntimeException('エラー'));

    foreach (range(1, 10) as $time) {
        failureOpen();
    }
    failureAt('10:59:59');
    failureOpen();
    expect(failureRecipients())->toHaveCount(1);

    failureAt('11:00:00');
    failureOpen();
    expect(failureRecipients())->toHaveCount(2);
});

test('[041 U2] 場所の違うエラーが6種類起きると、1時間に5通で止まる', function () {
    $actions = [
        fn () => throw new RuntimeException('1'),
        fn () => throw new RuntimeException('2'),
        fn () => throw new RuntimeException('3'),
        fn () => throw new RuntimeException('4'),
        fn () => throw new RuntimeException('5'),
        fn () => throw new RuntimeException('6'),
    ];
    foreach ($actions as $number => $action) {
        failureRoute($action, "/extra/{$number}");
        failureOpen("/extra/{$number}");
    }
    expect(failureRecipients())->toHaveCount(5);

    // 知らせなかった6つ目は、枠が空けば届く
    failureAt('11:00:00');
    failureOpen('/extra/5');
    expect(failureRecipients())->toHaveCount(6);
});

test('[041 U2] 別々の場所で起きた DB のエラーは、別の障害として2通になる', function () {
    failureRoute(fn () => DB::select('select * from no_such_table'), '/extra/first');
    failureRoute(fn () => DB::select('select * from no_such_table'), '/extra/second');

    failureOpen('/extra/first');
    failureOpen('/extra/second');

    expect(failureRecipients())->toHaveCount(2);
});

test('[041 U2] オーナーが2人なら1人に1通ずつ届き、互いのアドレスは見えない。ほかの人には届かない', function () {
    User::factory()->owner()->createOne(['email' => 'suzuki@example.net']);
    User::factory()->agent()->createOne();
    User::factory()->engineer()->createOne();
    User::factory()->clientContact()->createOne();
    $server = failureServer();
    failureRoute(fn () => throw new RuntimeException('エラー'));

    failureOpen();

    $mails = ReceivedMails::of($server);
    preg_match_all('/^RCPT TO:<([^>]+)>/m', $server->received(), $recipients);
    expect($recipients[1])->toBe([FAILURE_OWNER, 'suzuki@example.net'])
        ->and($mails)->toHaveCount(2)
        ->and($mails[0]->all())->toContain('takahashi')
        ->and($mails[0]->all())->not->toContain('suzuki')
        ->and($mails[1]->all())->toContain('suzuki')
        ->and($mails[1]->all())->not->toContain('takahashi');
});

test('[041 U2] 1人目への送信が失敗しても、2人目に届く', function () {
    User::factory()->owner()->createOne(['email' => 'suzuki@example.net']);
    $server = failureServer('hang-first', smtp: ['timeout' => 1]);
    failureRoute(fn () => throw new RuntimeException('エラー'));
    $logs = failureLogs();

    failureOpen();

    $mails = ReceivedMails::of($server);
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->headers)->toContain('To: suzuki@example.net')
        ->and($logs)->toHaveCount(2);
});

test('[041 U2] 宛先は .env の1項目で変えられ、止められる', function (mixed $value, array $recipients) {
    config(['failure_notice.address' => $value]);
    failureRoute(fn () => throw new RuntimeException('エラー'));
    $logs = failureLogs();

    failureOpen();

    expect(failureRecipients())->toBe($recipients)
        ->and(failureText())->not->toContain('FAILURE_NOTICE_ADDRESS')
        ->and($logs)->toHaveCount(1);
})->with([
    '項目が無い' => [null, [FAILURE_OWNER]],
    '空' => ['', [FAILURE_OWNER]],
    '空白だけ' => ['  ', [FAILURE_OWNER]],
    'メールアドレス' => ['ops@example.net', ['ops@example.net']],
    'off' => ['off', []],
    '大文字の OFF' => ['OFF', []],
]);

test('[041 U2] 宛先の形が違えば、オーナーに届き、形が違うことが本文とログに出る。値は出ない', function (mixed $value, string $part) {
    config(['failure_notice.address' => $value]);
    failureRoute(fn () => throw new RuntimeException('エラー'));
    $logs = failureLogs();

    failureOpen();
    // 間引いたときは、警告も出さない
    failureOpen();

    expect(failureRecipients())->toBe([FAILURE_OWNER])
        ->and(failureText())->toContain('FAILURE_NOTICE_ADDRESS の形が違う')
        ->and(failureText())->not->toContain($part)
        ->and($logs->getArrayCopy())->toBe([
            'error: エラー 例外 RuntimeException',
            'warning: FAILURE_NOTICE_ADDRESS の形が違うので、エラーの知らせをオーナーへ送る []',
            'error: エラー 例外 RuntimeException',
        ]);
})->with([
    '@ の後が足りない' => ['ops@example', 'ops@example'],
    '2つ並べた' => ['ops@example.net,sub@example.net', 'ops@example.net'],
    '真偽値になる語（false）' => [false, 'bool'],
]);

test('[041 U2] .env の FAILURE_NOTICE_ADDRESS を設定が読み、.env.example では空', function () {
    $read = fn (?string $value): mixed => EnvValues::during(['FAILURE_NOTICE_ADDRESS' => $value], fn (): mixed => require config_path('failure_notice.php'));

    expect($read('ops@example.net'))->toBe(['address' => 'ops@example.net'])
        ->and($read(''))->toBe(['address' => ''])
        ->and($read(null))->toBe(['address' => null]);
    expect(RepositoryFiles::contents('.env.example'))->toContain("\nFAILURE_NOTICE_ADDRESS=\n");
});

test('[041 U2] 送信サーバーへ送れなくても、画面と元のログは変わらず、ログに値の無い1行だけが増える。次の同じエラーではつながない', function (string $mode, string $certificate) {
    $server = failureServer($mode, $certificate, ['timeout' => 1]);
    failureRoute(fn () => throw new RuntimeException('エラー'));
    config(['failure_notice.address' => 'off']);
    $silent = failureScreen();
    expect($server->received())->toBe('');
    config(['failure_notice.address' => null]);
    $logs = failureLogs();

    expect(failureScreen())->toBe($silent);

    $connected = substr_count($server->received(), "接続\n");
    expect($connected)->toBe(1)
        ->and($logs)->toHaveCount(2)
        ->and($logs[0])->toBe('error: エラー 例外 RuntimeException')
        ->and($logs[1])->toMatch('/\Aerror: エラーの知らせを送れなかった \{"exception":"Symfony(\\\\\\\\\w+)+"\}\z/');
    failureOpen();
    expect(substr_count($server->received(), "接続\n"))->toBe(1)
        ->and($logs)->toHaveCount(3);
})->with([
    '応答しない' => ['silent', 'trusted'],
    '断る' => ['reject', 'trusted'],
    '証明書が正しくない' => ['accept', 'untrusted'],
]);

test('[041 U2] 送れなかったことをログに書けなくても、画面は変わらない', function () {
    failureServer('reject');
    failureRoute(fn () => throw new RuntimeException('エラー'));
    $isTried = false;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$isTried): void {
        if (str_starts_with($event->message, 'エラーの知らせ')) {
            $isTried = true;
            throw new RuntimeException('ログを書けない');
        }
    });

    failureOpen();

    expect($isTried)->toBeTrue();
});

test('[041 U2] 知らせを送っている間に報告された例外は、知らせない', function () {
    Mail::swap(app('mail.manager'));
    $server = failureServer();
    failureRoute(fn () => throw new RuntimeException('エラー'));
    Event::listen(MessageSending::class, fn () => report(new LogicException('送る途中の例外')));
    $logs = failureLogs();

    failureOpen();
    failureRoute(fn () => 'ok', '/extra/ok');
    get('/extra/ok')->assertOk();

    expect(ReceivedMails::of($server))->toHaveCount(1)
        ->and($logs->getArrayCopy())->toContain('error: 送る途中の例外 例外 LogicException');
});

test('[041 U2] メールの送信の失敗を report() しても、届かない', function () {
    failureRoute(function () {
        try {
            MailSendFailedException::guard(fn () => throw new TransportException('550 '.FAILURE_SECRET));
        } catch (MailSendFailedException $exception) {
            report($exception);
        }
        report(new OutboundMailBlockedException);
        report(new TransportException('つながらない'));

        return 'ok';
    });
    $logs = failureLogs();

    get('/extra')->assertOk();

    expect($logs)->toHaveCount(3)
        ->and(failureRecipients())->toBe([]);
});

test('[041 U2] 送れない設定の本番では届かず、ログも増えない。直した直後の同じエラーは届く', function (string $mailer, array $smtp, string $from) {
    /** @var array<string, mixed> $smtp */
    MailConfig::use($mailer, ['smtp' => [...MailConfig::smtp(1), ...$smtp]], from: $from);
    failureRoute(fn () => throw new RuntimeException('エラー'));
    $logs = failureLogs();

    failureOpen();

    expect(failureRecipients())->toBe([])
        ->and($logs)->toHaveCount(1)
        ->and(Cache::has(FailureNoticeSender::CACHE_KEY))->toBeFalse();

    MailConfig::use('smtp');
    failureOpen();
    expect(failureRecipients())->toBe([FAILURE_OWNER]);
})->with([
    'メールを設定していない' => ['log', [], 'noreply@tulpa.example.net'],
    '暗号化を切った' => ['smtp', ['require_tls' => false], 'noreply@tulpa.example.net'],
    '送信元が見本のまま' => ['smtp', [], 'hello@example.com'],
]);

test('[041 U2] 本番以外では、どの設定でも送らず、キャッシュも使わない', function (string $environment, string $mailer) {
    MailConfig::use($mailer, environment: $environment);
    $keys = [];
    Event::listen('Illuminate\Cache\Events\*', function (string $name, array $events) use (&$keys): void {
        foreach ($events as $event) {
            $keys[] = $event instanceof CacheEvent ? $event->key : '';
        }
    });
    failureRoute(fn () => throw new RuntimeException('エラー'));
    $logs = failureLogs();

    failureOpen();

    expect(failureRecipients())->toBe([])
        ->and($keys)->not->toContain(FailureNoticeSender::CACHE_KEY)
        ->and($logs)->toHaveCount(1);

    // 同じ見方で、本番なら使ったことが分かる
    MailConfig::use('smtp');
    failureOpen();
    expect($keys)->toContain(FailureNoticeSender::CACHE_KEY);
})->with(['local', 'testing', 'staging'])->with(['log', 'array', 'smtp']);

test('[041 U2] デモの間は届かない。リセットした直後の同じエラーは、1通届く', function () {
    Storage::fake('local');
    $owner = User::query()->where('email', FAILURE_OWNER)->sole();
    app(StartDemo::class)->handle($owner);
    failureRoute(fn () => throw new RuntimeException('エラー'));

    failureOpen();
    expect(failureRecipients())->toBe([]);

    app(ResetDemo::class)->handle($owner, DemoData::seen($owner));
    failureOpen();
    expect(failureRecipients())->toBe([FAILURE_OWNER]);
});

test('[041 U2] DB が落ちているときは、画面と元のログはそのままで、メールは出ない', function (?string $address) {
    config(['failure_notice.address' => $address]);
    failureRoute(fn () => User::query()->count());
    $logs = failureLogs();
    $default = config()->string('database.default');
    config(['database.connections.stopped' => [...config()->array("database.connections.{$default}"), 'host' => '127.0.0.1', 'port' => '1'], 'database.default' => 'stopped']);
    try {
        failureOpen();
    } finally {
        config(['database.default' => $default]);
    }

    expect(failureRecipients())->toBe([])
        ->and($logs[0] ?? '')->toEndWith('例外 '.QueryException::class)
        ->and(implode("\n", $logs->getArrayCopy()))->not->toContain('エラーの知らせ')
        ->and(Cache::has(FailureNoticeSender::CACHE_KEY))->toBeFalse();
})->with(['オーナー宛て' => [null], '宛先を決めてある' => ['ops@example.net']]);

test('[041 U2] キャッシュに書けないときは、画面と元のログはそのままで、メールは出ない', function (array $store) {
    config(['cache.stores.broken' => $store, 'cache.default' => 'broken']);
    failureRoute(fn () => throw new RuntimeException('エラー'));
    $logs = failureLogs();

    failureOpen();

    expect(failureRecipients())->toBe([])
        ->and($logs)->toHaveCount(2)
        ->and($logs[0])->toBe('error: エラー 例外 RuntimeException')
        ->and($logs[1])->toStartWith('error: エラーの知らせを送れなかった {"exception":');
})->with([
    'ファイルを作れない' => [['driver' => 'file', 'path' => '/dev/null/cache']],
    '何も残さない' => [['driver' => 'null']],
]);

test('[041 U2] 送信サーバーとの通信は、応答ができた後に始まる。控えた分は、次の要求で送り直さない', function () {
    $server = failureServer();
    failureRoute(fn () => throw new RuntimeException('エラー'));
    failureRoute(fn () => 'ok', '/extra/ok');
    $kernel = app(HttpKernel::class);

    $request = Request::create('/extra');
    $response = $kernel->handle($request);
    Sleep::for(100)->milliseconds();
    expect($response->getStatusCode())->toBe(500)
        ->and($server->received())->toBe('');
    $kernel->terminate($request, $response);
    expect(ReceivedMails::of($server))->toHaveCount(1);

    // 回数の控えが無くても、2通目は出ない
    Cache::flush();
    $next = Request::create('/extra/ok');
    $kernel->terminate($next, $kernel->handle($next));
    expect(ReceivedMails::of($server))->toHaveCount(1);
});

test('[041 U2] 導入ガイドに、届く条件・届かない場合・宛先の変え方・止め方・ログの見方がある', function () {
    $installation = RepositoryFiles::contents('docs/setup/installation.md');
    $guide = explode("\n## ", explode("\n## エラーの知らせ\n", $installation)[1] ?? '')[0];
    $missing = explode("\n### ", explode("\n### 届かない場合\n", $guide)[1] ?? '')[0];

    foreach (['オーナー全員', '`APP_ENV=production`', '1時間に1通', '5回まで', '`FAILURE_NOTICE_ADDRESS=ops@example.net`', '`FAILURE_NOTICE_ADDRESS=off`', '`storage/logs`'] as $text) {
        expect($guide)->toContain($text);
    }
    foreach (['DB が止まっている', 'サイトごと止まっている', 'メモリ切れ', 'デモの間', '`tulpa:send-interview-reminders` を Cron へ直接登録していて', '失敗の終了コードを返した', 'コマンドそのものが予期しないエラーで止まったときは、直接登録でも届き'] as $text) {
        expect($missing)->toContain($text);
    }
    expect(explode("\n---\n", explode("\n### 使いたくなったら\n", $installation)[1] ?? '')[0])->toMatch('/\| 「エラーの知らせ」 \|/');
});
