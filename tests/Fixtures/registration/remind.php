<?php

// 面談のリマインダーを1回手で送る、別のプロセス（InterviewReminderCommitTest が、同時の操作のために動かす）。使い方は Tests\Support\ParallelProcesses。
// 送ったら「sent 」と、届いた宛先と件名、断られたら「refused 」と文、見込みが無ければ「missing」を出す。メールは array のメーラーへ渡すだけで、外へは送らない

use App\Actions\SendInterviewReminder;
use App\Exceptions\InterviewReminderNotSentException;
use App\Models\EngineerLead;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;

require __DIR__.'/../../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var array{config: array<string, mixed>, now: string, actor: int, lead: int, opened: string} $input */
$input = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
config($input['config']);
RegistrationForm::config(['notification_address' => 'leads@example.com']);
MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
Carbon::setTestNow($input['now']);
$actor = User::query()->findOrFail($input['actor']);
$lead = EngineerLead::query()->findOrFail($input['lead']);
echo "ready\n";
fgets(STDIN);

try {
    $app->make(SendInterviewReminder::class)->byHand($actor, $lead, $input['opened']);
    foreach (RegistrationMails::messages() as $message) {
        echo 'sent '.$message->getTo()[0]->getAddress().' '.$message->getSubject();
    }
} catch (InterviewReminderNotSentException $exception) {
    echo 'refused '.$exception->getMessage();
} catch (ModelNotFoundException) {
    echo 'missing';
}
