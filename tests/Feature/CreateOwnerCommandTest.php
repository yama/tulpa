<?php

use App\Actions\CreateFirstOwner;
use App\Console\Commands\CreateOwnerCommand;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\PendingCommand;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Question\Question;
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

/**
 * 同じ DB へ別の接続を開く（別の端末で動くコマンドの代わり。名前付きロックは接続ごとに持つ）
 */
function otherConnection(): Connection
{
    $default = config('database.default');
    assert(is_string($default));
    config(['database.connections.create_owner_probe' => config("database.connections.{$default}")]);

    return DB::connection('create_owner_probe');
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
    $buffer = new BufferedOutput;
    $output = new class(new ArrayInput([]), $buffer, $answers) extends OutputStyle
    {
        /** @var list<Question> */
        public array $questions = [];

        /**
         * @param  list<string>  $answers
         */
        public function __construct(ArrayInput $input, BufferedOutput $output, private array $answers)
        {
            parent::__construct($input, $output);
        }

        public function askQuestion(Question $question): mixed
        {
            $this->questions[] = $question;

            return array_shift($this->answers);
        }
    };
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
        ->and($buffer->fetch())->not->toContain(OWNER_PASSWORD);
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

test('作成の途中でオーナーができていれば（コマンドの事前の確認の後）、何も作らずに失敗する', function () {
    User::factory()->owner()->createOne();

    expect(fn () => app(CreateFirstOwner::class)->handle('二人目', 'second@example.com', OWNER_PASSWORD, OWNER_PASSWORD))
        ->toThrow(ValidationException::class, 'オーナーは既にいます。');
    expect(User::query()->count())->toBe(1);
});

test('別の端末がオーナーの作成のロックを持っているあいだは作らずに失敗し、離した後は作れる。どちらの後もロックは残らない', function () {
    $other = otherConnection();
    $lock = CreateFirstOwner::lockName(DB::connection());
    $action = new CreateFirstOwner(lockTimeoutSeconds: 0);

    try {
        expect($other->scalar('SELECT GET_LOCK(?, 0)', [$lock]))->toBe(1);

        expect(fn () => $action->handle('オーナー', 'owner@example.com', OWNER_PASSWORD, OWNER_PASSWORD))
            ->toThrow(ValidationException::class, '別の端末でオーナーを作っている途中です。');
        expect(User::query()->count())->toBe(0);
    } finally {
        $other->select('SELECT RELEASE_LOCK(?)', [$lock]);
        DB::purge('create_owner_probe');
    }

    $action->handle('オーナー', 'owner@example.com', OWNER_PASSWORD, OWNER_PASSWORD);

    expect(User::query()->sole()->role)->toBe(UserRole::Owner)
        ->and(DB::scalar('SELECT IS_FREE_LOCK(?)', [$lock]))->toBe(1);

    expect(fn () => $action->handle('二人目', 'second@example.com', OWNER_PASSWORD, OWNER_PASSWORD))
        ->toThrow(ValidationException::class, 'オーナーは既にいます。');
    expect(DB::scalar('SELECT IS_FREE_LOCK(?)', [$lock]))->toBe(1);
});

test('ロックの名前は接続先の DB ごとに変わり、GET_LOCK の上限の64文字に収まる', function () {
    $connection = DB::connection();
    $name = CreateFirstOwner::lockName($connection);
    $original = $connection->getDatabaseName();
    try {
        $connection->setDatabaseName('another_tulpa');
        $another = CreateFirstOwner::lockName($connection);
    } finally {
        $connection->setDatabaseName($original);
    }

    expect(strlen($name))->toBeLessThanOrEqual(64)
        ->and($another)->not->toBe($name);
});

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
