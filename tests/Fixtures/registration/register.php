<?php

// 登録を1件行い、受付完了メールまで送る、別のプロセス（RegistrationAcknowledgementCommitTest が、同時の登録のために動かす）。
// 標準入力の1行目に設定（JSON）を受け取り、用意ができたら「ready」と出す。2行目を受け取ったら登録し、受付完了メールを渡した数を出す。
// メールは array のメーラーへ渡すだけで、外へは送らない

use App\Actions\RegisterEngineerLead;
use App\Actions\SendRegistrationAcknowledgement;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;
use Tests\Support\RegistrationUploads;

require __DIR__.'/../../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var array{config: array<string, mixed>, ip: string} $input */
$input = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
config($input['config']);
RegistrationForm::config();
MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
echo "ready\n";
fgets(STDIN);

$mails = $app->make(RegisterEngineerLead::class)->handle(RegistrationUploads::content(), $input['ip']);
$app->make(SendRegistrationAcknowledgement::class)->handle($mails->acknowledgement, $mails->acknowledgementCount);
echo count(RegistrationMails::messages(RegistrationMails::ACKNOWLEDGEMENT))."\n";
