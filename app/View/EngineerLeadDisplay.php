<?php

namespace App\View;

use App\Actions\SaveEngineerLeadStatus;
use App\Enums\EngineerLeadStatus;
use App\Enums\FirstContactMethod;
use App\Models\EngineerLead;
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
     * 連絡の手段の選択肢（値 => 表記）
     *
     * @return array<string, string>
     */
    public static function contactMethodOptions(): array
    {
        return array_column(array_map(fn (FirstContactMethod $method): array => [$method->value, $method->label()], FirstContactMethod::cases()), 1, 0);
    }
}
