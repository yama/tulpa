<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * 登録済みのユーザーへの操作。エージェントを無効にする・有効に戻すこと（access-control-and-roles.md「6.14」）と、パスワードの再設定を画面で助けること（同「6.9」）、
 * 業務のデータを取り出すこと（同「6.23」）。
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

    /**
     * 再設定の記録を見る
     */
    public function viewPasswordResets(User $user): bool
    {
        return $user->role === UserRole::Owner;
    }

    /**
     * 業務のデータを CSV で取り出す（access-control-and-roles.md「6.23」）
     */
    public function exportData(User $user): bool
    {
        return $user->role === UserRole::Owner;
    }

    /**
     * 代わりに再設定リンクを出す。オーナーの分は、自分の分も含めて画面からは出せない（サーバーの端末から出す）
     */
    public function issuePasswordResetLink(User $user, User $target): bool
    {
        return $user->role === UserRole::Owner && $target->role !== UserRole::Owner;
    }
}
