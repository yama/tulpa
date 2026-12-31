<?php

namespace App\Actions;

use App\Enums\EngineerLeadMailReason;
use App\Mail\RegistrationAcknowledgementMail;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Services\EngineerRegistrationSettings;
use App\Services\MailSettings;
use App\Services\RegistrationAcknowledgementLimit;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Mail\Mailer;

/**
 * 登録した人へ、受け付けたことを知らせ、結果を記録に付ける（ExecPlan 033 U2。access-control-and-roles.md「6.15」）。
 * 登録したときの分は、登録が確定し、応答を返した後に呼ぶ。手で送り直す分（U3）は、記録が確定した後に呼ぶ。例外は外へ出ない（DeliverEngineerLeadMail）。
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
     * 登録したときに、自動で送る
     *
     * @param  int|null  $count  RegistrationAcknowledgementLimit::count() の戻り値
     */
    public function handle(EngineerLeadMail $record, ?int $count): void
    {
        $this->send($record, $record->recorded_at, fn (): ?EngineerLeadMailReason => match (true) {
            ! $this->mail->isSendable() => EngineerLeadMailReason::MailUnsendable,
            // 数えられなければ、上限を越えないと言えないので送らない
            $count === null => EngineerLeadMailReason::Uncounted,
            $count > RegistrationAcknowledgementLimit::MAX => EngineerLeadMailReason::LimitReached,
            default => null,
        });
    }

    /**
     * 手で送り直す。24時間の上限は見ない。文の日時は、送り直した日時でなく、登録の日時にする
     */
    public function resend(EngineerLeadMail $record, CarbonInterface $registeredAt): void
    {
        $this->send($record, $registeredAt, fn (): ?EngineerLeadMailReason => $this->mail->isSendable() ? null : EngineerLeadMailReason::MailUnsendable);
    }

    /**
     * @param  Closure(): ?EngineerLeadMailReason  $skipReason
     */
    private function send(EngineerLeadMail $record, CarbonInterface $registeredAt, Closure $skipReason): void
    {
        $this->deliver->handle($record, $skipReason, fn (Mailer $mailer) => $mailer
            ->to(EngineerLead::query()->whereKey($record->engineer_lead_id)->valueOrFail('email'))
            ->sendNow(new RegistrationAcknowledgementMail($registeredAt, $this->settings->companyName(), $this->settings->contact())));
    }
}
