<?php

namespace App\Console\Commands;

use App\Enums\MailFailureKind;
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

    public const UNENCRYPTED_GUIDE = '送信サーバーと、暗号化した通信を始められませんでした。認証の情報もメールも送っていません。本番では、暗号化（STARTTLS か SMTPS）に対応し、証明書が MAIL_HOST の名前と合う送信サーバーが要ります。.env の MAIL_HOST・MAIL_PORT・MAIL_SCHEME を、送信サーバーの案内と比べてください。';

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
            if ($exception->kind === MailFailureKind::Unencrypted) {
                $this->error(self::UNENCRYPTED_GUIDE);
            }

            return self::FAILURE;
        }

        $this->info(match (true) {
            $this->laravel->environment('production') => '試しのメールを、送信サーバーへ渡しました。届いたかは、受信箱（迷惑メールも）で確かめてください。',
            $settings->isMailpit() => '試しのメールを、開発環境の Mailpit へ渡しました。本番以外なので、メールは外へ送っていません。Mailpit の画面（http://localhost の、.env の FORWARD_MAILPIT_DASHBOARD_PORT のポート）で見られます。',
            default => '本番以外なので、メールは外へ送っていません。MAIL_MAILER が log なら、本文がログ（storage/logs）に出ています。',
        });

        return self::SUCCESS;
    }
}
