<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * エンジニアに関するデータを見てよい範囲の、共通の判定（access-control-and-roles.md「4」）。
 *
 * - オーナーとエージェントは全件を見てよい。ほかのロールは、一覧は 403、他人のデータは 404（同じく「6.4」）
 * - 作成・編集・削除は書かない（書かない操作は、Laravel がすべて拒否する）
 */
abstract class EngineerDataPolicy
{
    /**
     * 一覧を見てよいか
     */
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [UserRole::Owner, UserRole::Agent], true);
    }

    /**
     * 1件を見てよいか。本人のデータ（$isOwn）は、ロールがエンジニアのときだけ見せる
     */
    protected function allowView(User $user, bool $isOwn): Response
    {
        return $this->viewAny($user) || ($user->role === UserRole::Engineer && $isOwn)
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
