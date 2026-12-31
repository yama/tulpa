<?php

namespace App\Actions;

use App\Enums\EngineerLeadMailReason;
use App\Enums\EngineerLeadMailResult;
use App\Exceptions\MailSendFailedException;
use App\Models\EngineerLeadMail;
use Closure;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 「送信前」の記録のあるメールを1通送り、結果を記録に付ける（ExecPlan 033。access-control-and-roles.md「6.15」）。面談のリマインダーも同じ（ExecPlan 038。同「6.20」）。
 *
 * - 記録が確定した後に呼ぶ（登録したときの分は、応答を返した後）。見込みの行のロックとトランザクションの間は、送信サーバーと通信しない
 * - 送れなくても登録は成功のまま。例外を外へ投げない（続くもう1通を止めないように）
 * - 見込みが先に消されていれば送らない。送っている間に消されたら、記録を作り直さない
 * - ログには、id と種類だけを残す。宛先と送信サーバーの応答は残さない
 */
final class DeliverEngineerLeadMail
{
    public function __construct(private readonly Factory $mail) {}

    /**
     * @param  Closure(): ?EngineerLeadMailReason  $skipReason  送らない理由（送るなら null）を返す
     * @param  Closure(Mailer): mixed  $send
     */
    public function handle(EngineerLeadMail $record, Closure $skipReason, Closure $send): void
    {
        try {
            $this->deliver($record, $skipReason, $send);
        } catch (Throwable $exception) {
            // 記録は「送信前」のまま残り、画面では、時間がたつと送れたか分からないと出る。例外の文には値が入りうるので、種類だけを残す
            Log::error("{$record->type->groupLabel()}の処理に失敗した", [...self::context($record), 'exception_type' => $exception::class, 'code' => $exception->getCode()]);
        }
    }

    /**
     * @param  Closure(): ?EngineerLeadMailReason  $skipReason
     * @param  Closure(Mailer): mixed  $send
     */
    private function deliver(EngineerLeadMail $record, Closure $skipReason, Closure $send): void
    {
        $reason = $skipReason();
        if ($reason !== null) {
            $record->finish(EngineerLeadMailResult::Skipped, $reason);

            return;
        }
        if (! $record->isStillPending()) {
            return;
        }

        try {
            MailSendFailedException::guard(fn () => $send($this->mail->mailer()));
        } catch (MailSendFailedException $exception) {
            $reason = EngineerLeadMailReason::fromFailure($exception->kind);
            $record->finish(EngineerLeadMailResult::Failed, $reason);
            Log::warning("{$record->type->groupLabel()}を送れなかった", [...self::context($record), 'reason' => $reason->value]);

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
