<?php

namespace App\Actions;

use App\Enums\InvitationMailOutcome;
use App\Enums\InvitationMailReason;
use App\Enums\InvitationMailResult;
use App\Models\Invitation;
use App\Services\MailSettings;
use Carbon\CarbonImmutable;

/**
 * 登録リンクのメールの、いちばん新しい1回分の記録（ExecPlan 035 U3。access-control-and-roles.md「6.17」）。招待の行の列に持つ。
 * リンク・宛先・送信サーバーの応答の文は残さない
 */
final class InvitationMailRecord
{
    public function __construct(private readonly MailSettings $settings) {}

    /**
     * 発行か再発行と一緒に保存する値を入れる（保存は呼ぶ側）。送れる設定なら「送信前」、送れない設定なら「送らなかった」。
     * 送れる設定かを見るのはここだけで、送る側（SendInvitationMail）は、この記録に従う
     */
    public function start(Invitation $invitation): void
    {
        $isSendable = $this->settings->isSendable();
        $invitation->mail_result = $isSendable ? InvitationMailResult::Pending : InvitationMailResult::Skipped;
        $invitation->mail_reason = $isSendable ? null : InvitationMailReason::MailUnsendable;
        $invitation->mail_recorded_at = CarbonImmutable::now();
    }

    /**
     * 送った後の結果を付ける。送っている間に、再発行・取り消し・登録が済んでいれば、当たる行が無く、何もしない（新しい版の記録を上書きせず、行を作り直さない）。
     * 行は主キーで決め、ハッシュは同じ行の値として確かめる（InvitationRules のロックの順と同じ）
     */
    public function finish(Invitation $sent, InvitationMailOutcome $outcome): void
    {
        Invitation::query()->whereKey($sent->id)->where('token_hash', $sent->token_hash)->update([
            'mail_result' => $outcome->result(),
            'mail_reason' => $outcome->recordedReason(),
            'mail_recorded_at' => CarbonImmutable::now(),
        ]);
    }
}
