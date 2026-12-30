<?php

namespace App\Enums;

/**
 * 招待の種類（access-control-and-roles.md「6.7」「6.8」「6.12」）。登録でできるユーザーのロールは、これだけで決まる。
 * オーナーは招待で作らないので、種類に持たない（同「6.5」）
 */
enum InvitationType: string
{
    case Engineer = 'engineer';
    case ClientContact = 'client_contact';
    case Agent = 'agent';

    /**
     * この招待から登録した人のロール
     */
    public function role(): UserRole
    {
        return match ($this) {
            self::Engineer => UserRole::Engineer,
            self::ClientContact => UserRole::ClientContact,
            self::Agent => UserRole::Agent,
        };
    }
}
