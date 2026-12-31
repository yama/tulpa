<?php

// 受付完了メールを1回送り直す、別のプロセス（RegistrationResendCommitTest が、同時の操作のために動かす）。使い方は Tests\Support\ParallelProcesses。
// 送ったら「sent 」と渡した数、断られたら「refused 」と文、見込みが無ければ「missing」を出す。メールは array のメーラーへ渡すだけで、外へは送らない

use App\Actions\ResendRegistrationAcknowledgement;
use App\Exceptions\AcknowledgementNotResentException;
use App\Models\EngineerLead;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;

require __DIR__.'/../../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var array{config: array<string, mixed>, actor: int, lead: int, seen: int} $input */
$input = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
config($input['config']);
RegistrationForm::config();
MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
$actor = User::query()->findOrFail($input['actor']);
$lead = EngineerLead::query()->findOrFail($input['lead']);
echo "ready\n";
fgets(STDIN);

try {
    $app->make(ResendRegistrationAcknowledgement::class)->handle($actor, $lead, $input['seen']);
    echo 'sent '.count(RegistrationMails::messages(RegistrationMails::ACKNOWLEDGEMENT));
} catch (AcknowledgementNotResentException $exception) {
    echo 'refused '.$exception->getMessage();
} catch (ModelNotFoundException) {
    echo 'missing';
}
