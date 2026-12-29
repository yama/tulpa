<?php

namespace App\Enums;

/**
 * 招待の種類（access-control-and-roles.md「6.7」「6.8」）。登録でできるユーザーのロールは、これだけで決まる
 */
enum InvitationType: string
{
    case Engineer = 'engineer';
    case ClientContact = 'client_contact';

    /**
     * この招待から登録した人のロール
     */
    public function role(): UserRole
    {
        return match ($this) {
            self::Engineer => UserRole::Engineer,
            self::ClientContact => UserRole::ClientContact,
        };
    }
}
