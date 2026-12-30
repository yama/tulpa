<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * 登録済みのユーザーへの操作。今あるのは、エージェントを無効にする・有効に戻すことだけ（access-control-and-roles.md「6.14」）。
 * ここに書かない操作は、誰にも許さない（Laravel が拒否する）
 */
final class UserPolicy
{
    /**
     * オーナーだけができる。ほかの人には、相手によらず 403。オーナーにも、エージェントでない相手（自分を含む）は、存在しない id と同じ 404
     */
    public function changeActivation(User $user, User $target): Response
    {
        return match (true) {
            $user->role !== UserRole::Owner => Response::deny(),
            $target->role !== UserRole::Agent => Response::denyAsNotFound(),
            default => Response::allow(),
        };
    }
}
