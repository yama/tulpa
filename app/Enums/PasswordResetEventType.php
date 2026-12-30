<?php

namespace App\Enums;

/**
 * パスワードの再設定の記録に残す出来事の種類（ExecPlan 026 U1。access-control-and-roles.md「6.9」）
 */
enum PasswordResetEventType: string
{
    // オーナーか、サーバーの端末が、再設定リンクを出した
    case LinkIssued = 'link_issued';
    // リンクから、本人がパスワードを決め直した
    case Completed = 'completed';
    // 本人がログイン画面から頼み、メールで送る再設定リンクを出した。送れたかは、続く link_mail_ の記録（無ければ、送る途中で止まった）
    case LinkRequested = 'link_requested';
    // 再設定リンクのメールを、送信サーバーが受け取った
    case LinkMailSent = 'link_mail_sent';
    // 再設定リンクのメールを送れなかった（理由の種類ごと。MailFailureKind）
    case LinkMailRefused = 'link_mail_refused';
    case LinkMailUndelivered = 'link_mail_undelivered';
    case LinkMailUnencrypted = 'link_mail_unencrypted';
    case LinkMailError = 'link_mail_error';
    // 決め直したことを知らせるメールを、送信サーバーが受け取った
    case NoticeMailSent = 'notice_mail_sent';
    // 決め直したことを知らせるメールを送れなかった（同じく種類ごと）
    case NoticeMailRefused = 'notice_mail_refused';
    case NoticeMailUndelivered = 'notice_mail_undelivered';
    case NoticeMailUnencrypted = 'notice_mail_unencrypted';
    case NoticeMailError = 'notice_mail_error';

    public static function linkMailFailed(MailFailureKind $kind): self
    {
        return match ($kind) {
            MailFailureKind::Refused => self::LinkMailRefused,
            MailFailureKind::Undelivered => self::LinkMailUndelivered,
            MailFailureKind::Unencrypted => self::LinkMailUnencrypted,
            MailFailureKind::Error => self::LinkMailError,
        };
    }

    public static function noticeMailFailed(MailFailureKind $kind): self
    {
        return match ($kind) {
            MailFailureKind::Refused => self::NoticeMailRefused,
            MailFailureKind::Undelivered => self::NoticeMailUndelivered,
            MailFailureKind::Unencrypted => self::NoticeMailUnencrypted,
            MailFailureKind::Error => self::NoticeMailError,
        };
    }
}
