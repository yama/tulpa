<?php

namespace App\Enums;

use App\Actions\SendInvitationMail;

/**
 * 登録リンクのメールを送った結果（ExecPlan 035 U1。access-control-and-roles.md「6.17」）。送れなかったものは MailFailureKind の種類ごとに分ける。
 * 送信サーバーの応答の文と宛先は持たない。招待の行に残すのは InvitationMailResult と InvitationMailReason
 */
enum InvitationMailOutcome
{
    // 送信サーバーが受け取った（届いたかは分からない）
    case Sent;
    // 送ろうとして、送れなかった
    case Refused;
    case Undelivered;
    case Unencrypted;
    case Error;
    // 送ろうとしなかった: 送れない設定（MailSettings）、同じメールアドレスへの上限、回数を数えられない
    case Unsendable;
    case LimitReached;
    case Uncountable;

    public static function fromFailure(MailFailureKind $kind): self
    {
        return match ($kind) {
            MailFailureKind::Refused => self::Refused,
            MailFailureKind::Undelivered => self::Undelivered,
            MailFailureKind::Unencrypted => self::Unencrypted,
            MailFailureKind::Error => self::Error,
        };
    }

    /**
     * 招待の行に残す結果
     */
    public function result(): InvitationMailResult
    {
        return match ($this) {
            self::Sent => InvitationMailResult::Sent,
            self::Refused, self::Undelivered, self::Unencrypted, self::Error => InvitationMailResult::Failed,
            self::Unsendable, self::LimitReached, self::Uncountable => InvitationMailResult::Skipped,
        };
    }

    /**
     * 招待の行に残す理由の種類
     */
    public function recordedReason(): ?InvitationMailReason
    {
        return match ($this) {
            self::Sent => null,
            self::Refused => InvitationMailReason::Refused,
            self::Undelivered => InvitationMailReason::Undelivered,
            self::Unencrypted => InvitationMailReason::Unencrypted,
            self::Error => InvitationMailReason::Error,
            self::Unsendable => InvitationMailReason::MailUnsendable,
            self::LimitReached => InvitationMailReason::LimitReached,
            self::Uncountable => InvitationMailReason::Uncounted,
        };
    }

    /**
     * 画面に出す、起きたこと
     */
    public function summary(): string
    {
        return match ($this) {
            self::Sent => '登録リンクのメールを、本人へ送りました。',
            self::Refused, self::Undelivered, self::Unencrypted, self::Error => '登録リンクのメールを送れませんでした。',
            self::Unsendable, self::LimitReached, self::Uncountable => '登録リンクのメールは送っていません。',
        };
    }

    /**
     * 画面に出す、送れなかったか送らなかった理由。送ったなら null
     */
    public function reason(): ?string
    {
        return match ($this) {
            self::Sent => null,
            self::Refused => '送信サーバーが断りました（メールアドレスが無い、認証が通らないなど）。',
            self::Undelivered => '送信サーバーへ渡せませんでした（つながらない、応答が無いなど）。',
            self::Unencrypted => '送信サーバーと、暗号化した通信を始められませんでした。',
            self::Error => 'メールを作れませんでした（メールアドレスの形が合わないなど）。',
            self::Unsendable => 'メールを送れない設定です。',
            self::LimitReached => '同じメールアドレスへ送れるのは、1時間に'.SendInvitationMail::MAILS_PER_HOUR.'通までです。',
            self::Uncountable => '送った回数を数えられませんでした（上限を超えて送らないよう、止めました）。',
        };
    }
}
