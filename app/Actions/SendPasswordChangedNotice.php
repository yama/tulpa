<?php

namespace App\Actions;

use App\Enums\PasswordResetEventType;
use App\Exceptions\PasswordResetFailedException;
use App\Mail\PasswordChangedMail;
use App\Models\User;
use App\Services\MailSettings;
use Carbon\CarbonImmutable;
use Closure;
use Throwable;

/**
 * パスワードを決め直した本人へ、変わったことをメールで知らせる（ExecPlan 026 U3。access-control-and-roles.md「6.9」）。
 *
 * 決め直しが確定した後に呼ぶ。送れない設定なら何もしない。失敗しても、決め直しは成功のまま（例外を外へ投げない）
 */
final class SendPasswordChangedNotice
{
    public function __construct(private readonly MailSettings $settings, private readonly DeliverPasswordResetMail $delivery) {}

    public function handle(int $userId, CarbonImmutable $changedAt): void
    {
        try {
            if (! $this->settings->isSendable()) {
                return;
            }
            $user = PasswordResetFailedException::guard(function (Closure $at) use ($userId): User {
                $at('知らせる人を探す');

                return User::query()->whereKey($userId)->firstOrFail(['id', 'email']);
            });

            $this->delivery->handle(
                $user,
                new PasswordChangedMail($changedAt),
                null,
                PasswordResetEventType::noticeMailFailed(...),
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
