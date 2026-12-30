<?php

namespace App\Actions;

use App\Enums\MailFailureKind;
use App\Enums\PasswordResetEventType;
use App\Exceptions\MailSendFailedException;
use App\Exceptions\PasswordResetFailedException;
use App\Models\PasswordResetEvent;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\Log;

/**
 * パスワードの再設定のメールを1通送り、送れたか、送れなかった種類を記録する（ExecPlan 026 U3）。
 * 「送れた」は、送信サーバーが受け取ったところまで。トランザクションの中から呼ばない（送信を待つ間、行をロックし続けないように）
 */
final class DeliverPasswordResetMail
{
    public function __construct(private readonly Factory $mail) {}

    /**
     * @param  PasswordResetEventType|null  $sent  送れたときに残す記録（null なら、送れなかったときだけ残す）
     * @param  Closure(MailFailureKind): PasswordResetEventType  $failed  送れなかったときに残す記録
     *
     * @throws PasswordResetFailedException 結果を記録できない
     */
    public function handle(User $user, Mailable $message, ?PasswordResetEventType $sent, Closure $failed): void
    {
        try {
            MailSendFailedException::guard(fn () => $this->mail->mailer()->to($user->email)->sendNow($message));
        } catch (MailSendFailedException $exception) {
            $event = $this->record($user, $failed($exception->kind));
            Log::warning('パスワードの再設定のメールを送れなかった', [
                'password_reset_event_id' => $event->id, 'type' => $event->type->value, 'code' => $exception->number,
            ]);

            return;
        }

        if ($sent !== null) {
            $this->record($user, $sent);
        }
    }

    private function record(User $user, PasswordResetEventType $type): PasswordResetEvent
    {
        return PasswordResetFailedException::guard(function (Closure $at) use ($user, $type): PasswordResetEvent {
            $at('送信の結果を記録する');

            return PasswordResetEvent::record($user, $type);
        });
    }
}
