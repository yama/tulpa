<?php

// 通知を受け取る端末の登録と、パスワードの決め直しを、別のプロセスで1回だけ行う（PushRegistrationCommitTest が、同時の操作のために動かす）。
// 使い方は Tests\Support\ParallelProcesses。登録は、始める前に読んだユーザー（前のパスワードで認証を通った人）で行う。
// 登録したら「registered」、断られたら「refused」、決め直したら「reset」を出す

use App\Actions\RegisterPushSubscription;
use App\Actions\ResetPassword;
use App\Exceptions\PushSubscriptionRefusedException;
use App\Models\User;
use App\Services\PushDevice;
use App\Services\PushSubscriptionInput;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

require __DIR__.'/../../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var array{config: array<string, mixed>, email: string, reset?: string, register?: string, serverKey?: string} $input */
$input = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
config($input['config']);
$user = User::query()->where('email', $input['email'])->sole();
echo "ready\n";
fgets(STDIN);

if (isset($input['reset'])) {
    $app->make(ResetPassword::class)->handle($input['reset'], $input['email'], 'a-new-password-1234');
    echo 'reset';

    return;
}

try {
    $app->make(RegisterPushSubscription::class)->handle($user, PushSubscriptionInput::fromJson($input['register'] ?? '', $input['serverKey'] ?? ''), PushDevice::newToken());
    echo 'registered';
} catch (PushSubscriptionRefusedException) {
    echo 'refused';
}
