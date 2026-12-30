<?php

namespace App\Actions;

use App\Enums\EngineerLeadMailReason;
use App\Mail\RegistrationAcknowledgementMail;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Services\EngineerRegistrationSettings;
use App\Services\MailSettings;
use App\Services\RegistrationAcknowledgementLimit;
use Illuminate\Contracts\Mail\Mailer;

/**
 * 登録した人へ、受け付けたことを知らせ、結果を記録に付ける（ExecPlan 033 U2。access-control-and-roles.md「6.15」）。
 * 登録が確定し、応答を返した後に呼ぶ。例外は外へ出ない（DeliverEngineerLeadMail）。
 * 宛先は、登録された見込みの行から id で読む（メールアドレスでは調べない）
 */
final class SendRegistrationAcknowledgement
{
    public function __construct(
        private readonly MailSettings $mail,
        private readonly EngineerRegistrationSettings $settings,
        private readonly DeliverEngineerLeadMail $deliver,
    ) {}

    /**
     * @param  int|null  $count  RegistrationAcknowledgementLimit::count() の戻り値
     */
    public function handle(EngineerLeadMail $record, ?int $count): void
    {
        $skipReason = fn (): ?EngineerLeadMailReason => match (true) {
            ! $this->mail->isSendable() => EngineerLeadMailReason::MailUnsendable,
            // 数えられなければ、上限を越えないと言えないので送らない
            $count === null => EngineerLeadMailReason::Uncounted,
            $count > RegistrationAcknowledgementLimit::MAX => EngineerLeadMailReason::LimitReached,
            default => null,
        };

        $this->deliver->handle($record, $skipReason, fn (Mailer $mailer) => $mailer
            ->to(EngineerLead::query()->whereKey($record->engineer_lead_id)->valueOrFail('email'))
            ->sendNow(new RegistrationAcknowledgementMail($record->recorded_at, $this->settings->companyName(), $this->settings->contact())));
    }
}
