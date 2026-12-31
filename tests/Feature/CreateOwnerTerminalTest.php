<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\SessionClient;

// 最初のオーナーを、本物の端末と同じ仮想端末から作る。質問の答えを差し替えるテスト（CreateOwnerCommandTest）では、端末で押した Enter の改行が
// 答えに混ざることを見られない。別のプロセスで本当に確定させるので、RefreshDatabase を使わない

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
});

afterEach(function () {
    RefreshDatabaseState::$migrated = false;
});

/**
 * 端末が、打った文字を映さない状態か
 *
 * @param  resource  $process
 */
function isTerminalSilent($process): bool
{
    $terminal = @readlink('/proc/'.proc_get_status($process)['pid'].'/fd/0');
    if ($terminal === false) {
        return false;
    }

    return preg_match('/(?<!\S)-echo(?!\S)/', (string) shell_exec('stty -a -F '.escapeshellarg($terminal).' 2>&1')) === 1;
}

/**
 * 端末から実行し、質問が出るたびに答えを打って Enter を押す。色を付けると、質問の文の途中に制御文字が入って見つけられないので、付けさせない
 *
 * @param  array<string, string>  $answers  質問の文 => 打つ文字
 * @return array{int, string} 終了コードと、端末に出たもの
 */
function createOwnerInTerminal(array $answers): array
{
    $connection = config()->string('database.default');
    $environment = ['APP_ENV' => 'testing', 'DB_CONNECTION' => $connection];
    foreach (['host', 'port', 'database', 'username', 'password'] as $key) {
        $value = config("database.connections.{$connection}.{$key}");
        $environment['DB_'.strtoupper($key)] = is_scalar($value) ? (string) $value : '';
    }
    $process = proc_open([PHP_BINARY, base_path('artisan'), 'tulpa:create-owner', '--no-ansi'], [['pty'], ['pty'], ['pty']], $pipes, base_path(), [...getenv(), ...$environment]);
    if ($process === false) {
        throw new RuntimeException('仮想端末でコマンドを始められない');
    }
    stream_set_blocking($pipes[1], false);
    $screen = '';
    $deadline = microtime(true) + 60;
    $read = function () use ($pipes, &$screen, $deadline): void {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('端末の応答が無い: '.$screen);
        }
        // 相手が終わった後の仮想端末の読み取りは、警告を出して失敗する
        $screen .= (string) @fread($pipes[1], 8192);
        usleep(20_000);
    };

    try {
        foreach ($answers as $label => $answer) {
            while (! str_contains($screen, $label)) {
                $read();
            }
            // 表示しない質問は、文を出した後で端末の表示を切る。切れる前に打つと、端末がそのまま映す（遅い計算機で起きた）
            while (str_contains($label, 'パスワード') && ! isTerminalSilent($process)) {
                $read();
            }
            fwrite($pipes[0], $answer."\n");
        }
        while (($status = proc_get_status($process))['running']) {
            $read();
        }
        $screen .= (string) @stream_get_contents($pipes[1]);
    } finally {
        proc_terminate($process);
        proc_close($process);
    }

    return [$status['exitcode'], $screen];
}

test('端末で打ったパスワードで、ログインできる。Enter の改行は入らず、前後の空白は残り、パスワードは端末に出ない', function (string $password) {
    [$exitCode, $screen] = createOwnerInTerminal([
        '名前:' => '山田 太郎',
        'メールアドレス:' => 'owner@example.com',
        'パスワード（12文字以上。入力は表示しない）:' => $password,
        'パスワード（確認のため、もう一度）:' => $password,
    ]);

    expect($screen)->toContain('オーナーを作りました。')
        ->and(str_contains($screen, trim($password)))->toBeFalse()
        ->and($exitCode)->toBe(0);
    $owner = User::query()->sole();
    expect(password_verify($password, $owner->password))->toBeTrue()
        ->and($owner->name)->toBe('山田 太郎');

    $client = new SessionClient;
    $client->post('/login', ['email' => 'owner@example.com', 'password' => $password])->assertRedirect(route('home'));
    $client->get(route($owner->role->homeRouteName()))->assertOk();
})->with([
    'ふつうのパスワード' => ['correct-horse-battery'],
    '前後に空白がある' => [' correct-horse-battery '],
    'ちょうど72バイト（改行を数えない）' => [str_repeat('a1', 36)],
]);

test('端末で打ったパスワードが11文字なら、Enter の改行を1文字と数えず、断る', function () {
    [$exitCode, $screen] = createOwnerInTerminal([
        '名前:' => '山田 太郎',
        'メールアドレス:' => 'owner@example.com',
        'パスワード（12文字以上。入力は表示しない）:' => 'elevenchars',
        'パスワード（確認のため、もう一度）:' => 'elevenchars',
    ]);

    expect($screen)->toContain('12 文字以上で入力してください。')
        ->and($exitCode)->toBe(1)
        ->and(User::query()->count())->toBe(0);
});
