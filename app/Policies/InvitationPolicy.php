<?php

namespace App\Policies;

use App\Models\Invitation;
use App\Models\User;

/**
 * 招待の一覧・作成・再発行（update）・取り消し（delete）は、オーナーとエージェントだけ。ほかのロールはどれも 403
 * （access-control-and-roles.md「6.7」）。1件を見る画面は無いので、view は書かない（Laravel が拒否する）。
 * 登録リンクは未ログインの本人が開くので、Policy を通らない
 */
class InvitationPolicy extends EngineerDataPolicy
{
    public function create(User $user): bool
    {
        return $this->allowEdit($user);
    }

    public function update(User $user, Invitation $invitation): bool
    {
        return $this->allowEdit($user);
    }

    public function delete(User $user, Invitation $invitation): bool
    {
        return $this->allowEdit($user);
    }
}
