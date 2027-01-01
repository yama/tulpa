<?php

// 別の人の要求の代わりに、別のプロセスで、デモを始める・リセットする・クライアントを登録する・登録フォームから送る（DemoRaceTest・DemoStartTest が、ParallelProcesses で動かす）。
// 標準入力の1行目に設定（JSON）を受け取り、用意ができたら「ready」と出す。2行目を受け取ったら要求を送り、「状態コード 移る先 知らせか誤りの文」を出す。
// action が start-without-faker なら、開発用の依存（Faker）を読み込めない状態で、操作を直に呼ぶ

use App\Actions\StartDemo;
use App\Http\Controllers\Owner\DemoController;
use App\Models\User;
use App\View\Notice;
use Composer\Autoload\ClassLoader;
use Faker\Generator;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

require __DIR__.'/../../../vendor/autoload.php';

/** @var array{config: array<string, mixed>, action: string, owner: int, seen?: string, now: string, input?: array<string, mixed>, registration?: array<string, mixed>} $input */
$input = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
if ($input['action'] === 'start-without-faker') {
    // 本番（composer install --no-dev）と同じく、Faker を見つからなくする
    foreach (ClassLoader::getRegisteredLoaders() as $loader) {
        $loader->unregister();
        spl_autoload_register(function (string $class) use ($loader): void {
            if (! str_starts_with($class, 'Faker\\')) {
                $loader->loadClass($class);
            }
        });
    }
    if (class_exists(Generator::class)) {
        throw new LogicException('Faker を外せていない');
    }
}

/** @var Application $app */
$app = require __DIR__.'/../../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->instance('request', Request::create('/'));
$kernel->bootstrap();
config([...$input['config'], 'session.driver' => 'array', 'cache.default' => 'array']);
Carbon::setTestNow($input['now']);
$owner = User::query()->findOrFail($input['owner']);
echo "ready\n";
fgets(STDIN);

if ($input['action'] === 'start-without-faker') {
    $app->detectEnvironment(fn (): string => 'production');
    $app->make(StartDemo::class)->handle($owner);
    echo "started\n";
    exit(0);
}

if ($input['action'] === 'register') {
    config(['engineer_registration' => $input['registration'] ?? []]);
} else {
    auth()->setUser($owner);
}
$response = $kernel->handle(match ($input['action']) {
    'start' => Request::create('/owner/demo', 'POST'),
    'reset' => Request::create('/owner/demo', 'DELETE', ['confirmed' => '1', 'seen' => $input['seen'] ?? '']),
    'client' => Request::create('/agent/clients', 'POST', ['name' => '本物の株式会社', 'address' => '', 'notes' => '']),
    'register' => Request::create('/engineer-registration', 'POST', $input['input'] ?? []),
    default => throw new LogicException('知らない操作'),
});
// 応答の後の誤りは、保存した形（配列）になっている
$message = session(Notice::SESSION_KEY) ?? data_get(session('errors'), 'default.messages.'.DemoController::ERROR.'.0');
echo trim($response->getStatusCode().' '.parse_url((string) $response->headers->get('Location'), PHP_URL_PATH).' '.(is_string($message) ? $message : ''))."\n";
