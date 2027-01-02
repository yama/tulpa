<?php

// 別の人の操作の代わりに、別のプロセスで、最初のオーナーを作る画面を開く・送る、コマンドで作る、合言葉のファイルを用意する（FirstOwnerRaceTest が、ParallelProcesses で動かす）。
// 標準入力の1行目に設定（JSON）を受け取り、用意ができたら「ready」と出す。2行目を受け取ったら始め、結果を1行で出す。
// file_size_limit を渡すと、書けるファイルの大きさをそのバイト数までにする。超えて書くと、書き込みが失敗する（ディスクがいっぱいになった形）。is_killed なら、そこで強制終了される
// log を渡すと、ログをそのファイルに書く。times を渡すと、ファイルを消しながら、その回数だけ用意する

use App\Actions\CreateFirstOwner;
use App\Console\Commands\CreateOwnerCommand;
use App\Exceptions\FirstOwnerPassphraseUnavailableException;
use App\Services\FirstOwnerPassphrase;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Console\Input\ArrayInput;
use Tests\Support\AnsweringOutput;

require __DIR__.'/../../../vendor/autoload.php';

/** @var array{config: array<string, mixed>, action: string, directory: string, input?: array<string, string>, file_size_limit?: int, is_killed?: bool, log?: string, times?: int} $input */
$input = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);

/** @var Application $app */
$app = require __DIR__.'/../../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->instance('request', Request::create('/'));
$kernel->bootstrap();
config([...$input['config'], 'session.driver' => 'array', 'cache.default' => 'array', 'app.debug' => false]);
if (isset($input['log'])) {
    config(['logging.default' => 'single', 'logging.channels.single.path' => $input['log']]);
}
$app->bind(FirstOwnerPassphrase::class, fn (): FirstOwnerPassphrase => new FirstOwnerPassphrase($input['directory']));
echo "ready\n";
fgets(STDIN);

if (! ($input['is_killed'] ?? false)) {
    pcntl_signal(SIGXFSZ, SIG_IGN);
}
// 強制終了のときの記録（core）を、作業ツリーに残さない
posix_setrlimit(POSIX_RLIMIT_CORE, 0, 0);
if (isset($input['file_size_limit']) && ! posix_setrlimit(POSIX_RLIMIT_FSIZE, $input['file_size_limit'], $input['file_size_limit'])) {
    throw new LogicException('書ける大きさの上限を変えられない');
}
$values = $input['input'] ?? [];

if ($input['action'] === 'prepare') {
    $path = $input['directory'].'/'.basename(FirstOwnerPassphrase::PATH);
    // ログが残った時点で、決めた名前のファイルを書き始めていたか
    isset($input['log']) && Event::listen(MessageLogged::class, function () use ($path): void {
        echo file_exists($path) ? "logged-after-write\n" : "logged-before-write\n";
    });
    for ($time = 1; $time <= ($input['times'] ?? 1); $time++) {
        $time > 1 && file_exists($path) && unlink($path);
        try {
            $app->make(FirstOwnerPassphrase::class)->prepare();
            echo "ok\n";
        } catch (FirstOwnerPassphraseUnavailableException $exception) {
            echo $exception->reason."\n";
        } catch (UnexpectedValueException) {
            // ログのファイルを開けない（Monolog）
            echo "log-failed\n";
        }
    }
    exit(0);
}

// link() が無いときの、決めた名前のファイルへ直に書く所だけを動かす。中身は本物の形
if ($input['action'] === 'write') {
    $content = (new ReflectionMethod(FirstOwnerPassphrase::class, 'content'))->invoke(null);
    try {
        (new ReflectionMethod(FirstOwnerPassphrase::class, 'write'))->invoke(null, $input['directory'].'/'.basename(FirstOwnerPassphrase::PATH), $content);
        echo "ok\n";
    } catch (ErrorException) {
        echo "failed\n";
    }
    exit(0);
}

if ($input['action'] === 'command') {
    $output = new AnsweringOutput(array_values($values));
    $command = $app->make(CreateOwnerCommand::class);
    $command->setLaravel($app);
    $command->setInput(new ArrayInput([]));
    $command->setOutput($output);
    echo 'command '.$command->handle($app->make(CreateFirstOwner::class)).' '.trim($output->output())."\n";
    exit(0);
}

$response = $kernel->handle(match ($input['action']) {
    'open' => Request::create('/first-owner'),
    'send' => Request::create('/first-owner', 'POST', $values),
    default => throw new LogicException('知らない操作'),
});
$message = data_get(session('errors'), 'default.messages.owner.0');
echo trim($response->getStatusCode().' '.parse_url((string) $response->headers->get('Location'), PHP_URL_PATH).' '.(is_string($message) ? $message : ''))."\n";
