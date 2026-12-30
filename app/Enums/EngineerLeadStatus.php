<?php

namespace App\Enums;

/**
 * 見込みエンジニアの状態（ExecPlan 029 U1。access-control-and-roles.md「6.11」）。面談の結果も、この値で表す。
 * 未判断は値を持たず、列の空（null）で表す（表記は EngineerLeadDisplay::stateLabel()）
 */
enum EngineerLeadStatus: string
{
    case FollowUp = 'follow_up';
    case ReadyToIntroduce = 'ready_to_introduce';
    case NotPursued = 'not_pursued';
    case OnHold = 'on_hold';

    /**
     * 画面の表記
     */
    public function label(): string
    {
        return match ($this) {
            self::FollowUp => '継続フォロー',
            self::ReadyToIntroduce => '案件紹介可',
            self::NotPursued => '見送り',
            self::OnHold => '保留',
        };
    }

    /**
     * 今は連絡を進めないと決めた状態。ダッシュボードの「初回連絡が未実施の登録者」に出さない
     *
     * @return list<self>
     */
    public static function notContacting(): array
    {
        return [self::NotPursued, self::OnHold];
    }
}
