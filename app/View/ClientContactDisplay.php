<?php

namespace App\View;

use App\Models\ClientContact;

/**
 * クライアント担当者の状態の表記（ExecPlan 024 U2・U3）。無効かどうかのほかは列を持たず、登録と招待の有無で決まる。
 * 状態の列の名前をビューに直に書かない理由は ProjectDisplay と同じ
 */
final class ClientContactDisplay
{
    public const NOT_INVITED = '未招待';

    public const INVITED = '招待中';

    public const REGISTERED = '利用中';

    public const DEACTIVATED = '無効';

    public static function stateLabel(ClientContact $contact): string
    {
        return match (true) {
            ! $contact->is_active => self::DEACTIVATED,
            $contact->user_id !== null => self::REGISTERED,
            $contact->invitation !== null => self::INVITED,
            default => self::NOT_INVITED,
        };
    }

    /**
     * 招待中か（登録済みの人と無効の人は、招待が残っていても含めない）
     */
    public static function isInvited(ClientContact $contact): bool
    {
        return self::stateLabel($contact) === self::INVITED;
    }

    /**
     * 招待への入口を出すか
     */
    public static function isInvitable(ClientContact $contact): bool
    {
        return self::stateLabel($contact) === self::NOT_INVITED;
    }
}
