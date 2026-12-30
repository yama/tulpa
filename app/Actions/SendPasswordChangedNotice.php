<?php

namespace App\Actions;

use App\Enums\PasswordResetEventType;
use App\Mail\PasswordChangedMail;
use App\Models\User;
use App\Services\MailSettings;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * パスワードを決め直した本人へ、変わったことをメールで知らせる（ExecPlan 026 U3。access-control-and-roles.md「6.9」）。
 *
 * 決め直しが確定した後に呼ぶ。送れない設定なら何もしない。失敗しても、決め直しは成功のまま（例外を外へ投げない）
 */
final class SendPasswordChangedNotice
{
    public function __construct(private readonly MailSettings $settings, private readonly DeliverPasswordResetMail $delivery) {}

    public function handle(User $user, CarbonImmutable $changedAt): void
    {
        try {
            if (! $this->settings->isSendable()) {
                return;
            }

            $this->delivery->handle(
                $user,
                new PasswordChangedMail($changedAt),
                PasswordResetEventType::NoticeMailSent,
                PasswordResetEventType::noticeMailFailed(...),
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
