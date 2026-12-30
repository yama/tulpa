<?php

namespace App\Console\Commands;

use App\Actions\IssuePasswordResetLink;
use App\Actions\PasswordResetRules;
use App\Exceptions\LinkNotIssuableException;
use App\Models\User;
use App\Services\LinkIssuance;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * サーバーの端末で、再設定リンクを出す（ExecPlan 026 U1。access-control-and-roles.md「6.9」）。使い方は docs/setup/installation.md
 *
 * オーナーを含む誰のリンクも出せる（オーナーがパスワードを忘れたときの最後の手段）。http:// の本番でも、注意を添えて出す
 * （open-questions.md「7.26」）。リンクは端末に出すだけで、どこにも残さない
 */
final class PasswordResetLinkCommand extends Command
{
    public const INSECURE_WARNING = '注意: 本番の URL が https:// で始まる設定になっていません。このリンクと新しいパスワードは暗号化されずに送られ、通信の途中で読まれることがあります。HTTPS を設定し、.env の APP_URL を https:// で始まる URL に直してください。';

    /**
     * @var string
     */
    protected $signature = 'tulpa:password-reset-link {email : パスワードを決め直す人のメールアドレス}';

    /**
     * @var string
     */
    protected $description = 'パスワードを忘れた人に渡す、再設定リンクを出す（前に出したリンクは使えなくなる）';

    public function handle(IssuePasswordResetLink $issue, LinkIssuance $links): int
    {
        $email = $this->argument('email');
        // DB の照合は、アクセント記号や末尾の空白の違う綴りも同じとみなす。別の綴りで人を取り違えないよう、ログインと同じ検査を先に通す
        $validator = Validator::make(['email' => $email], ['email' => User::emailRules()]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $refusal = PasswordResetRules::refusal();
        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        try {
            $issued = $issue->handle($email);
        } catch (LinkNotIssuableException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        if ($issued === null) {
            $this->error('このメールアドレスのユーザーは登録されていません。');

            return self::FAILURE;
        }

        $this->info('再設定リンクを出しました。本人だけに渡してください。1回だけ使え、前に出したリンクは使えなくなりました。');
        $this->line($issued->url);
        $this->line('期限: '.$issued->expiresAt->format('Y-m-d H:i'));
        if ($links->refusal() !== null) {
            $this->warn(self::INSECURE_WARNING);
        }

        return self::SUCCESS;
    }
}
