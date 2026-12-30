<?php

use App\Actions\IssuePasswordResetLink;
use App\Console\Commands\PasswordResetLinkCommand;
use App\Enums\PasswordResetEventType;
use App\Exceptions\PasswordResetFailedException;
use App\Models\PasswordResetEvent;
use App\Models\User;
use App\Services\LinkIssuance;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\Support\ResetLink;
use Tests\Support\TraceLog;

use function Pest\Laravel\travelTo;

// サーバーの端末で再設定リンクを出すコマンド（ExecPlan 026 U1。access-control-and-roles.md「6.9」、open-questions.md「2.12」「2.15」「7.26」）。
// リンクから決め直す側は PasswordResetTest

uses(RefreshDatabase::class);

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-02-01 10:00:00', 'Asia/Tokyo')));

/**
 * 環境と APP_URL を変えて、コマンドを実行する
 *
 * @return array{int, string} 終了コードと出力
 */
function runResetLink(string $email, string $environment = 'production', string $url = 'https://tulpa.example.com'): array
{
    app()->detectEnvironment(fn (): string => $environment);
    config(['app.url' => $url]);
    // 端末では、URL を作る要求も APP_URL から作られる（SetRequestForConsole）
    url()->setRequest(Request::create($url));
    $code = Artisan::call(ResetLink::COMMAND, ['email' => $email]);

    return [$code, Artisan::output()];
}

/**
 * 再設定に関わる行のすべて
 */
function resetLinkRows(): string
{
    return json_encode([DB::table('password_reset_tokens')->get(), DB::table('password_reset_events')->get()], JSON_THROW_ON_ERROR);
}

test('APP_URL から作ったリンクと、60分後の期限を出し、終了コードは 0。注意は出ず、出したことが1件残る', function (string $url, string $root) {
    $user = User::factory()->engineer()->createOne(['email' => 'hanako@example.com']);

    [$code, $output] = runResetLink('hanako@example.com', url: $url);

    expect($code)->toBe(0)
        ->and($output)->toMatch('~^'.preg_quote($root, '~').'/reset-password/[0-9a-f]{64}$~m')
        ->and($output)->toContain('期限: 2027-02-01 11:00')
        ->and($output)->not->toContain('注意');
    $event = PasswordResetEvent::query()->sole();
    expect($event->user_id)->toBe($user->id)
        ->and($event->type)->toBe(PasswordResetEventType::LinkIssued)
        ->and($event->issued_by_user_id)->toBeNull()
        ->and($event->occurred_at->format('Y-m-d H:i:s'))->toBe('2027-02-01 10:00:00');
})->with([
    'そのまま' => ['https://tulpa.example.com', 'https://tulpa.example.com'],
    '末尾の /' => ['https://tulpa.example.com/', 'https://tulpa.example.com'],
    'サブディレクトリ' => ['https://example.com/tulpa', 'https://example.com/tulpa'],
    'localhost で始まる別のホスト' => ['https://localhost.example.com', 'https://localhost.example.com'],
]);

test('リンクの元の値は、password_reset_tokens にも記録にも無い。記録にはハッシュとメールアドレスも無い', function () {
    User::factory()->engineer()->createOne(['email' => 'hanako@example.com']);

    $token = ResetLink::token(ResetLink::path('hanako@example.com'));

    $hash = DB::table('password_reset_tokens')->sole(['token'])->token;
    expect(resetLinkRows())->not->toContain($token)
        ->and(is_string($hash) && Hash::check($token, $hash))->toBeTrue()
        ->and(array_keys(get_object_vars(DB::table('password_reset_events')->sole())))->toBe(['id', 'user_id', 'type', 'issued_by_user_id', 'occurred_at']);
});

test('登録の無いメールアドレスと、形の正しくないメールアドレスでは、理由を出して終了コード 1。何も作らない', function (string $email, string $message) {
    User::factory()->engineer()->createOne(['email' => 'hanako@example.com']);

    [$code, $output] = runResetLink($email);

    expect($code)->toBe(1)
        ->and($output)->toContain($message)
        ->and($output)->not->toContain('/reset-password/')
        ->and(resetLinkRows())->toBe('[[],[]]');
})->with([
    '登録なし' => ['jiro@example.com', 'このメールアドレスのユーザーは登録されていません。'],
    '空' => ['', 'メールアドレスを入力してください。'],
    // DB の照合では hanako@example.com と同じになる綴り
    'アクセント記号' => ['hánako@example.com', 'メールアドレス'],
    '末尾の空白' => ['hanako@example.com ', 'メールアドレス'],
]);

test('本番の APP_URL のホストが localhost なら、https:// でも、理由と直し方を出して終了コード 1。前のリンクは使えるまま残る', function (string $url) {
    User::factory()->engineer()->createOne(['email' => 'hanako@example.com']);
    ResetLink::path('hanako@example.com');
    $before = resetLinkRows();

    [$code, $output] = runResetLink('hanako@example.com', url: $url);

    expect($code)->toBe(1)
        ->and($output)->toContain(LinkIssuance::LOCALHOST_REFUSAL)
        ->and($output)->not->toContain('/reset-password/')
        ->and(resetLinkRows())->toBe($before);
})->with(['http://localhost', 'https://localhost', 'https://localhost:8443/tulpa', 'https://LOCALHOST', 'localhost']);

test('localhost の拒否は再設定リンクだけで、登録リンクを出せるかの判定は変わらない', function () {
    app()->detectEnvironment(fn (): string => 'production');
    config(['app.url' => 'https://localhost']);

    expect(app(LinkIssuance::class)->refusal())->toBeNull();
});

test('本番の APP_URL が http:// なら、暗号化されないことと HTTPS にする直し方の注意を添えて出し、終了コード 0', function () {
    User::factory()->engineer()->createOne(['email' => 'hanako@example.com']);

    [$code, $output] = runResetLink('hanako@example.com', url: 'http://tulpa.example.com');

    expect($code)->toBe(0)
        ->and($output)->toMatch('~^http://tulpa\.example\.com/reset-password/[0-9a-f]{64}$~m')
        ->and($output)->toContain('期限: 2027-02-01 11:00')
        ->and($output)->toContain(PasswordResetLinkCommand::INSECURE_WARNING)
        ->and(PasswordResetLinkCommand::INSECURE_WARNING)->toContain('暗号化されず')->toContain('途中で読まれる')->toContain('HTTPS を設定')->toContain('APP_URL を https://');
});

test('本番でなければ、http://localhost でも注意なしで出す', function (string $environment) {
    User::factory()->engineer()->createOne(['email' => 'hanako@example.com']);

    [$code, $output] = runResetLink('hanako@example.com', $environment, 'http://localhost');

    expect($code)->toBe(0)
        ->and($output)->toMatch('~^http://localhost/reset-password/[0-9a-f]{64}$~m')
        ->and($output)->not->toContain('注意');
})->with(['local', 'testing', 'staging']);

test('出したことを記録できなければ、リンクは出ず、前のリンクが使えるまま残る', function () {
    User::factory()->engineer()->createOne(['email' => 'hanako@example.com']);
    ResetLink::path('hanako@example.com');
    $before = resetLinkRows();
    Event::listen('eloquent.creating: '.PasswordResetEvent::class, fn () => throw new RuntimeException('記録の失敗（テスト）'));

    expect(fn () => Artisan::call(ResetLink::COMMAND, ['email' => 'hanako@example.com']))->toThrow(PasswordResetFailedException::class)
        ->and(resetLinkRows())->toBe($before);
});

test('処理の途中で例外が起きても、ログとトレースに、リンクの元の値とメールアドレスが無く、どの段で落ちたかは分かる', function (Closure $break, string $step) {
    User::factory()->engineer()->createOne(['email' => 'hanako@example.com']);
    $break();

    [, $log] = TraceLog::capture(function (): void {
        try {
            app(IssuePasswordResetLink::class)->handle('hanako@example.com');
        } catch (Throwable $exception) {
            report($exception);
        }
    });

    // 引数が残る設定で動いたことと、値が伏せられたこと。トレースは文字列の先頭だけを残すので、先頭で探す
    expect($log)->toContain('IssuePasswordResetLink->handle(Object(SensitiveParameterValue))')
        ->and($log)->toContain('段: '.$step.'、')
        ->and(strtolower($log))->not->toContain('hanako')
        ->and($log)->not->toMatch('/[0-9a-f]{12}/')
        ->and($log)->not->toContain('$2y$');
})->with([
    '表を読めない' => [fn () => config(['auth.passwords.users.table' => 'no_such_table']), 'リンクを作る'],
    '人を探せない' => [fn () => DB::beforeExecuting(function (string $sql, array $bindings): void {
        str_contains($sql, 'from `users`') && throw new RuntimeException($sql.json_encode($bindings));
    }), '人を探す'],
    'リンクの行を作れない' => [fn () => DB::beforeExecuting(function (string $sql, array $bindings): void {
        str_starts_with($sql, 'insert into `password_reset_tokens`') && throw new RuntimeException($sql.json_encode($bindings));
    }), 'リンクを作る'],
    'ハッシュを作れない' => [function (): void {
        config(['hashing.bcrypt.rounds' => 99]);
        Hash::forgetDrivers();
    }, 'リンクを作る'],
]);
