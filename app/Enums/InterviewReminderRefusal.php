<?php

namespace App\Enums;

use App\Models\EngineerLeadMail;
use LogicException;

/**
 * 面談のリマインダーを送れない理由（ExecPlan 038 U1。access-control-and-roles.md「6.20」）。DB に残すのは、自動で送らなかったときの3つだけ（skipReason()）
 */
enum InterviewReminderRefusal
{
    case NotScheduled;
    case NotPursued;
    case Registered;
    case TooEarly;
    case Started;
    case Sending;
    case AlreadySent;
    case MailUnsendable;
    case RecipientMissing;
    case SenderMissing;

    /**
     * 画面の表記
     */
    public function message(): string
    {
        return match ($this) {
            self::NotScheduled => '面談の確定日時が無いので、リマインダーは送れません。',
            self::NotPursued => '見送りの人なので、リマインダーは送れません。',
            self::Registered => '正式登録済みなので、リマインダーは送れません。',
            self::TooEarly => 'リマインダーは、面談の前日の0:00から送れます。',
            self::Started => '面談の時刻になったので、リマインダーは送れません。',
            self::Sending => 'リマインダーを送っている途中です。'.EngineerLeadMail::UNKNOWN_AFTER_MINUTES.'分たっても結果が付かなければ、もう一度送れます。',
            self::AlreadySent => '今の確定日時の面談のリマインダーは、送ってあります。確定日時が変わるか、まだ送っていない送り方に変えると、また送れます。',
            self::MailUnsendable => 'メールを送れない設定なので、リマインダーを送れません。',
            self::RecipientMissing => '知らせる相手が居ないので、リマインダーを送れません。有効なエージェントかオーナーを担当者にするか、設定（.env）の共有アドレスを直すと、送れます。',
            self::SenderMissing => '会社名か問い合わせ先の設定が無いので、本人へリマインダーを送れません。',
        };
    }

    /**
     * 自動の送信が「送らなかった」の記録に付ける、理由の種類。記録を残すのは、設定か知らせる相手が足りないときだけ
     */
    public function skipReason(): EngineerLeadMailReason
    {
        return match ($this) {
            self::MailUnsendable => EngineerLeadMailReason::MailUnsendable,
            self::RecipientMissing => EngineerLeadMailReason::RecipientMissing,
            self::SenderMissing => EngineerLeadMailReason::SenderMissing,
            default => throw new LogicException("記録を残さない理由: {$this->name}"),
        };
    }
}
