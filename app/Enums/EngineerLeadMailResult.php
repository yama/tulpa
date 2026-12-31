<?php

namespace App\Enums;

/**
 * 見込みエンジニアに結ぶメールの結果（ExecPlan 033 U1。access-control-and-roles.md「6.15」）
 */
enum EngineerLeadMailResult: string
{
    // まだ結果が無い。応答の後の処理が動く前か、送っている途中か、途中で止まった
    case Pending = 'pending';
    // 送信サーバーが受け取った（届いたかは分からない）
    case Sent = 'sent';
    // 送ろうとして、送れなかった
    case Failed = 'failed';
    // 送ろうとしなかった（設定が足りないなど）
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
