<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/**
 * デモモード（access-control-and-roles.md「6.21」）。見る・始める・リセットするのは、どれもオーナーだけ。今できるか（ほかのデータが無いか、デモ中か）は、
 * 操作（StartDemo・ResetDemo）が確かめる
 */
final class DemoRunPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === UserRole::Owner;
    }

    public function create(User $user): bool
    {
        return $user->role === UserRole::Owner;
    }

    public function deleteAny(User $user): bool
    {
        return $user->role === UserRole::Owner;
    }
}
