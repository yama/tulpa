<?php

// 面談のリマインダーを1回手で送るか、自動で送るコマンドを1回動かす（automatic）、別のプロセス（InterviewReminderCommitTest と InterviewReminderAutomaticCommitTest が、同時の操作のために動かす）。使い方は Tests\Support\ParallelProcesses。
// 送ったら「sent 」と、届いた宛先と件名、断られたら「refused 」と文、見込みが無ければ「missing」を出す。コマンドは「exit 」と終了コード、届いた宛先（送った順）を出す。メールは array のメーラーへ渡すだけで、外へは送らない

use App\Actions\SendInterviewReminder;
use App\Exceptions\InterviewReminderNotSentException;
use App\Models\EngineerLead;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;

require __DIR__.'/../../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var array{config: array<string, mixed>, now: string, automatic?: bool, actor?: int, lead?: int, opened?: string} $input */
$input = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
config($input['config']);
RegistrationForm::config(['notification_address' => 'leads@example.com']);
MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
Carbon::setTestNow($input['now']);
if ($input['automatic'] ?? false) {
    echo "ready\n";
    fgets(STDIN);
    echo 'exit '.Artisan::call('tulpa:send-interview-reminders');
    foreach (RegistrationMails::messages() as $message) {
        echo ' '.$message->getTo()[0]->getAddress();
    }
    exit;
}
$actor = User::query()->findOrFail($input['actor'] ?? 0);
$lead = EngineerLead::query()->findOrFail($input['lead'] ?? 0);
echo "ready\n";
fgets(STDIN);

try {
    $app->make(SendInterviewReminder::class)->byHand($actor, $lead, $input['opened'] ?? '');
    foreach (RegistrationMails::messages() as $message) {
        echo 'sent '.$message->getTo()[0]->getAddress().' '.$message->getSubject();
    }
} catch (InterviewReminderNotSentException $exception) {
    echo 'refused '.$exception->getMessage();
} catch (ModelNotFoundException) {
    echo 'missing';
}
