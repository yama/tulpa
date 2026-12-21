<?php

namespace App\View;

use App\Enums\ProjectStatus;
use App\Models\Project;

/**
 * 案件の画面に出す値（ExecPlan 011 U3）。
 *
 * 状態の列の名前をビュー（resources/views/）に直に書かないため、状態の欄の名前・選択肢・今の値・表記をここで返す。
 * Tailwind の走査はビューの単語を拾うので、daisyUI の同じ名前の部品（固定の色 --color-black を使う）が生成物の CSS に入り、
 * 色の検査（ViewStyle）に反する（App\View\Notice と同じ理由）
 */
final class ProjectDisplay
{
    /** 状態の入力欄の名前（ProjectRequest の検査のキーと同じ） */
    public const STATE_FIELD = 'status';

    /**
     * 状態の選択肢（値 => 表記。ProjectStatus の並び順）
     *
     * @return array<string, string>
     */
    public static function stateOptions(): array
    {
        $options = [];
        foreach (ProjectStatus::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    /**
     * 状態の入力欄の今の値（登録の画面は null）
     */
    public static function stateValue(?Project $project): ?string
    {
        return $project?->status->value;
    }

    /**
     * 状態の表記
     */
    public static function stateLabel(Project $project): string
    {
        return $project->status->label();
    }

    /**
     * 単価レンジ（月額・税抜）の表記。片方だけなら「〜」の片側だけ、両方無ければ「未登録」
     */
    public static function rateRange(Project $project): string
    {
        $min = $project->rate_min;
        $max = $project->rate_max;
        if ($min === null && $max === null) {
            return '未登録';
        }

        return ($min === null ? '' : self::yen($min)).'〜'.($max === null ? '' : self::yen($max));
    }

    /**
     * 稼働率の表記
     */
    public static function utilizationRate(Project $project): string
    {
        return $project->utilization_rate === null ? '未登録' : $project->utilization_rate.'%';
    }

    private static function yen(int $amount): string
    {
        return number_format($amount).'円';
    }
}
