<?php

namespace App\Actions;

use App\Mail\RegistrationNoticeMail;
use App\Models\EngineerLeadMail;
use App\Services\LinkIssuance;
use App\Services\RegistrationNoticeSettings;
use Illuminate\Contracts\Mail\Mailer;

/**
 * 新しい登録があったことを共有アドレスへ知らせ、結果を記録に付ける（ExecPlan 033 U1。access-control-and-roles.md「6.15」）。
 * 登録が確定し、応答を返した後に呼ぶ。例外は外へ出ない（DeliverEngineerLeadMail）
 */
final class SendRegistrationNotice
{
    public function __construct(
        private readonly RegistrationNoticeSettings $settings,
        private readonly LinkIssuance $links,
        private readonly DeliverEngineerLeadMail $deliver,
    ) {}

    public function handle(EngineerLeadMail $record): void
    {
        $this->deliver->handle($record, $this->settings->skipReason(...), fn (Mailer $mailer) => $mailer->to($this->settings->address())->sendNow(new RegistrationNoticeMail(
            $record->recorded_at,
            $this->links->publicUrl('agent.engineers.leads.show', ['engineerLead' => (string) $record->engineer_lead_id]),
        )));
    }
}
