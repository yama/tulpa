<?php

namespace App\Enums;

/**
 * 登録リンクのメールを、送れなかったか送らなかった理由の種類のうち、招待の行に残すもの（ExecPlan 035 U3。access-control-and-roles.md「6.17」）。
 * 送信サーバーの応答の文と宛先は残さず、種類だけを残す
 */
enum InvitationMailReason: string
{
    // 送れなかった: 送信サーバーが断った、送信サーバーへ渡せなかった、暗号化した通信を始められなかった、それ以外（MailFailureKind）
    case Refused = 'refused';
    case Undelivered = 'undelivered';
    case Unencrypted = 'unencrypted';
    case Error = 'error';
    // 送らなかった: 送れない設定（MailSettings）、同じメールアドレスへの上限に達した、その回数を数えられなかった
    case MailUnsendable = 'mail_unsendable';
    case LimitReached = 'limit_reached';
    case Uncounted = 'uncounted';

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
            self::MailUnsendable => 'メールを送れない設定です',
            self::LimitReached => '同じメールアドレスへ送る上限に達しています',
            self::Uncounted => '同じメールアドレスへ送った回数を数えられませんでした',
        };
    }
}
