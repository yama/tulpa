<?php

namespace App\Actions;

use App\Enums\PasswordResetEventType;
use App\Mail\PasswordResetLinkMail;
use App\Services\MailSettings;
use SensitiveParameter;
use Throwable;

/**
 * ログイン画面から頼まれた再設定リンクを、メールで送る（ExecPlan 026 U3。access-control-and-roles.md「6.9」）。
 *
 * 応答を返した後に呼ぶ。登録の有無・間隔と上限・失敗のどれも、呼ぶ側へ返さない（画面に出せば、登録の有無が分かるため）。
 * 例外も外へ投げない。応答を返しきれない構成では、エラーの画面が続けて出て、登録の有無が分かるため
 */
final class SendPasswordResetMail
{
    public function __construct(
        private readonly MailSettings $settings,
        private readonly IssuePasswordResetLink $links,
        private readonly DeliverPasswordResetMail $delivery,
    ) {}

    public function handle(#[SensitiveParameter] string $email): void
    {
        try {
            if (! $this->settings->isSendable()) {
                return;
            }
            $issued = $this->links->forMail($email);
            if ($issued === null) {
                return;
            }

            $this->delivery->handle(
                $issued->user,
                new PasswordResetLinkMail($issued->url, $issued->expiresAt),
                PasswordResetEventType::LinkMailSent,
                PasswordResetEventType::linkMailFailed(...),
            );
        } catch (Throwable $exception) {
            // どれも、値を持たない例外（PasswordResetFailedException）
            report($exception);
        }
    }
}
