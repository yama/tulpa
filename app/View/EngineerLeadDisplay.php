<?php

namespace App\View;

use App\Actions\SaveEngineerLeadStatus;
use App\Enums\EngineerLeadStatus;
use App\Enums\FirstContactMethod;
use App\Enums\InterviewReminderMode;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Services\InterviewReminderRules;
use Carbon\CarbonInterface;

/**
 * 見込みエンジニアの画面に出す値の表記（ExecPlan 028 U1）
 */
final class EngineerLeadDisplay
{
    /** 日時や同意の記録が無いときの表記 */
    public const NOT_RECORDED = '記録なし';

    /** 担当者がいないときの表記 */
    public const UNASSIGNED = '未定';

    /** 面談の候補日時と確定日時の、詳細の見出し */
    public const INTERVIEW = '初回面談';

    /** 面談のリマインダーの、詳細の見出し（ExecPlan 038 U1） */
    public const INTERVIEW_REMINDER = '面談のリマインダー';

    /** 面談のリマインダーの送り方の入力欄の名前（ExecPlan 038 U3） */
    public const REMINDER_MODE_FIELD = 'reminder_mode';

    /** 今日の面談の、ダッシュボードの見出し（ExecPlan 038 U4） */
    public const TODAY_INTERVIEWS = '今日の面談';

    /** 今の確定日時の面談のリマインダーを、まだ送っていないときの表記 */
    public const REMINDER_NOT_SENT = 'まだ送っていません';

    /** 次のアクション期日の、詳細と一覧の見出し */
    public const NEXT_ACTION = '次のアクション期日';

    /** 面談の補足の、見込みエンジニアの詳細とエンジニアの詳細の見出し（ExecPlan 034 U3） */
    public const SUPPLEMENTS = '本人の補足';

    /** リンクから届いた補足の1件ごとに付ける印（ExecPlan 036 U1。access-control-and-roles.md「6.18」） */
    public const SUPPLEMENT_FROM_LINK = 'リンクから届いた文です。本人が書いたかは確かめていません。';

    /** 正式登録した人のメールアドレスが、登録フォームと違うとき（OwnEngineerLead）の、補足の文 */
    public const SUPPLEMENTS_NOT_WRITABLE = '登録フォームのメールアドレスと、正式登録した人のメールアドレスが違うので、本人は補足を書けません。';

    /** 登録フォームで添えられたファイルの、詳細の項目の名前 */
    public const FILE = 'スキルシートか職務経歴書';

    /** 状態が空のときの表記 */
    public const UNDECIDED = '未判断';

    /** 状態の入力欄の名前。列の名前をビューに直に書かないため、ここに置く（理由は ProjectDisplay） */
    public const STATE_FIELD = 'status';

    /**
     * 日時の表記（例: 2027-01-05 10:00）
     */
    public static function dateTime(?CarbonInterface $time): string
    {
        return $time?->format('Y-m-d H:i') ?? self::NOT_RECORDED;
    }

    /**
     * 本文のある補足の件数といちばん新しい日時の表記（例: 本人の補足 2件（いちばん新しいもの: 2027-02-02 15:30））。無ければ null（ExecPlan 036 U5）
     */
    public static function supplementSummary(EngineerLead $lead): ?string
    {
        $count = $lead->supplementCount();

        return $count === 0 ? null : self::SUPPLEMENTS." {$count}件（いちばん新しいもの: ".self::dateTime($lead->latestSupplementAt()).'）';
    }

    /**
     * 日付の表記（例: 2027-01-08）。過ぎていても、同じ形で日付だけを出す
     */
    public static function date(?CarbonInterface $date): string
    {
        return $date?->format('Y-m-d') ?? self::NOT_RECORDED;
    }

    /**
     * 経験年数の表記（例: 8年）。0年は「未登録」と分ける
     */
    public static function yearsOfExperience(?int $years): string
    {
        return $years === null ? '未登録' : "{$years}年";
    }

    /**
     * ファイルの大きさの表記（例: 300KB、4.8MB）。1024 バイトを1KB とし、端数は切り上げる（中身があるのに 0KB と出さない）
     */
    public static function fileSize(int $bytes): string
    {
        $kilobytes = (int) ceil($bytes / 1024);

        return $kilobytes < 1024 ? "{$kilobytes}KB" : (ceil($kilobytes * 10 / 1024) / 10).'MB';
    }

    /**
     * メールの結果の表記（例: 送れなかった（送信サーバーが断りました））
     */
    public static function mailResult(EngineerLeadMail $mail): string
    {
        return match (true) {
            $mail->isUnknown() => '送れたか分からない（'.EngineerLeadMail::UNKNOWN_AFTER_MINUTES.'分たっても結果が付いていません）',
            $mail->reason !== null => "{$mail->result->label()}（{$mail->reason->label()}）",
            default => $mail->result->label(),
        };
    }

    /**
     * 今の確定日時の面談の、いちばん新しいリマインダーの結果。日時が変わる前の分は出さない。見込みの interviewReminders を読んでおく
     */
    public static function reminderResult(EngineerLead $lead): string
    {
        $mail = $lead->interview_scheduled_at === null ? null : InterviewReminderRules::latest($lead->interviewReminders, $lead->interview_scheduled_at);

        return $mail === null ? self::REMINDER_NOT_SENT : self::mailResult($mail);
    }

    /**
     * 登録した人へ受付のメールを送れなかったか、送れたか分からないことの、ダッシュボードの行の表記
     */
    public static function undeliveredAcknowledgement(EngineerLeadMail $mail): string
    {
        return $mail->isUnknown() ? '受付のメールを送れたか分かりません' : '受付のメールを送れませんでした';
    }

    /**
     * 状態の表記
     */
    public static function stateLabel(EngineerLead $lead): string
    {
        return $lead->status?->label() ?? self::UNDECIDED;
    }

    /**
     * 状態の入力欄の今の値
     */
    public static function stateValue(EngineerLead $lead): string
    {
        return SaveEngineerLeadStatus::key($lead->status);
    }

    /**
     * 状態の選択肢（SaveEngineerLeadStatus::key() => 表記）。未判断も選べる
     *
     * @return array<string, string>
     */
    public static function stateOptions(): array
    {
        $options = [SaveEngineerLeadStatus::UNDECIDED => self::UNDECIDED];
        foreach (EngineerLeadStatus::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    /**
     * 面談のリマインダーの送り方の選択肢（値 => 表記）
     *
     * @return array<string, string>
     */
    public static function reminderModeOptions(): array
    {
        return array_column(array_map(fn (InterviewReminderMode $mode): array => [$mode->value, $mode->label()], InterviewReminderMode::cases()), 1, 0);
    }

    /**
     * 連絡の手段の選択肢（値 => 表記）
     *
     * @return array<string, string>
     */
    public static function contactMethodOptions(): array
    {
        return array_column(array_map(fn (FirstContactMethod $method): array => [$method->value, $method->label()], FirstContactMethod::cases()), 1, 0);
    }
}
