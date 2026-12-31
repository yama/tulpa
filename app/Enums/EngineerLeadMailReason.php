<?php

namespace App\Enums;

/**
 * 見込みエンジニアに結ぶメールを、送れなかったか送らなかった理由の種類（ExecPlan 033 U1。access-control-and-roles.md「6.15」）。
 * 送信サーバーの応答の文と宛先は残さず、種類だけを残す
 */
enum EngineerLeadMailReason: string
{
    // 送れなかった: 送信サーバーが断った、送信サーバーへ渡せなかった、暗号化した通信を始められなかった、それ以外（MailFailureKind）
    case Refused = 'refused';
    case Undelivered = 'undelivered';
    case Unencrypted = 'unencrypted';
    case Error = 'error';
    // 送らなかった: 共有アドレスが無い、共有アドレスの形が違う、メールを送れない設定（MailSettings）、
    // 同じメールアドレスへの上限に達した、その回数を数えられなかった（RegistrationAcknowledgementLimit）
    case AddressMissing = 'address_missing';
    case AddressInvalid = 'address_invalid';
    case MailUnsendable = 'mail_unsendable';
    case LimitReached = 'limit_reached';
    case Uncounted = 'uncounted';
    // 送らなかった: 面談を知らせる相手が居ない（担当者にも共有アドレスにも送れない。ExecPlan 038 U1。記録に付くのは自動の送信だけ）
    case RecipientMissing = 'recipient_missing';
    // 送らなかった: 本人へのメールに書く、会社名か問い合わせ先の設定が無い（ExecPlan 038 U3。記録に付くのは自動の送信だけ）
    case SenderMissing = 'sender_missing';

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
     * 画面の表記
     */
    public function label(): string
    {
        return match ($this) {
            self::Refused => '送信サーバーが断りました',
            self::Undelivered => '送信サーバーへ渡せませんでした',
            self::Unencrypted => '送信サーバーと、暗号化した通信を始められませんでした',
            self::Error => 'メールを作れないなど、ほかの理由です',
            self::AddressMissing => '共有アドレスの設定がありません',
            self::AddressInvalid => '共有アドレスの形が違います',
            self::MailUnsendable => 'メールを送れない設定です',
            self::LimitReached => '同じメールアドレスへ送る上限（24時間に2通）に達しています',
            self::Uncounted => '同じメールアドレスへ送った回数を数えられませんでした',
            self::RecipientMissing => '知らせる相手が居ません（担当者にも共有アドレスにも送れません）',
            self::SenderMissing => '会社名か問い合わせ先の設定がありません',
        };
    }
}
