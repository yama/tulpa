<?php

use App\Enums\UserRole;
use App\Http\Controllers\Auth\FirstOwnerController;
use App\Models\Invitation;
use App\Models\User;
use App\Services\FirstOwnerPassphrase;
use App\Services\FirstOwnerTurn;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AnsweringOutput;
use Tests\Support\FirstOwnerFile;
use Tests\Support\SessionClient;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travel;
use function Pest\Laravel\travelTo;

// 最初のオーナーを作る画面（ExecPlan 043 U1。access-control-and-roles.md「6.24」）。本当に同時に動かす場合は FirstOwnerRaceTest、
// 前の画面の入力は OldInputScreenTest、ブラウザの「戻る」は tests/Browser/FirstOwnerJourneyTest.php が見る

uses(RefreshDatabase::class);

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Tokyo')));

/** 14文字 */
const FIRST_OWNER_PASSWORD = 'himitsu-kotoba';

const FIRST_OWNER_INPUT = ['name' => '高橋 花子', 'email' => 'takahashi@example.net', 'password' => FIRST_OWNER_PASSWORD, 'password_confirmation' => FIRST_OWNER_PASSWORD];

/** フォームが出ているか */
const FIRST_OWNER_FIELD = 'name="passphrase"';

function firstOwnerEnvironment(string $environment, string $url): void
{
    app()->detectEnvironment(fn (): string => $environment);
    config(['app.url' => $url, 'app.debug' => false]);
}

/**
 * 画面から送る。本番では CSRF の検査が働くので、ブラウザと同じく、開いた画面の印を付ける
 *
 * @param  array<string, mixed>  $input
 * @return TestResponse<Response>
 */
function firstOwnerSend(SessionClient $client, array $input, string $opened = '/first-owner'): TestResponse
{
    preg_match('/name="_token" value="([^"]+)"/', (string) $client->get($opened)->getContent(), $token);

    return $client->post('/first-owner', ['_token' => $token[1] ?? '', ...$input]);
}

/**
 * この後に書かれるログ（文と添えた値）
 *
 * @return ArrayObject<int, string>
 */
function firstOwnerLogs(): ArrayObject
{
    /** @var ArrayObject<int, string> $logs */
    $logs = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($logs): void {
        $logs->append($event->message.' '.json_encode($event->context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    });

    return $logs;
}

function firstOwnerByCommand(string $email = 'takahashi@example.net'): int
{
    $output = new AnsweringOutput(['高橋 花子', $email, FIRST_OWNER_PASSWORD, FIRST_OWNER_PASSWORD]);

    return app(ConsoleKernel::class)->handle(new ArrayInput(['command' => 'tulpa:create-owner']), $output);
}

// ---- 作る

test('画面を開き、ファイルの合言葉を写して送ると、オーナーが1人でき、ファイルが消え、ログイン画面から自分で入れる', function (string $environment, string $url, bool $hasAgent) {
    if ($hasAgent) {
        User::factory()->agent()->createOne();
    }
    firstOwnerEnvironment($environment, $url);
    $client = new SessionClient;

    $client->get('/first-owner')->assertOk()->assertSee(FIRST_OWNER_FIELD, false)->assertHeader('Cache-Control', 'no-store, private');
    expect(FirstOwnerFile::names())->toBe([basename(FirstOwnerPassphrase::PATH)]);
    firstOwnerSend($client, [...FIRST_OWNER_INPUT, 'passphrase' => FirstOwnerFile::value()])->assertRedirect('/login');

    $owner = User::query()->where('role', UserRole::Owner)->sole();
    expect([$owner->name, $owner->email, Hash::check(FIRST_OWNER_PASSWORD, $owner->password)])->toBe(['高橋 花子', 'takahashi@example.net', true])
        ->and($client->isAuthenticated())->toBeFalse()
        ->and(FirstOwnerFile::names())->toBe([]);
    $login = $client->get('/login')->assertOk()->assertSee(FirstOwnerController::CREATED)->assertDontSee('/first-owner');
    preg_match('/name="_token" value="([^"]+)"/', (string) $login->getContent(), $token);
    $client->post('/login', ['_token' => $token[1] ?? '', 'email' => 'takahashi@example.net', 'password' => FIRST_OWNER_PASSWORD])->assertRedirect('/');
    expect($client->isAuthenticated())->toBeTrue();
})->with([
    '本番' => ['production', 'https://tulpa.example.net', false],
    '本番で、エージェントだけがいる' => ['production', 'https://tulpa.example.net', true],
    '開発環境の http://localhost' => ['local', 'http://localhost', false],
]);

test('オーナーがいれば、開いても、残っていたファイルの正しい値を送っても、存在しない URL と同じ 404 で、何も変わらない', function (bool $hasFile) {
    config(['app.debug' => false]);
    User::factory()->owner()->createOne();
    $hasFile && FirstOwnerFile::put();
    $names = FirstOwnerFile::names();
    // 画面ごとに変わる CSRF の印は除く
    $body = fn (TestResponse $response): string => (string) preg_replace('/data-csrf="[^"]*"/', '', (string) $response->assertNotFound()->getContent());
    $missing = $body(get('/no-such-page'));

    Livewire::flushState();
    expect($body(get('/first-owner')))->toBe($missing);
    Livewire::flushState();
    expect($body(post('/first-owner', [...FIRST_OWNER_INPUT, 'passphrase' => FirstOwnerFile::VALUE])))->toBe($missing)
        ->and(User::query()->count())->toBe(1)
        ->and(FirstOwnerFile::names())->toBe($names);
})->with(['ファイルが無い' => [false], 'ファイルが残っている' => [true]]);

test('合言葉が違うか空なら、合言葉の誤りだけが出て、ユーザーは増えず、ファイルは変わらない', function (array $input) {
    /** @var array<string, mixed> $input */
    FirstOwnerFile::put();
    $before = File::get(FirstOwnerFile::path());
    $client = new SessionClient;

    $client->post('/first-owner', [...FIRST_OWNER_INPUT, 'password' => 'short', 'email' => 'x', ...$input])->assertRedirect('/first-owner');
    $page = $client->get('/first-owner')->assertOk()->assertSee(FirstOwnerController::WRONG_PASSPHRASE);

    expect(substr_count((string) $page->getContent(), 'role="alert"'))->toBe(1)
        ->and(User::query()->count())->toBe(0)
        ->and(File::get(FirstOwnerFile::path()))->toBe($before);
})->with([
    '違う' => [['passphrase' => str_repeat('x', 40)]],
    '最後の1文字が足りない' => [['passphrase' => substr(FirstOwnerFile::VALUE, 0, -1)]],
    '大文字と小文字が違う' => [['passphrase' => strtoupper(FirstOwnerFile::VALUE)]],
    '空' => [['passphrase' => '']],
    '空白だけ' => [['passphrase' => '  ']],
    '欄が無い' => [[]],
    '配列' => [['passphrase' => [FirstOwnerFile::VALUE]]],
]);

test('ファイルが無いときは、何を送っても作らない', function (string $passphrase) {
    post('/first-owner', [...FIRST_OWNER_INPUT, 'passphrase' => $passphrase])->assertRedirect('/first-owner');

    expect(User::query()->count())->toBe(0)->and(FirstOwnerFile::names())->toBe([]);
})->with(['空' => [''], '値' => [FirstOwnerFile::VALUE]]);

test('合言葉の前後に空白か改行が付いていても作れる', function (string $before, string $after) {
    FirstOwnerFile::put();

    post('/first-owner', [...FIRST_OWNER_INPUT, 'passphrase' => $before.FirstOwnerFile::VALUE.$after])->assertRedirect('/login');

    expect(User::query()->sole()->role)->toBe(UserRole::Owner);
})->with(['空白' => ['  ', ' '], '改行' => ['', "\r\n"], '全角の空白' => ['', '　']]);

test('合言葉が合っていて、ほかの入力に誤りがあると、誤りが出て、名前とメールアドレスだけが欄に戻る。合言葉はセッションにも残らない', function (array $input, string $message) {
    /** @var array<string, string> $input */
    User::factory()->agent()->createOne(['email' => 'used@example.net']);
    FirstOwnerFile::put();
    $client = new SessionClient;
    $sent = [...FIRST_OWNER_INPUT, 'passphrase' => FirstOwnerFile::VALUE, ...$input];

    $client->post('/first-owner', $sent)->assertRedirect('/first-owner');
    $stored = $client->storedSession();
    $page = $client->get('/first-owner')->assertOk()->assertSee($message)
        ->assertSee('value="'.$sent['name'].'"', false)->assertSee('value="'.$sent['email'].'"', false)
        ->assertDontSee(FirstOwnerController::WRONG_PASSPHRASE);

    foreach ([(string) $page->getContent(), $stored] as $text) {
        expect($text)->not->toContain(FirstOwnerFile::VALUE);
        expect($text)->not->toContain($sent['password']);
    }
    expect(User::query()->count())->toBe(1)->and(FirstOwnerFile::value())->toBe(FirstOwnerFile::VALUE);
})->with([
    '確認と違う' => [['password_confirmation' => 'himitsu-kotobb'], 'パスワードが確認の入力と一致しません。'],
    '11文字' => [['password' => 'elevenchars', 'password_confirmation' => 'elevenchars'], 'パスワードは 12 文字以上で入力してください。'],
    '73バイト' => [['password' => str_repeat('p', 73), 'password_confirmation' => str_repeat('p', 73)], 'パスワードは 72 バイト以内で入力してください'],
    '全角のメールアドレス' => [['email' => 'takahashi＠example.net'], 'メールアドレスには、空白や全角の文字を含まない'],
    '使用中のメールアドレス' => [['email' => 'used@example.net'], 'そのメールアドレスは既に使われています。'],
]);

test('ログインしている人が開くと、自分の入口へ送られる', function () {
    actingAs(User::factory()->agent()->createOne());

    get('/first-owner')->assertRedirect('/');
    post('/first-owner', FIRST_OWNER_INPUT)->assertRedirect('/');
    expect(FirstOwnerFile::names())->toBe([]);
});

// ---- 合言葉のファイル

test('何回開いても値は変わらず、消して開き直すと別の値になる。値は32文字以上の英数字', function () {
    get('/first-owner')->assertOk();
    $first = FirstOwnerFile::value();
    $content = File::get(FirstOwnerFile::path());
    get('/first-owner')->assertOk();

    expect(File::get(FirstOwnerFile::path()))->toBe($content)->and($first)->toMatch('/\A[A-Za-z0-9]{32,}\z/');
    unlink(FirstOwnerFile::path());
    get('/first-owner')->assertOk();
    expect(FirstOwnerFile::value())->toMatch('/\A[A-Za-z0-9]{32,}\z/');
    expect(FirstOwnerFile::value())->not->toBe($first);
});

test('ファイルは storage/app の直下に 0600 で置かれ、受け取ったファイルのディスクの外で、Git に入らない。PHP として実行しても何も出ない', function () {
    $original = app()->storagePath();
    app()->useStoragePath(FirstOwnerFile::directory().'/storage');
    try {
        File::ensureDirectoryExists(storage_path('app'));
        (new FirstOwnerPassphrase)->prepare();
        $path = FirstOwnerFile::directory().'/'.FirstOwnerPassphrase::PATH;
        expect(is_file($path))->toBeTrue()->and(fileperms($path) & 0777)->toBe(0600);
    } finally {
        app()->useStoragePath($original);
    }

    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($path).' 2>&1', $output, $exitCode);
    expect([$output, $exitCode])->toBe([[], 0])
        ->and(dirname(FirstOwnerPassphrase::PATH))->toBe('storage/app')
        ->and(config('filesystems.disks.local.root'))->toBe(storage_path('app/private'))
        ->and(explode("\n", File::get(storage_path('app/.gitignore')))[0])->toBe('*');
});

test('ファイルから決めた形の値を読み取れなければ、フォームを出さず、空でもファイルの中身でも作らず、ファイルを書き換えない', function (string $content) {
    File::put(FirstOwnerFile::path(), $content);
    $assertRefused = fn () => get('/first-owner')->assertOk()->assertDontSee(FIRST_OWNER_FIELD, false)
        ->assertSee('から、合言葉を読み取れません。')->assertSee('そのファイルを消して、この画面を開き直してください。')->assertSee('書き込めるようにしてください。')->assertSee(FirstOwnerPassphrase::PATH);
    $assertRefused();

    foreach (['', $content, trim(str_replace(['<?php', '// 合言葉:'], '', $content)), FirstOwnerFile::VALUE] as $passphrase) {
        post('/first-owner', [...FIRST_OWNER_INPUT, 'passphrase' => $passphrase])->assertRedirect('/first-owner');
        $assertRefused();
    }
    expect(User::query()->count())->toBe(0)->and(File::get(FirstOwnerFile::path()))->toBe($content);

    unlink(FirstOwnerFile::path());
    get('/first-owner')->assertOk()->assertSee(FIRST_OWNER_FIELD, false);
})->with([
    '0バイト' => [''],
    '値の行が無い' => ["<?php\n"],
    '値が空' => ["<?php\n// 合言葉: \n"],
    '31文字' => ["<?php\n// 合言葉: ".substr(FirstOwnerFile::VALUE, 0, 31)."\n"],
    '英数字でない文字を含む' => ["<?php\n// 合言葉: ".substr(FirstOwnerFile::VALUE, 0, 35)."-abcd\n"],
    '行の途中で切れた' => ["<?php\n// 合言葉: ".substr(FirstOwnerFile::VALUE, 0, 35)],
    '値の行が2つ' => ["<?php\n// 合言葉: ".FirstOwnerFile::VALUE."\n// 合言葉: ".FirstOwnerFile::VALUE."\n"],
]);

test('32文字の値と、改行が CRLF に変わったファイルは読み取れる（上の拒否の境目）', function (string $content) {
    File::put(FirstOwnerFile::path(), $content);

    get('/first-owner')->assertOk()->assertSee(FIRST_OWNER_FIELD, false);
    post('/first-owner', [...FIRST_OWNER_INPUT, 'passphrase' => substr(FirstOwnerFile::VALUE, 0, 32)])->assertRedirect('/login');
})->with([
    '32文字' => ["<?php\n// 合言葉: ".substr(FirstOwnerFile::VALUE, 0, 32)."\n"],
    'CRLF' => ["<?php\r\n// 合言葉: ".substr(FirstOwnerFile::VALUE, 0, 32)."\r\n"],
]);

test('画面と応答のヘッダーに、合言葉の値もサーバーの絶対パスも出ず、ファイルの相対パスは出る', function (Closure $arrange) {
    FirstOwnerFile::put();
    $arrange();
    $response = get('/first-owner')->assertOk()->assertSee(FirstOwnerPassphrase::PATH);

    $shown = $response->getContent()."\n".$response->headers;
    expect($shown)->not->toContain(FirstOwnerFile::VALUE);
    // 前に文字の続く所は数えない。置き場所が /app だと、相対パス（storage/app/…）の途中と重なる
    expect($shown)->not->toMatch('#(?<![\w.-])'.preg_quote(base_path(), '#').'(?![\w-])#');
    expect($shown)->not->toContain(storage_path());
    expect($shown)->not->toContain(FirstOwnerFile::directory());
})->with([
    'フォーム' => [fn () => null],
    '合言葉の誤りの後' => [fn () => post('/first-owner', FIRST_OWNER_INPUT)],
    'ほかの誤りの後' => [fn () => post('/first-owner', ['passphrase' => FirstOwnerFile::VALUE])],
    '読み取れないファイル' => [fn () => File::append(FirstOwnerFile::path(), '// 合言葉: '.FirstOwnerFile::VALUE."\n")],
]);

test('コマンドで作ると、残っていた合言葉のファイルと、書きかけのファイルが消える', function () {
    FirstOwnerFile::put();
    File::put(FirstOwnerFile::directory().'/first-owner-passphrase.0123456789abcdef.tmp.php', '<?php');
    File::put(FirstOwnerFile::directory().'/other.php', '<?php');

    expect(firstOwnerByCommand())->toBe(0)->and(FirstOwnerFile::names())->toBe(['other.php']);
});

test('ファイルを消せなくても、オーナーはでき、ログイン画面へ送られ、消せなかったことが1行残る。その後の画面は 404', function () {
    FirstOwnerFile::put();
    $logs = firstOwnerLogs();

    FirstOwnerFile::withMode(0500, fn () => post('/first-owner', [...FIRST_OWNER_INPUT, 'passphrase' => FirstOwnerFile::VALUE])->assertRedirect('/login'));

    $failures = array_values(array_filter($logs->getArrayCopy(), fn (string $line): bool => str_contains($line, '合言葉のファイルを消せなかった')));
    expect($failures)->toHaveCount(1)
        ->and(implode("\n", $logs->getArrayCopy()))->not->toContain(FirstOwnerFile::VALUE);
    expect(User::query()->sole()->role)->toBe(UserRole::Owner)->and(FirstOwnerFile::value())->toBe(FirstOwnerFile::VALUE);
    get('/first-owner')->assertNotFound();
});

test('ファイルを書けなければ、フォームでなく案内が出て、送っても作らない。ログは、続けて開いても1時間に1行', function () {
    $logs = firstOwnerLogs();
    FirstOwnerFile::withMode(0500, function () use ($logs): void {
        for ($count = 0; $count < 10; $count++) {
            get('/first-owner')->assertOk()->assertDontSee(FIRST_OWNER_FIELD, false)
                ->assertSee('を作れません。')->assertSee('storage フォルダ')->assertSee('書き込めるようにしてください。')->assertDontSee('そのファイルを消して');
        }
        post('/first-owner', [...FIRST_OWNER_INPUT, 'passphrase' => ''])->assertRedirect('/first-owner');
        expect($logs)->toHaveCount(1)->and($logs[0])->toContain('合言葉のファイル（'.FirstOwnerPassphrase::PATH.'）を作れません。');

        travel(59)->minutes();
        get('/first-owner')->assertOk();
        expect($logs)->toHaveCount(1);
        travel(1)->minutes();
        get('/first-owner')->assertOk();
        expect($logs)->toHaveCount(2);
    });

    expect(User::query()->count())->toBe(0)->and(FirstOwnerFile::names())->toBe([]);
});

test('読み取れないファイルのログも、続けて開いて1時間に1行で、ファイルの中身は残らない', function () {
    File::put(FirstOwnerFile::path(), 'kowareta-nakami');
    $logs = firstOwnerLogs();
    get('/first-owner')->assertOk();
    get('/first-owner')->assertOk();

    expect($logs)->toHaveCount(1)->and($logs[0])->toContain('読み取れません。')->and($logs[0])->not->toContain('kowareta');
});

test('書けないときのログの間引きもできなければ、握らずに 500 のエラーの画面になる', function () {
    config(['app.debug' => false]);
    $limiter = Cache::store();
    Cache::shouldReceive('add')->andThrow(new RuntimeException('控えを置けない'));
    Cache::shouldReceive('driver')->andReturn($limiter);
    Cache::shouldReceive('store')->andReturn($limiter);

    FirstOwnerFile::withMode(0500, fn () => get('/first-owner')->assertStatus(500)->assertSee('サーバーのエラー')->assertDontSee(FIRST_OWNER_FIELD, false));
});

// ---- https:// と回数

test('本番で APP_URL が http:// なら、フォームを出さず、HTTPS の設定のしかたを出し、正しい値を送っても作らない。コマンドでは作れる', function (bool $hasFile) {
    firstOwnerEnvironment('production', 'http://tulpa.example.net');
    $hasFile && FirstOwnerFile::put();
    $names = FirstOwnerFile::names();
    $client = new SessionClient;

    $client->get('/first-owner')->assertOk()->assertDontSee(FIRST_OWNER_FIELD, false)->assertSee(FirstOwnerController::INSECURE)->assertSee('.env の APP_URL を https:// で始まる URL に');
    firstOwnerSend($client, [...FIRST_OWNER_INPUT, 'passphrase' => FirstOwnerFile::VALUE], opened: '/login')->assertRedirect('/first-owner');
    expect(User::query()->count())->toBe(0)->and(FirstOwnerFile::names())->toBe($names);

    expect(firstOwnerByCommand())->toBe(0)->and(User::query()->sole()->role)->toBe(UserRole::Owner);
})->with(['ファイルが無い' => [false], 'ファイルがある' => [true]]);

test('同じ IP から、開く・送るを合わせて1分に31回目は 429。登録リンクを30回開いた直後でも開け、別の IP と1分後は開ける', function () {
    Invitation::factory()->withToken($token = str_repeat('a', 43))->createOne();
    FirstOwnerFile::put();
    for ($count = 0; $count < 30; $count++) {
        get("/invitations/{$token}")->assertOk();
    }
    get("/invitations/{$token}")->assertTooManyRequests();

    for ($count = 0; $count < 15; $count++) {
        get('/first-owner')->assertOk();
        post('/first-owner', FIRST_OWNER_INPUT)->assertRedirect('/first-owner');
    }
    get('/first-owner')->assertTooManyRequests();
    post('/first-owner', [...FIRST_OWNER_INPUT, 'passphrase' => FirstOwnerFile::VALUE])->assertTooManyRequests();
    expect(User::query()->count())->toBe(0);
    (new SessionClient('192.0.2.9'))->get('/first-owner')->assertOk();
    travel(61)->seconds();
    (new SessionClient)->get('/first-owner')->assertOk();
});

// ---- ログとエラー

test('画面から作ると、番号と IP アドレスの1行が残り、名前・メールアドレス・合言葉・パスワードは残らない。合言葉の誤りは残さない', function () {
    FirstOwnerFile::put();
    $logs = firstOwnerLogs();
    $client = new SessionClient('192.0.2.7');
    $client->post('/first-owner', [...FIRST_OWNER_INPUT, 'passphrase' => 'chigau'])->assertRedirect('/first-owner');
    expect($logs)->toHaveCount(0);

    $client->post('/first-owner', [...FIRST_OWNER_INPUT, 'passphrase' => FirstOwnerFile::VALUE])->assertRedirect('/login');

    expect($logs)->toHaveCount(1)
        ->and($logs[0])->toBe('最初のオーナーを画面から作った {"user_id":'.User::query()->sole()->id.',"ip":"192.0.2.7"}');
});

test('作る途中の例外のログと呼び出しの記録に、名前・メールアドレス・合言葉・パスワードが残らず、オーナーもできない', function (Closure $arrange, string $expected) {
    config(['app.debug' => false]);
    FirstOwnerFile::put();
    Event::listen('eloquent.creating: '.User::class, $arrange);

    [, $log] = TraceLog::capture(fn () => post('/first-owner', [...FIRST_OWNER_INPUT, 'passphrase' => FirstOwnerFile::VALUE])->assertStatus(500));

    expect($log)->toContain($expected)->toContain('CreateFirstOwner->create(Object(SensitiveParameterValue)');
    // 呼び出しの記録は、文字列の先頭15バイトを残す
    foreach (['高橋', substr('takahashi@example.net', 0, 12), substr(FirstOwnerFile::VALUE, 0, 12), substr(FIRST_OWNER_PASSWORD, 0, 12)] as $secret) {
        expect($log)->not->toContain($secret);
    }
    expect(User::query()->count())->toBe(0)->and(FirstOwnerFile::value())->toBe(FirstOwnerFile::VALUE)
        ->and(DB::scalar('select is_used_lock(?)', [FirstOwnerTurn::mutexName()]))->toBeNull();
})->with([
    '途中の失敗' => [fn () => throw new RuntimeException('作る途中の失敗'), '作る途中の失敗'],
    'DB の保存の失敗（SQL の文に値が入る）' => [fn (User $user) => $user->setAttribute('no_such_column', 1), '最初のオーナーを保存できなかった'],
]);

test('DB に届かないとき・users の表が無いときは、画面もログイン画面も、今と同じ 500 になり、ファイルは作られない', function (array $connection) {
    $default = config()->string('database.default');
    config([
        'app.debug' => false,
        'database.connections.broken' => [...config()->array("database.connections.{$default}"), ...$connection],
        'database.default' => 'broken',
    ]);
    try {
        foreach ([fn () => get('/first-owner'), fn () => post('/first-owner', FIRST_OWNER_INPUT), fn () => get('/login')] as $send) {
            $send()->assertStatus(500)->assertSee('サーバーのエラー');
        }
    } finally {
        config(['database.default' => $default]);
        DB::purge('broken');
    }

    expect(FirstOwnerFile::names())->toBe([]);
})->with(['届かない' => [['host' => '127.0.0.1', 'port' => '1']], '表が無い' => [['prefix' => 'missing_']]]);

// ---- ログイン画面の案内

test('ログイン画面は、ユーザーを読めないとき、案内の有無へ倒さず 500 になる', function () {
    config(['app.debug' => false]);
    // 帯（デモ中か）は読めて、ユーザーだけを読めない形
    DB::connection()->beforeExecuting(fn (string $query) => str_contains($query, 'from `users`') ? throw new RuntimeException('ユーザーを読めない') : null);

    get('/login')->assertStatus(500)->assertSee('サーバーのエラー');
});

test('ログイン画面の案内は、オーナーがいない間だけ出る', function () {
    User::factory()->agent()->createOne();
    get('/login')->assertOk()->assertSee('オーナーがまだいません。')->assertSee('href="'.route('first-owner.create').'"', false);
    expect(FirstOwnerFile::names())->toBe([]);

    User::factory()->owner()->createOne();
    get('/login')->assertOk()->assertDontSee('オーナーがまだいません。')->assertDontSee('/first-owner');
});
