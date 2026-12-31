<?php

namespace App\Enums;

/**
 * 登録リンクのメールの結果のうち、招待の行に残すもの（ExecPlan 035 U3。access-control-and-roles.md「6.17」）。その場の画面に出す結果は InvitationMailOutcome
 */
enum InvitationMailResult: string
{
    // まだ結果が無い。送っている途中か、途中で止まった
    case Pending = 'pending';
    // 送信サーバーが受け取った（届いたかは分からない）
    case Sent = 'sent';
    // 送ろうとして、送れなかった
    case Failed = 'failed';
    // 送ろうとしなかった（送れない設定など）
    case Skipped = 'skipped';

    /**
     * 画面の表記
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => '送信前',
            self::Sent => '送った',
            self::Failed => '送れなかった',
            self::Skipped => '送らなかった',
        };
    }
}
