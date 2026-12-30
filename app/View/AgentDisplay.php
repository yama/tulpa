<?php

namespace App\View;

use App\Models\User;

/**
 * 登録済みのエージェントの状態の表記（ExecPlan 032 U1）。言葉はクライアント担当者と同じで、判定は User の1か所を使う
 */
final class AgentDisplay
{
    public static function stateLabel(User $agent): string
    {
        return $agent->isDeactivated() ? ClientContactDisplay::DEACTIVATED : ClientContactDisplay::REGISTERED;
    }
}
