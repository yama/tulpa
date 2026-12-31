<?php

namespace App\Enums;

/**
 * 見込みエンジニアに結ぶメールの種類（ExecPlan 033 U1・038 U1・U3。access-control-and-roles.md「6.15」「6.20」）
 */
enum EngineerLeadMailType: string
{
    // 新しい登録があったことを、共有アドレスへ知らせる
    case RegistrationNotice = 'registration_notice';
    // 登録を受け付けたことを、登録した人へ知らせる
    case RegistrationAcknowledgement = 'registration_acknowledgement';
    // 面談の予定があることを、担当者（代わりの共有アドレスを含む）へ知らせる
    case InterviewReminderAgent = 'interview_reminder_agent';
    // 面談の予定があることを、見込みエンジニア本人へ知らせる
    case InterviewReminderLead = 'interview_reminder_lead';

    /**
     * 登録を知らせるメールの種類（詳細の「登録のメール」に出すもの）。同じ表に別のメールの種類を足しても、ここには足さない
     *
     * @return list<self>
     */
    public static function registration(): array
    {
        return [self::RegistrationNotice, self::RegistrationAcknowledgement];
    }

    /**
     * 面談のリマインダーの種類（詳細の「面談のリマインダー」に出すもの）
     *
     * @return list<self>
     */
    public static function interviewReminders(): array
    {
        return [self::InterviewReminderAgent, self::InterviewReminderLead];
    }

    /**
     * 種類のまとまりの名前（ログの文の主語）
     */
    public function groupLabel(): string
    {
        return in_array($this, self::registration(), true) ? '登録のメール' : '面談のリマインダー';
    }

    /**
     * 画面の表記
     */
    public function label(): string
    {
        return match ($this) {
            self::RegistrationNotice => '新規登録の通知',
            self::RegistrationAcknowledgement => '受付完了メール',
            self::InterviewReminderAgent => '担当者へ',
            self::InterviewReminderLead => '本人へ',
        };
    }
}
