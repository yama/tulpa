<?php

namespace App\Actions;

use App\Enums\EngineerLeadMailReason;
use App\Enums\EngineerLeadMailResult;
use App\Exceptions\MailSendFailedException;
use App\Mail\RegistrationNoticeMail;
use App\Models\EngineerLeadMail;
use App\Services\LinkIssuance;
use App\Services\RegistrationNoticeSettings;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 新しい登録があったことを共有アドレスへ知らせ、結果を記録に付ける（ExecPlan 033 U1。access-control-and-roles.md「6.15」）。
 *
 * - 登録が確定し、応答を返した後に呼ぶ。登録のロックとトランザクションの間は、送信サーバーと通信しない
 * - 送れなくても登録は成功のまま。例外を外へ投げない（続く処理を止めないように）
 * - 見込みが先に消されていれば送らない。送っている間に消されたら、記録を作り直さない
 * - ログには、id と種類だけを残す。宛先と送信サーバーの応答は残さない
 */
final class SendRegistrationNotice
{
    public function __construct(
        private readonly RegistrationNoticeSettings $settings,
        private readonly LinkIssuance $links,
        private readonly Factory $mail,
    ) {}

    public function handle(EngineerLeadMail $record): void
    {
        try {
            $this->send($record);
        } catch (Throwable $exception) {
            // 記録は「送信前」のまま残り、画面では、時間がたつと送れたか分からないと出る。例外の文には値が入りうるので、種類だけを残す
            Log::error('登録のメールの処理に失敗した', [...self::context($record), 'exception_type' => $exception::class, 'code' => $exception->getCode()]);
        }
    }

    private function send(EngineerLeadMail $record): void
    {
        $skipReason = $this->settings->skipReason();
        if ($skipReason !== null) {
            $record->finish(EngineerLeadMailResult::Skipped, $skipReason);

            return;
        }
        if (! $record->isStillPending()) {
            return;
        }

        try {
            MailSendFailedException::guard(fn () => $this->mail->mailer()->to($this->settings->address())->sendNow(new RegistrationNoticeMail(
                $record->recorded_at,
                $this->links->publicUrl('agent.engineers.leads.show', ['engineerLead' => (string) $record->engineer_lead_id]),
            )));
        } catch (MailSendFailedException $exception) {
            $reason = EngineerLeadMailReason::fromFailure($exception->kind);
            $record->finish(EngineerLeadMailResult::Failed, $reason);
            Log::warning('登録のメールを送れなかった', [...self::context($record), 'reason' => $reason->value]);

            return;
        }

        $record->finish(EngineerLeadMailResult::Sent);
    }

    /**
     * @return array<string, int|string>
     */
    private static function context(EngineerLeadMail $record): array
    {
        return ['engineer_lead_id' => $record->engineer_lead_id, 'engineer_lead_mail_id' => $record->id, 'type' => $record->type->value];
    }
}
