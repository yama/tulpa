<?php

use App\Console\Commands\WebPushKeysCommand;
use App\Services\WebPushPrivateKey;
use App\Services\WebPushSettings;
use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\TraceLog;

// 差戻しのプッシュ通知の鍵を作るコマンド（ExecPlan 037 U1。access-control-and-roles.md「6.19」）

// デモ中かを DB から読む（ExecPlan 040 U2）
uses(RefreshDatabase::class);

/**
 * 端末と同じくカーネルを通して実行し、質問には $typed を打つ
 *
 * @param  array<string, mixed>  $parameters
 * @return array{int, string} 終了コードと出力
 */
function runWebPushKeys(string $typed = '', array $parameters = []): array
{
    $stream = fopen('php://memory', 'r+');
    if ($stream === false) {
        throw new RuntimeException('入力を用意できない');
    }
    fwrite($stream, $typed);
    rewind($stream);
    $input = new ArrayInput(['command' => 'tulpa:web-push-keys', ...$parameters]);
    $input->setStream($stream);
    $output = new BufferedOutput;
    $code = app(ConsoleKernel::class)->handle($input, $output);

    return [$code, $output->fetch()];
}

/**
 * 出力から、.env に貼る行だけを読む
 *
 * @return array<string, string|null>
 */
function printedWebPushKeys(string $output): array
{
    preg_match_all('/^WEB_PUSH_.*$/m', $output, $lines);

    return Dotenv::parse(implode("\n", $lines[0]));
}

/**
 * @param  array<string, string|null>  $keys
 */
function pasteWebPushKeys(array $keys): void
{
    config(['web_push' => ['public_key' => $keys['WEB_PUSH_PUBLIC_KEY'] ?? null, 'private_key' => new WebPushPrivateKey($keys['WEB_PUSH_PRIVATE_KEY'] ?? null)]]);
}

test('対話の端末で実行すると、公開と秘密の鍵の2行が出る。貼ると使える設定になり、もう一度実行すると違う鍵が出る', function () {
    [$code, $output] = runWebPushKeys();
    $keys = printedWebPushKeys($output);

    expect($code)->toBe(0)
        ->and(array_keys($keys))->toBe(['WEB_PUSH_PUBLIC_KEY', 'WEB_PUSH_PRIVATE_KEY'])
        ->and(substr_count($output, (string) $keys['WEB_PUSH_PRIVATE_KEY']))->toBe(1)
        ->and(app(WebPushSettings::class)->isUsable())->toBeFalse();

    pasteWebPushKeys($keys);
    expect(app(WebPushSettings::class)->refusals())->toBe([]);

    [, $second] = runWebPushKeys("yes\n");
    $other = printedWebPushKeys($second);
    expect($other)->toHaveCount(2)
        ->and($other['WEB_PUSH_PUBLIC_KEY'])->not->toBe($keys['WEB_PUSH_PUBLIC_KEY'])
        ->and($other['WEB_PUSH_PRIVATE_KEY'])->not->toBe($keys['WEB_PUSH_PRIVATE_KEY']);
});

test('コマンドは .env も DB も変えず、鍵をログに残さない', function () {
    $env = fn (): string|false => is_file(base_path('.env')) ? file_get_contents(base_path('.env')) : false;
    $before = $env();
    $queries = 0;
    Event::listen(QueryExecuted::class, function () use (&$queries): void {
        $queries++;
    });

    [[$code, $output], $log] = TraceLog::capture(fn (): array => runWebPushKeys());

    $keys = printedWebPushKeys($output);
    expect($code)->toBe(0)
        ->and($env())->toBe($before)
        ->and($queries)->toBe(0)
        ->and($log)->not->toContain(substr((string) $keys['WEB_PUSH_PRIVATE_KEY'], 0, 15))
        ->and($log)->not->toContain(substr((string) $keys['WEB_PUSH_PUBLIC_KEY'], 0, 15));
});

test('鍵が設定済みなら（片方だけ・形の違う値でも）、全員が受け取り直すことになると出して聞く。「いいえ」と、何も打たない Enter なら鍵を出さない', function (string $public, string $private, string $typed) {
    config(['web_push' => ['public_key' => $public, 'private_key' => new WebPushPrivateKey($private)]]);

    [$code, $output] = runWebPushKeys($typed);

    expect($code)->toBe(0)
        ->and($output)->toContain(WebPushKeysCommand::REPLACE_WARNING)->toContain(WebPushKeysCommand::REPLACE_QUESTION)
        ->and(WebPushKeysCommand::REPLACE_WARNING)->toContain('全員が、もう一度受け取ると選び直す')
        ->and($output)->toContain('鍵は作っていません')
        ->and($output)->not->toContain('WEB_PUSH_');
})->with([
    '両方' => ['public-in-env', 'private-in-env', "no\n"],
    '公開だけ' => ['public-in-env', '', "no\n"],
    '秘密だけ' => ['', 'private-in-env', "no\n"],
    'Enter だけ' => ['public-in-env', 'private-in-env', "\n"],
]);

test('--no-interaction では、鍵の有無によらず、理由を出して終了コード 1。鍵は出ない', function (string $public) {
    config(['web_push' => ['public_key' => $public, 'private_key' => new WebPushPrivateKey('')]]);

    [$code, $output] = runWebPushKeys("yes\n", ['--no-interaction' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain(WebPushKeysCommand::NOT_INTERACTIVE)
        ->and($output)->not->toContain('WEB_PUSH_');
})->with(['鍵なし' => [''], '鍵あり' => ['public-in-env']]);

test('--no-interaction が無くても、端末につながっていない実行（Cron・パイプ）では、理由を出して終了コード 1', function () {
    $result = Process::path(base_path())->env(['APP_ENV' => 'local'])->input('yes')->run([PHP_BINARY, 'artisan', 'tulpa:web-push-keys']);

    expect($result->exitCode())->toBe(1)
        ->and($result->output())->toContain('対話のできる端末から')
        ->and($result->output())->not->toContain('WEB_PUSH_');
});
