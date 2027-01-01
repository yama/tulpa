<?php

use App\Services\Base64Url;
use App\Services\WebPushPrivateKey;
use App\Services\WebPushSettings;
use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\VAPID;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Tests\Support\TraceLog;

// 差戻しのプッシュ通知を使える設定かの判定と、秘密の鍵が出ないこと（ExecPlan 037 U1。access-control-and-roles.md「6.19」）。
// 鍵の実物は書き込まず、テストのたびに作る。鍵を作るコマンドは WebPushKeysCommandTest

// デモ中かを DB から読む（ExecPlan 040 U2）
uses(RefreshDatabase::class);

/**
 * @return array{string, string} その場で作った公開と秘密の鍵
 */
function newWebPushKeys(): array
{
    $keys = VAPID::createVapidKeys();

    return [Arr::string($keys, 'publicKey'), Arr::string($keys, 'privateKey')];
}

function useWebPushSettings(mixed $public, #[SensitiveParameter] mixed $private, string $environment = 'production', string $url = 'https://tulpa.example.com'): WebPushSettings
{
    app()->detectEnvironment(fn (): string => $environment);
    config(['web_push' => ['public_key' => $public, 'private_key' => new WebPushPrivateKey($private)], 'app.url' => $url]);

    return app(WebPushSettings::class);
}

test('コマンドと同じ作り方の鍵で、本番の APP_URL が https:// なら、使える設定で、理由は無い', function () {
    $settings = useWebPushSettings(...newWebPushKeys());

    expect($settings->refusals())->toBe([])
        ->and($settings->isUsable())->toBeTrue();
});

test('鍵がどちらも空なら使えない。空の側ごとに、キーの名前と直し方が出る', function (mixed $empty) {
    [$public, $private] = newWebPushKeys();

    $both = useWebPushSettings($empty, $empty)->refusals();
    $noPublic = useWebPushSettings($empty, $private);
    expect($both)->toHaveCount(2)
        ->and($noPublic->isUsable())->toBeFalse()
        ->and($noPublic->refusals())->toBe([$both[0]])
        ->and($both[0])->toContain('WEB_PUSH_PUBLIC_KEY が空')->toContain('tulpa:web-push-keys');

    $noPrivate = useWebPushSettings($public, $empty);
    expect($noPrivate->isUsable())->toBeFalse()
        ->and($noPrivate->refusals())->toBe([$both[1]])
        ->and($both[1])->toContain('WEB_PUSH_PRIVATE_KEY が空')->toContain('tulpa:web-push-keys');
})->with(['キーが無い' => [null], '空文字' => ['']]);

test('形の違う鍵は、公開でも秘密でも使えない。理由に鍵の値は出ない', function (Closure $break) {
    // + / - _ の入れ替えで必ず変わるよう、- と _ の両方を含む鍵が出るまで作り直す
    do {
        [$public, $private] = newWebPushKeys();
    } while (! str_contains($public, '-') || ! str_contains($public, '_') || ! str_contains($private, '-') || ! str_contains($private, '_'));
    expect(useWebPushSettings($public, $private)->isUsable())->toBeTrue();

    $brokenPublic = $break($public);
    $brokenPrivate = $break($private);
    $refusals = [
        ...useWebPushSettings($brokenPublic, $private)->refusals(),
        ...useWebPushSettings($public, $brokenPrivate)->refusals(),
    ];

    expect($refusals)->toHaveCount(2)
        ->and($refusals[0])->toContain('WEB_PUSH_PUBLIC_KEY の形が正しくありません')
        ->and($refusals[1])->toContain('WEB_PUSH_PRIVATE_KEY の形が正しくありません');
    foreach ([$public, $private, $brokenPublic, $brokenPrivate] as $value) {
        assert(is_string($value));
        expect(implode("\n", $refusals))->not->toContain(substr(trim($value), 0, 15));
    }
})->with([
    '1文字足りない' => [fn (string $key): string => substr($key, 0, -1)],
    '1文字多い' => [fn (string $key): string => $key.'A'],
    '前の空白' => [fn (string $key): string => ' '.$key],
    '後ろの空白' => [fn (string $key): string => $key.' '],
    '後ろの改行' => [fn (string $key): string => $key."\n"],
    '途中の空白' => [fn (string $key): string => substr_replace($key, ' ', 20, 0)],
    '末尾の =' => [fn (string $key): string => $key.'='],
    'base64 の + と /' => [fn (string $key): string => strtr($key, '-_', '+/')],
    '全角の文字' => [fn (string $key): string => substr($key, 0, -3).'鍵'],
    '余りのビットの違う、同じ鍵の別の綴り' => [fn (string $key): string => substr($key, 0, -1).chr(ord(substr($key, -1)) + 1)],
]);

test('長さの違う鍵は、base64url として正しくても使えない', function (int $publicBytes, int $privateBytes, int $count) {
    $refusals = useWebPushSettings(Base64Url::encode(random_bytes(max(1, $publicBytes))), Base64Url::encode(random_bytes(max(1, $privateBytes))))->refusals();

    expect($refusals)->toHaveCount($count)
        ->and(implode($refusals))->toContain('の形が正しくありません');
})->with([
    '公開が短い' => [64, 32, 1],
    '公開が長い' => [66, 32, 1],
    '秘密が短い' => [65, 31, 1],
    '秘密が長い' => [65, 33, 1],
    '公開と秘密を取り違えた' => [32, 65, 2],
]);

test('それぞれ正しい形でも、別の回に作った鍵の組み合わせは使えない。理由に鍵の値は出ない', function () {
    [$public, $private] = newWebPushKeys();
    [$otherPublic, $otherPrivate] = newWebPushKeys();

    foreach ([[$public, $otherPrivate], [$otherPublic, $private]] as $mixed) {
        $settings = useWebPushSettings(...$mixed);
        expect($settings->isUsable())->toBeFalse()
            ->and($settings->refusals())->toBe([WebPushSettings::PAIR_REFUSAL]);
    }
    expect(useWebPushSettings($public, $private)->isUsable())->toBeTrue()
        ->and(useWebPushSettings($otherPublic, $otherPrivate)->isUsable())->toBeTrue();
});

test('長さは正しくても、曲線の上に無い公開の鍵と、範囲の外の秘密の鍵は、例外にならずに使えない', function (string $publicBytes, string $privateBytes) {
    expect(useWebPushSettings(Base64Url::encode($publicBytes), Base64Url::encode($privateBytes))->refusals())->toBe([WebPushSettings::PAIR_REFUSAL]);
})->with([
    '曲線の上に無い' => ["\x04".str_repeat("\xfb\xff", 32), str_repeat("\xfb\xff", 16)],
    '先頭の印が違う' => ["\x02".str_repeat("\x01", 64), str_repeat("\x01", 32)],
    'すべて 0' => [str_repeat("\x00", 65), str_repeat("\x00", 32)],
]);

test('本番の APP_URL が https:// で始まらないか、ホストが localhost なら使えない', function (string $url, array $expected) {
    $settings = useWebPushSettings(...[...newWebPushKeys(), 'url' => $url]);

    expect($settings->refusals())->toBe($expected)
        ->and($settings->isUsable())->toBe($expected === []);
})->with([
    'http' => ['http://tulpa.example.com', [WebPushSettings::HTTPS_REFUSAL]],
    'スキームなし' => ['tulpa.example.com', [WebPushSettings::HTTPS_REFUSAL]],
    'https の localhost' => ['https://localhost', [WebPushSettings::LOCALHOST_REFUSAL]],
    'ポート付きの localhost' => ['https://LOCALHOST:8443/tulpa', [WebPushSettings::LOCALHOST_REFUSAL]],
    'http の localhost' => ['http://localhost', [WebPushSettings::HTTPS_REFUSAL, WebPushSettings::LOCALHOST_REFUSAL]],
    'localhost で始まる別のホスト' => ['https://localhost.example.com', []],
    'サブディレクトリ' => ['https://example.com/tulpa', []],
]);

test('本番以外では、鍵の形が正しければ、http://localhost でも使える設定', function (string $environment) {
    [$public, $private] = newWebPushKeys();

    expect(useWebPushSettings($public, $private, $environment, 'http://localhost')->isUsable())->toBeTrue()
        ->and(useWebPushSettings($public, '', $environment, 'http://localhost')->isUsable())->toBeFalse();
})->with(['local', 'testing', 'staging']);

test('秘密の鍵は、config:show・dump()・var_dump()・print_r()・JSON・引数を残す例外とログのどれにも出ない', function () {
    [$public, $private] = newWebPushKeys();
    $settings = useWebPushSettings($public, $private.'=');
    $key = config('web_push.private_key');

    Artisan::call('config:show', ['config' => 'web_push']);
    $shown = Artisan::output();
    [, $log] = TraceLog::capture(function () use ($settings, $private): void {
        Log::warning('判定', ['refusals' => $settings->refusals(), 'config' => config('web_push')]);
        // 判定と包みの引数に鍵を渡した所で例外になっても、トレースに値が残らない
        foreach ([[$settings, 'keyRefusal', ['WEB_PUSH_PRIVATE_KEY', $private, 'x']], [new Base64Url, 'decode', [$private, 'x']]] as [$object, $method, $arguments]) {
            try {
                (new ReflectionMethod($object, $method))->invokeArgs($object, $arguments);
            } catch (TypeError $error) {
                // 失敗した呼び出しそのもの（一番上の行）だけを見る。その下は、このテストが鍵を渡した行
                Log::warning($error->getMessage()."\n".strtok($error->getTraceAsString(), "\n"));
            }
        }
        report(new RuntimeException('鍵を使う処理の失敗（テスト）'));
    });

    ob_start();
    var_dump($key);
    $varDump = (string) ob_get_clean();
    $dump = (string) (new CliDumper)->dump((new VarCloner)->cloneVar(['web_push' => config('web_push')]), true);

    expect($shown)->toContain($public)->toContain(WebPushPrivateKey::class)
        ->and($dump)->toContain($public)->toContain('（出さない）')
        ->and($log)->toContain('WEB_PUSH_PRIVATE_KEY の形が正しくありません')->toContain('SensitiveParameterValue');
    foreach ([$shown, $log, $dump, $varDump, print_r($key, true), json_encode($key, JSON_THROW_ON_ERROR)] as $text) {
        expect($text)->not->toContain(substr($private, 0, 15));
    }
});

test('.env の値から作った設定は、設定のキャッシュと同じ書き出しと読み戻しをしても、同じ鍵のまま', function () {
    [, $private] = newWebPushKeys();

    $restored = eval('return '.var_export(['private_key' => new WebPushPrivateKey($private)], true).';');

    assert(is_array($restored) && $restored['private_key'] instanceof WebPushPrivateKey);
    expect($restored['private_key']->reveal())->toBe($private);
});

test('.env.example の鍵の行は空で、そのままなら使えない設定。設定は .env の2つのキーから読む', function () {
    $example = Dotenv::parse((string) file_get_contents(base_path('.env.example')));
    expect($example)->toMatchArray(['WEB_PUSH_PUBLIC_KEY' => '', 'WEB_PUSH_PRIVATE_KEY' => '']);
    expect(useWebPushSettings($example['WEB_PUSH_PUBLIC_KEY'], $example['WEB_PUSH_PRIVATE_KEY'])->isUsable())->toBeFalse();

    [$public, $private] = newWebPushKeys();
    $saved = [$_SERVER['WEB_PUSH_PUBLIC_KEY'] ?? null, $_SERVER['WEB_PUSH_PRIVATE_KEY'] ?? null];
    [$_SERVER['WEB_PUSH_PUBLIC_KEY'], $_SERVER['WEB_PUSH_PRIVATE_KEY']] = [$public, $private];
    try {
        $config = require config_path('web_push.php');
    } finally {
        foreach (['WEB_PUSH_PUBLIC_KEY', 'WEB_PUSH_PRIVATE_KEY'] as $index => $name) {
            if ($saved[$index] === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $saved[$index];
            }
        }
    }

    assert(is_array($config) && $config['private_key'] instanceof WebPushPrivateKey);
    expect($config['public_key'])->toBe($public)
        ->and($config['private_key']->reveal())->toBe($private);
});
