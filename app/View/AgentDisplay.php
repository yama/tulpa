<?php

namespace App\View;

use App\Models\User;

/**
 * 登録済みのエージェントの、状態と氏名の表記（ExecPlan 032 U1・U2）。言葉はクライアント担当者と同じで、判定は User の1か所を使う
 */
final class AgentDisplay
{
    /** name() に渡す User で取り出す列。role と is_active のどちらが欠けても、無効の人を見分けられない（User::isDeactivated()） */
    public const NAME_COLUMNS = ['id', 'name', 'role', 'is_active'];

    /**
     * 見込みエンジニアの担当者としての氏名。無効の人には、そのことを添える（access-control-and-roles.md「6.14」）
     */
    public static function name(User $agent): string
    {
        return $agent->name.($agent->isDeactivated() ? '（'.ClientContactDisplay::DEACTIVATED.'）' : '');
    }

    public static function stateLabel(User $agent): string
    {
        return $agent->isDeactivated() ? ClientContactDisplay::DEACTIVATED : ClientContactDisplay::REGISTERED;
    }
}
