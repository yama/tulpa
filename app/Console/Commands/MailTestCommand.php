<?php

namespace App\Console\Commands;

use App\Exceptions\MailSendFailedException;
use App\Models\User;
use App\Services\MailSettings;
use Illuminate\Console\Command;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * 導入者が、メールの設定を確かめるために、試しのメールを1通送る（ExecPlan 026 U2）。使い方は docs/setup/installation.md
 *
 * 失敗の理由は端末にだけ出す。例外を外へ投げないのは、宛先と認証の値をログに残さないため
 */
final class MailTestCommand extends Command
{
    public const SUBJECT = 'Tulpa の試しのメール';

    public const BODY = 'このメールは、Tulpa のメールの設定を確かめるために、サーバーの端末から送られました。届いていれば、設定は正しく動いています。';

    /**
     * @var string
     */
    protected $signature = 'tulpa:mail-test {email : 試しのメールを受け取るメールアドレス（自分のもの）}';

    /**
     * @var string
     */
    protected $description = 'メールの設定を確かめ、試しのメールを1通送る（送れない設定なら、理由をすべて出す）';

    public function handle(MailSettings $settings, Factory $mail): int
    {
        $email = $this->argument('email');
        $validator = Validator::make(['email' => $email], ['email' => User::emailRules()]);
        $problems = [...$validator->errors()->all(), ...$settings->refusals()];
        foreach ($problems as $problem) {
            $this->error(OutputFormatter::escape($problem));
        }
        if ($problems !== []) {
            return self::FAILURE;
        }

        try {
            MailSendFailedException::guard(fn () => $mail->mailer()->raw(self::BODY, function (Message $message) use ($email): void {
                $message->to($email)->subject(self::SUBJECT);
            }));
        } catch (MailSendFailedException $exception) {
            $this->error('試しのメールを送れませんでした。理由: '.OutputFormatter::escape($exception->detail));

            return self::FAILURE;
        }

        $this->info($this->laravel->environment('production')
            ? '試しのメールを、送信サーバーへ渡しました。届いたかは、受信箱（迷惑メールも）で確かめてください。'
            : '本番以外なので、メールは外へ送っていません。MAIL_MAILER が log なら、本文がログ（storage/logs）に出ています。');

        return self::SUCCESS;
    }
}
