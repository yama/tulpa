<?php

namespace App\Actions;

use App\Models\EngineerLeadMail;

/**
 * 登録1件で送る2通の「送信前」の記録と、受付完了メールの回数（ExecPlan 033 U2）。RegisterEngineerLead が返し、応答の後の送信へ渡す
 */
final class RegisteredLeadMails
{
    /**
     * @param  int|null  $acknowledgementCount  RegistrationAcknowledgementLimit::count() の戻り値
     */
    public function __construct(
        public readonly EngineerLeadMail $notice,
        public readonly EngineerLeadMail $acknowledgement,
        public readonly ?int $acknowledgementCount,
    ) {}
}
