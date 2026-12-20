<?php

use App\Actions\CreateFirstOwner;
use App\Console\Commands\CreateOwnerCommand;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\PendingCommand;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Question\Question;
use Tests\Support\AnsweringOutput;
use Tests\Support\SessionClient;

use function Pest\Laravel\artisan;

// 最初のオーナーを作るコマンド（ExecPlan 007 U4。access-control-and-roles.md「6.5」「6.6」）

uses(RefreshDatabase::class);

const OWNER_PASSWORD = 'correct-horse-battery';

/**
 * コマンドの実行の準備（答えを渡さない）
 *
 * @param  array<string, mixed>  $parameters
 */
function pendingCreateOwner(array $parameters = []): PendingCommand
{
    $command = artisan('tulpa:create-owner', $parameters);
    assert($command instanceof PendingCommand);

    return $command;
}

/**
 * コマンドへ4つの答え（名前・メールアドレス・パスワード・確認）を渡して実行する
 */
function runCreateOwner(string $name, string $email, string $password, string $confirmation): PendingCommand
{
    return pendingCreateOwner()
        ->expectsQuestion('名前', $name)
        ->expectsQuestion('メールアドレス', $email)
        ->expectsQuestion('パスワード（12文字以上。入力は表示しない）', $password)
        ->expectsQuestion('パスワード（確認のため、もう一度）', $confirmation);
}

test('正しい入力で実行すると、終了コード 0 でオーナーができ、そのメールアドレスとパスワードでログインするとオーナーの入口に着く', function (string $environment) {
    $original = app()->environment();
    app()->detectEnvironment(fn (): string => $environment);
    try {
        runCreateOwner('山田 太郎', 'owner@example.com', OWNER_PASSWORD, OWNER_PASSWORD)
            ->expectsOutputToContain('オーナーを作りました。')
            ->assertExitCode(0)
            ->run();
    } finally {
        app()->detectEnvironment(fn (): string => $original);
    }

    $owner = User::query()->sole();
    expect($owner->role)->toBe(UserRole::Owner)
        ->and($owner->name)->toBe('山田 太郎')
        ->and($owner->email)->toBe('owner@example.com')
        ->and(Hash::check(OWNER_PASSWORD, $owner->password))->toBeTrue();

    $client = new SessionClient;
    $client->post('/login', ['email' => 'owner@example.com', 'password' => OWNER_PASSWORD])->assertRedirect(route('home'));
    $client->get('/')->assertRedirect(route(UserRole::Owner->homeRouteName()));
    $client->get(route(UserRole::Owner->homeRouteName()))->assertOk();
})->with(['testing', 'production']);

test('パスワードは 12 文字ちょうどと 72 バイトちょうど（ひらがな24文字）なら作れる（下の拒否の境目）', function (string $password) {
    runCreateOwner('オーナー', 'owner@example.com', $password, $password)->assertExitCode(0)->run();

    expect(User::query()->sole()->role)->toBe(UserRole::Owner);
})->with([
    '12文字' => [str_repeat('a', 12)],
    '72バイト（半角）' => [str_repeat('a', 72)],
    '72バイト（ひらがな24文字）' => [str_repeat('あ', 24)],
]);

test('入力が条件に合わなければ、終了コードが非ゼロで、理由を日本語で出し、ユーザーが増えない', function (string $email, string $password, string $confirmation, string $reason) {
    User::factory()->engineer()->createOne(['email' => 'used@example.com']);

    runCreateOwner('オーナー', $email, $password, $confirmation)
        ->expectsOutputToContain($reason)
        ->assertFailed()
        ->run();

    expect(User::query()->count())->toBe(1)
        ->and(User::query()->where('role', UserRole::Owner)->exists())->toBeFalse();
})->with([
    '11文字のパスワード' => ['owner@example.com', str_repeat('a', 11), str_repeat('a', 11), 'パスワードは 12 文字以上で入力してください。'],
    '12文字以上で72バイトを超える（ひらがな25文字）' => ['owner@example.com', str_repeat('あ', 25), str_repeat('あ', 25), 'パスワードは 72 バイト以内で入力してください'],
    '72バイトを1バイト超える（半角73文字）' => ['owner@example.com', str_repeat('a', 73), str_repeat('a', 73), 'パスワードは 72 バイト以内で入力してください'],
    '2回の入力の不一致' => ['owner@example.com', OWNER_PASSWORD, OWNER_PASSWORD.'x', 'パスワードが確認の入力と一致しません。'],
    '確認の入力が前後の空白だけ違う（空白を削らない）' => ['owner@example.com', OWNER_PASSWORD, OWNER_PASSWORD.' ', 'パスワードが確認の入力と一致しません。'],
    '形の違うメールアドレス' => ['owner@', OWNER_PASSWORD, OWNER_PASSWORD, 'メールアドレスの形が正しくありません。'],
    'ASCII でないメールアドレス' => ['ówner@example.com', OWNER_PASSWORD, OWNER_PASSWORD, 'メールアドレスには、空白や全角の文字を含まない'],
    '途中に制御文字（0x01）のあるメールアドレス' => ["own\x01er@example.com", OWNER_PASSWORD, OWNER_PASSWORD, 'メールアドレスには、空白や全角の文字を含まない'],
    '途中にタブのあるメールアドレス' => ["own\ter@example.com", OWNER_PASSWORD, OWNER_PASSWORD, 'メールアドレスには、空白や全角の文字を含まない'],
    '@ の直前にタブのあるメールアドレス' => ["owner\t@example.com", OWNER_PASSWORD, OWNER_PASSWORD, 'メールアドレスには、空白や全角の文字を含まない'],
    '途中に空白のあるメールアドレス' => ['own er@example.com', OWNER_PASSWORD, OWNER_PASSWORD, 'メールアドレスには、空白や全角の文字を含まない'],
    '使用中のメールアドレス' => ['used@example.com', OWNER_PASSWORD, OWNER_PASSWORD, 'そのメールアドレスは既に使われています。'],
    '使用中のメールアドレスの大文字の綴り' => ['USED@example.com', OWNER_PASSWORD, OWNER_PASSWORD, 'そのメールアドレスは既に使われています。'],
]);

test('名前が空なら、終了コードが非ゼロで、ユーザーが増えない', function () {
    runCreateOwner('', 'owner@example.com', OWNER_PASSWORD, OWNER_PASSWORD)
        ->expectsOutputToContain('名前を入力してください。')
        ->assertFailed()
        ->run();

    expect(User::query()->count())->toBe(0);
});

test('オーナーが既にいれば、何も聞かずに終了コードが非ゼロで、ユーザーが増えない', function () {
    User::factory()->owner()->createOne();

    pendingCreateOwner()
        ->expectsOutputToContain('オーナーは既にいます。')
        ->assertFailed()
        ->run();

    expect(User::query()->count())->toBe(1);
});

test('--no-interaction では、何も聞かずに終了コードが非ゼロで、ユーザーが増えない', function () {
    pendingCreateOwner(['--no-interaction' => true])
        ->expectsOutputToContain('--no-interaction を付けずに')
        ->assertFailed()
        ->run();

    expect(User::query()->count())->toBe(0);
});

test('コマンドは引数とオプションを持たない（パスワードをシェルの履歴とプロセスの一覧に残さない）', function () {
    $command = Artisan::all()['tulpa:create-owner'] ?? null;

    expect($command)->toBeInstanceOf(CreateOwnerCommand::class);
    assert($command instanceof CreateOwnerCommand);
    expect($command->getNativeDefinition()->getArguments())->toBe([])
        ->and($command->getNativeDefinition()->getOptions())->toBe([]);
});

test('パスワードは表示しない入力で2回聞き、表示しない入力ができなければ表示に切り替えず、前後の空白を削らない', function () {
    // 聞いた質問をそのまま記録する出力（PendingCommand は質問の文しか比べないので、質問の設定はここで見る）
    $answers = ['オーナー', 'owner@example.com', ' '.OWNER_PASSWORD.' ', ' '.OWNER_PASSWORD.' '];
    $output = new AnsweringOutput($answers);
    $command = app(CreateOwnerCommand::class);
    $command->setLaravel(app());
    $command->setInput(new ArrayInput([]));
    $command->setOutput($output);

    expect(app()->call([$command, 'handle']))->toBe(0);

    $hidden = array_values(array_filter($output->questions, fn (Question $question): bool => $question->isHidden()));
    expect($output->questions)->toHaveCount(4)
        ->and($hidden)->toHaveCount(2)
        ->and($hidden[0]->getQuestion())->toBe('パスワード（12文字以上。入力は表示しない）')
        ->and($hidden[1]->getQuestion())->toBe('パスワード（確認のため、もう一度）')
        ->and($hidden[0]->isHiddenFallback())->toBeFalse()
        ->and($hidden[1]->isHiddenFallback())->toBeFalse()
        ->and($hidden[0]->isTrimmable())->toBeFalse()
        ->and($hidden[1]->isTrimmable())->toBeFalse()
        ->and(Hash::check(' '.OWNER_PASSWORD.' ', User::query()->sole()->password))->toBeTrue()
        ->and($output->output())->not->toContain(OWNER_PASSWORD);
});

test('パスワードは、成功でも失敗でも出力とログに残らない', function (string $confirmation, int $exitCode) {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message.json_encode($event->context);
    });

    runCreateOwner('オーナー', 'owner@example.com', OWNER_PASSWORD, $confirmation)
        ->doesntExpectOutputToContain(OWNER_PASSWORD)
        ->doesntExpectOutputToContain('correct-horse')
        ->assertExitCode($exitCode)
        ->run();

    expect(implode("\n", $logged))->not->toContain('correct-horse');
})->with([
    '成功' => [OWNER_PASSWORD, 0],
    '不一致' => ['correct-horse-battery-x', 1],
]);

test('コマンドの事前の確認の後にオーナーができていれば、作成の直前の確認で何も作らずに失敗する', function () {
    User::factory()->owner()->createOne();

    expect(fn () => app(CreateFirstOwner::class)->handle('二人目', 'second@example.com', OWNER_PASSWORD, OWNER_PASSWORD))
        ->toThrow(ValidationException::class, 'オーナーは既にいます。');
    expect(User::query()->count())->toBe(1);
});

test('検査の誤り以外の例外で止まると、終了コードが非ゼロでユーザーが増えず、例外のトレース・ログ・表示にパスワードが残らない', function (string $case) {
    // パスワードはデータセットで渡さない（テストの関数の引数としてトレースに載り、確かめたいものと混ざる）
    [$password, $failWhileCreating] = match ($case) {
        'creating' => [OWNER_PASSWORD, true],
        'nul' => ["correct-horse\0battery", false],
        default => throw new RuntimeException("知らない場合: {$case}"),
    };
    // PHP の既定（引数をトレースに残し、文字列は先頭15バイトまで）にする。Sail の php.ini は引数を残さない設定なので、
    // そのままでは確かめられない（共有ホスティングは既定のままのことがある）
    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    $maxLength = ini_set('zend.exception_string_param_max_len', '15');
    $logPath = sys_get_temp_dir().'/tulpa-create-owner-'.getmypid().'.log';
    config([
        'logging.default' => 'create_owner_test',
        'logging.channels.create_owner_test' => ['driver' => 'single', 'path' => $logPath],
    ]);
    $traces = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$traces) {
        $exception = $event->context['exception'] ?? null;
        if ($exception instanceof Throwable) {
            $traces[] = $exception->getTraceAsString();
        }
    });
    if ($failWhileCreating) {
        Event::listen('eloquent.creating: '.User::class, function (): never {
            throw new RuntimeException('作成の途中の失敗（テスト）');
        });
    }
    // 本物の実行と同じく、コンソールのカーネルが例外を報告し、表示し、終了コードを返す
    $output = new AnsweringOutput(['オーナー', 'owner@example.com', $password, $password]);

    try {
        expect(ini_get('zend.exception_ignore_args'))->toBe('0')
            ->and(ini_get('zend.exception_string_param_max_len'))->toBe('15');
        $exitCode = app(ConsoleKernel::class)->handle(new ArrayInput(['command' => 'tulpa:create-owner']), $output);
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs === false ? '1' : $ignoreArgs);
        ini_set('zend.exception_string_param_max_len', $maxLength === false ? '15' : $maxLength);
    }
    $log = is_file($logPath) ? (string) file_get_contents($logPath) : '';
    @unlink($logPath);
    $trace = implode("\n", $traces);
    // トレースは文字列の先頭15バイトを残し、NUL などは \0 のように書き換える。どちらのパスワードにもある先頭13文字で探す
    $prefix = 'correct-horse';
    expect($password)->toStartWith($prefix);

    // 引数がトレースに残る設定で動いたこと（メールアドレスは先頭15バイトが残る）と、パスワードの引数が伏せられたことを見る
    expect($exitCode)->not->toBe(0);
    expect($output->questions)->toHaveCount(4);
    expect($trace)->toContain('CreateFirstOwner->handle(');
    expect($trace)->toContain("'owner@example.c");
    expect($trace)->toContain('SensitiveParameterValue');
    expect($trace)->not->toContain($prefix);
    expect($log)->toContain('CreateFirstOwner->handle(');
    expect($log)->not->toContain($prefix);
    expect($output->output())->not->toContain($prefix);
    expect(User::query()->count())->toBe(0);
})->with([
    '作成の途中の失敗' => ['creating'],
    'NUL を含むパスワード（bcrypt が断る）' => ['nul'],
]);

test('bcrypt のハッシュの形のパスワードでも、ハッシュにして保存し、そのパスワードでログインできる', function (int $cost) {
    $password = password_hash('another-password', PASSWORD_BCRYPT, ['cost' => $cost]);

    runCreateOwner('オーナー', 'owner@example.com', $password, $password)->assertExitCode(0)->run();

    expect(User::query()->sole()->password)->not->toBe($password);
    $client = new SessionClient;
    $client->post('/login', ['email' => 'owner@example.com', 'password' => $password])->assertRedirect(route('home'));
    expect($client->isAuthenticated())->toBeTrue();
})->with([
    '設定と同じコスト' => [4],
    '設定と違うコスト' => [10],
]);

test('Password::defaults() は 12 文字以上・72 バイト以下を通し、上限は文字数でなくバイト数で見る', function (string $password, bool $passes) {
    expect(validator(['password' => $password], ['password' => [Password::defaults()]])->passes())->toBe($passes);
})->with([
    '11文字' => [str_repeat('a', 11), false],
    '12文字' => [str_repeat('a', 12), true],
    '記号も数字も無い12文字' => ['abcdefghijkl', true],
    '72バイト（半角）' => [str_repeat('a', 72), true],
    '73バイト（半角）' => [str_repeat('a', 73), false],
    '72バイト（ひらがな24文字）' => [str_repeat('あ', 24), true],
    '73バイト（ひらがな24文字と半角1文字）' => [str_repeat('あ', 24).'a', false],
    '11文字の全角（33バイト）' => [str_repeat('あ', 11), false],
]);
