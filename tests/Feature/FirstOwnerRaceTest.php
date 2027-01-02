<?php

use App\Models\User;
use App\Services\FirstOwnerPassphrase;
use App\Services\FirstOwnerTurn;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\FirstOwnerFile;
use Tests\Support\ParallelProcesses;
use Tests\Support\RegistrationUploads;

use function Pest\Laravel\get;
use function Pest\Laravel\post;

// 最初のオーナーを作る操作と、合言葉のファイルを置く操作が、本当に重なったとき（ExecPlan 043 U1。access-control-and-roles.md「6.24」）。
// 別の接続から見えるよう、行を確定させるので、RefreshDatabase を使わない（DemoRaceTest と同じ）

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
});

afterEach(function () {
    RegistrationUploads::otherConnection()->disconnect();
    RefreshDatabaseState::$migrated = false;
});

const FIRST_OWNER_RACE_PASSWORD = 'himitsu-no-kotoba';

/** PHP の関数 link() の使えるサーバーと、止めているサーバー */
dataset('link', ['link() を使える' => [[]], 'link() を止めている' => [['-d', 'disable_functions=link']]]);

/**
 * @param  list<array<string, mixed>>  $inputs
 * @param  list<string>  $options
 */
function firstOwnerProcesses(array $inputs, array $options = []): ParallelProcesses
{
    return ParallelProcesses::start('../first-owner/process.php', array_map(fn (array $input): array => ['directory' => FirstOwnerFile::directory(), ...$input], $inputs), options: $options);
}

/**
 * 全部を、順番のロックを待つ所まで進めてから放し、結果を返す
 *
 * @param  list<array<string, mixed>>  $inputs
 * @param  list<string>  $options
 * @return list<string>
 */
function firstOwnerAtOnce(array $inputs, array $options = []): array
{
    $other = RegistrationUploads::otherConnection();
    expect($other->scalar('select get_lock(?, 0)', [FirstOwnerTurn::mutexName()]))->toEqual(1);
    $processes = firstOwnerProcesses($inputs, $options);
    firstOwnerWaitForTurn(count($inputs));
    $other->scalar('select release_lock(?)', [FirstOwnerTurn::mutexName()]);

    return $processes->finish();
}

/** 順番のロックを待っている接続が $count になるまで待つ */
function firstOwnerWaitForTurn(int $count): void
{
    $waiting = fn (): int => count(array_filter(DB::select('show full processlist'), fn (mixed $row): bool => str_contains(strtolower(json_encode($row, JSON_THROW_ON_ERROR)), 'select get_lock(')));
    for ($tries = 0; $waiting() !== $count; $tries++) {
        $tries > 200 && throw new RuntimeException('別のプロセスが、順番を待つ所まで進まない');
        usleep(10_000);
    }
}

/**
 * @return array{action: string, input: array<string, string>}
 */
function firstOwnerAttempt(string $action, string $email): array
{
    $input = ['name' => '高橋 花子', 'email' => $email, 'password' => FIRST_OWNER_RACE_PASSWORD, 'password_confirmation' => FIRST_OWNER_RACE_PASSWORD];

    return ['action' => $action, 'input' => $action === 'send' ? [...$input, 'passphrase' => FirstOwnerFile::VALUE] : $input];
}

test('ファイルが無い状態で同時に2つ開くと、どちらにもフォームが出て、値は1つに決まり、その値で作れる', function (array $options) {
    /** @var list<string> $options */
    expect(firstOwnerAtOnce([['action' => 'open'], ['action' => 'open']], $options))->toBe(['200', '200'])
        ->and(FirstOwnerFile::names())->toBe([basename(FirstOwnerPassphrase::PATH)])
        ->and(fileperms(FirstOwnerFile::path()) & 0777)->toBe(0600);
    $value = FirstOwnerFile::value();
    expect($value)->toMatch('/\A[A-Za-z0-9]{32,}\z/');

    // 後から開いても変わらない
    expect(firstOwnerProcesses([['action' => 'open']], $options)->finish())->toBe(['200'])->and(FirstOwnerFile::value())->toBe($value);
    post('/first-owner', [...firstOwnerAttempt('send', 'takahashi@example.net')['input'], 'passphrase' => $value])->assertRedirect('/login');
    expect(User::query()->sole()->email)->toBe('takahashi@example.net')->and(FirstOwnerFile::names())->toBe([]);
})->with('link');

test('置く直前に、ほかの処理がファイルを置いていても、上書きしない', function () {
    FirstOwnerFile::put();
    $passphrase = new FirstOwnerPassphrase(FirstOwnerFile::directory());
    // 直に書く道に入らないので、警告も出ない
    Log::shouldReceive('warning')->never();
    // 順番のロックが外れて重なった形。無いことを確かめた後の所から動かす
    (fn () => $this->place())->call($passphrase);

    expect(FirstOwnerFile::value())->toBe(FirstOwnerFile::VALUE)->and(FirstOwnerFile::names())->toHaveCount(1);
});

test('書いている途中で書けなくなると、決めた名前のファイルも書きかけも残らず、書ける状態に戻して開くと作れる', function (array $options, int $limit) {
    /** @var list<string> $options */
    expect(firstOwnerProcesses([['action' => 'prepare', 'file_size_limit' => $limit]], $options)->finish())->toBe(['not-writable'])
        ->and(FirstOwnerFile::names())->toBe([]);

    get('/first-owner')->assertOk()->assertSee('name="passphrase"', false);
    expect(FirstOwnerFile::value())->toMatch('/\A[A-Za-z0-9]{32,}\z/');
})->with('link')->with(['1バイトも書けない' => [0], '途中まで書ける' => [100]]);

test('link() が無く、決めた名前のファイルへ直に書いている途中で書けなくなっても、欠けたファイルを残さない', function () {
    expect(firstOwnerProcesses([['action' => 'write', 'file_size_limit' => 100]])->finish())->toBe(['failed'])
        ->and(FirstOwnerFile::names())->toBe([]);
});

test('書いている途中で強制終了されても、決めた名前のファイルは無いままで、次に開くと作れる。残った書きかけは、オーナーができたときに消える', function () {
    $limit = 100;
    expect(fn () => firstOwnerProcesses([['action' => 'prepare', 'file_size_limit' => $limit, 'is_killed' => true]])->finish())->toThrow(RuntimeException::class, '別のプロセスが失敗した')
        ->and(FirstOwnerFile::exists())->toBeFalse()
        ->and(FirstOwnerFile::names())->toHaveCount(1)
        ->and(FirstOwnerFile::names()[0])->toEndWith('.tmp.php')
        ->and(filesize(FirstOwnerFile::directory().'/'.FirstOwnerFile::names()[0]))->toBe($limit);

    get('/first-owner')->assertOk()->assertSee('name="passphrase"', false);
    post('/first-owner', [...firstOwnerAttempt('send', 'takahashi@example.net')['input'], 'passphrase' => FirstOwnerFile::value()])->assertRedirect('/login');
    expect(FirstOwnerFile::names())->toBe([]);
});

/**
 * 合言葉のファイルを、終わりの $missing バイトを欠いた形で残す。決めた名前のファイルへ直に書いている途中の、強制終了
 */
function firstOwnerCutFile(int $missing): string
{
    FirstOwnerFile::directory();
    (new FirstOwnerPassphrase(FirstOwnerFile::directory()))->prepare();
    $length = (int) filesize(FirstOwnerFile::path());
    unlink(FirstOwnerFile::path());

    expect(fn () => firstOwnerProcesses([['action' => 'write', 'file_size_limit' => $length - $missing, 'is_killed' => true]])->finish())->toThrow(RuntimeException::class, '別のプロセスが失敗した')
        ->and(FirstOwnerFile::names())->toBe([basename(FirstOwnerPassphrase::PATH)])
        ->and(filesize(FirstOwnerFile::path()))->toBe($length - $missing);

    return (string) file_get_contents(FirstOwnerFile::path());
}

// 2.31 の弱さ。link() が無いと、決めた名前のファイルへ直に書くしかない。安全な側（作れない側）へ倒れることを見る
test('決めた名前のファイルへ直に書いている途中で強制終了されると、欠けたファイルが残るが、残った値を送っても作れない', function (int $missing, int $length) {
    $content = firstOwnerCutFile($missing);
    // 合言葉の行の途中で切れている
    expect(preg_match('#\n// 合言葉: ([A-Za-z0-9]*)\z#', $content, $matches))->toBe(1)->and(strlen($matches[1] ?? ''))->toBe($length);

    foreach (['', $matches[1] ?? '', FirstOwnerFile::VALUE] as $passphrase) {
        post('/first-owner', [...firstOwnerAttempt('send', 'takahashi@example.net')['input'], 'passphrase' => $passphrase])->assertRedirect('/first-owner');
    }
    get('/first-owner')->assertOk()->assertSee('から、合言葉を読み取れません。')->assertDontSee('name="passphrase"', false);
    expect(User::query()->count())->toBe(0)->and(file_get_contents(FirstOwnerFile::path()))->toBe($content);
})->with(['値が1文字も無い' => [41, 0], '値の途中' => [21, 20], '値の長さは足りるが、行の終わりが無い' => [5, 36]]);

test('link() を止めているサーバーでは、書く前に、直に書くことが1行残る。くり返しても1時間に1行で、合言葉と絶対パスは入らない。使えるサーバーでは残らない', function (array $options, int $lines) {
    /** @var list<string> $options */
    $log = (string) tempnam(sys_get_temp_dir(), 'first-owner-log-');
    try {
        expect(firstOwnerProcesses([['action' => 'prepare', 'log' => $log, 'times' => 3]], $options)->finish())->toBe([($lines === 1 ? "logged-before-write\n" : '')."ok\nok\nok"]);
        $written = (string) file_get_contents($log);
    } finally {
        unlink($log);
    }

    expect(substr_count($written, 'link() を使えないので直に書く'))->toBe($lines)
        ->and(substr_count($written, "\n"))->toBe($lines);
    expect($written)->not->toContain(FirstOwnerFile::value());
    expect($written)->not->toContain(FirstOwnerFile::directory());
    expect($written)->not->toContain(base_path());
})->with(['link() を止めている' => [['-d', 'disable_functions=link'], 1], 'link() を使える' => [[], 0]]);

test('直に書くことをログに残せなければ、何度開いても、決めた名前のファイルも書きかけも残らず、作れない', function () {
    expect(firstOwnerProcesses([['action' => 'prepare', 'log' => '/proc/no-such-directory/laravel.log', 'times' => 2]], ['-d', 'disable_functions=link'])->finish())->toBe(["log-failed\nlog-failed"])
        ->and(FirstOwnerFile::names())->toBe([]);
    post('/first-owner', [...firstOwnerAttempt('send', 'takahashi@example.net')['input'], 'passphrase' => ''])->assertRedirect('/first-owner');
    expect(User::query()->count())->toBe(0);
});

test('正しい合言葉と別々のメールアドレスで同時に作ると、できるオーナーは1人で、後の側は決まった応答になる', function (string $first, string $second) {
    FirstOwnerFile::put();
    $expected = [
        'send' => ['won' => '302 /login', 'lost' => '404'],
        'command' => ['won' => 'command 0 オーナーを作りました。', 'lost' => 'command 1 '.FirstOwnerTurn::EXISTS],
    ];

    $results = firstOwnerAtOnce([firstOwnerAttempt($first, 'takahashi@example.net'), firstOwnerAttempt($second, 'suzuki@example.net')]);

    $owner = User::query()->sole();
    $winner = $owner->email === 'takahashi@example.net' ? 0 : 1;
    $actions = [$first, $second];
    expect($results[$winner])->toStartWith($expected[$actions[$winner]]['won'])
        ->and($results[1 - $winner])->toBe($expected[$actions[1 - $winner]]['lost'])
        ->and(FirstOwnerFile::names())->toBe([])
        ->and(RegistrationUploads::otherConnection()->scalar('select is_used_lock(?)', [FirstOwnerTurn::mutexName()]))->toBeNull();
})->with(['画面どうし' => ['send', 'send'], '画面とコマンド' => ['send', 'command'], 'コマンドどうし' => ['command', 'command']]);

test('順番を待ち切れなければ、やり直しを頼む文で終わり、ユーザーは増えず、ファイルは残る', function () {
    FirstOwnerFile::put();
    RegistrationUploads::otherConnection()->scalar('select get_lock(?, 0)', [FirstOwnerTurn::mutexName()]);

    expect(firstOwnerProcesses([firstOwnerAttempt('send', 'takahashi@example.net'), firstOwnerAttempt('command', 'suzuki@example.net')])->finish())
        ->toBe(['302 /first-owner '.FirstOwnerTurn::BUSY, 'command 1 '.FirstOwnerTurn::BUSY])
        ->and(User::query()->count())->toBe(0)
        ->and(FirstOwnerFile::value())->toBe(FirstOwnerFile::VALUE);

    // 戻った画面に文が出る。ファイルを置く順番を待ち切れなかったときも、500 にならない
    post('/first-owner', firstOwnerAttempt('send', 'takahashi@example.net')['input'])->assertRedirect('/first-owner');
    get('/first-owner')->assertOk()->assertSee(FirstOwnerTurn::BUSY)->assertSee('name="passphrase"', false);
    unlink(FirstOwnerFile::path());
    get('/first-owner')->assertOk()->assertSee(FirstOwnerTurn::BUSY)->assertDontSee('name="passphrase"', false);
    expect(FirstOwnerFile::names())->toBe([])->and(User::query()->count())->toBe(0);
});

test('順番は、ファイルを消し終えるまで渡さない。オーナーがいないと見た後に遅れて来た画面は、ファイルを作り直さず 404 になる', function () {
    FirstOwnerFile::put();
    $process = null;
    $isDone = false;
    DB::listen(function (QueryExecuted $query) use (&$process, &$isDone): void {
        if (! $isDone && str_starts_with($query->sql, 'insert into `users`')) {
            $isDone = true;
            // 開いた人は、オーナーがいない（まだ確定していない）と見て、ファイルが無いので作ろうとする
            unlink(FirstOwnerFile::path());
            $process = firstOwnerProcesses([['action' => 'open']]);
            firstOwnerWaitForTurn(1);
        }
    });

    post('/first-owner', firstOwnerAttempt('send', 'takahashi@example.net')['input'])->assertRedirect('/login');

    expect($process?->finish())->toBe(['404'])->and(FirstOwnerFile::names())->toBe([])->and(User::query()->count())->toBe(1);
});

test('順番が来た後の見直しは、待つ間に確定したオーナーを見る', function () {
    $other = RegistrationUploads::otherConnection();
    $other->scalar('select get_lock(?, 0)', [FirstOwnerTurn::mutexName()]);
    FirstOwnerFile::put();
    $process = firstOwnerProcesses([firstOwnerAttempt('send', 'takahashi@example.net')]);
    firstOwnerWaitForTurn(1);
    User::factory()->owner()->createOne(['email' => 'suzuki@example.net']);
    $other->scalar('select release_lock(?)', [FirstOwnerTurn::mutexName()]);

    expect($process->finish())->toBe(['404'])->and(User::query()->sole()->email)->toBe('suzuki@example.net');
});
