<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * 見てよい範囲の共通の判定（access-control-and-roles.md「4」）。オーナーとエージェントは全件、ほかのロールは一覧が 403、1件が 404。
 * エンジニアのデータの Policy のほか、クライアント・クライアント担当者・案件・契約の Policy も継承する（名前はエンジニアのデータの由来のまま）。
 *
 * - 1件は、子の Policy が本人のデータと判定したもの（$isOwn）だけを、ロールがエンジニアのときに見せる（「6.4」）
 * - 作成・編集は、許す Policy だけが書く。オーナーとエージェントに許すもの（クライアント・案件・契約）は allowEdit() を使い、スキルシートは
 *   エンジニア本人だけに許すので SkillSheetPolicy が自分で判定する。削除は書かない（書かない操作は、Laravel がすべて拒否する）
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
     * 作成・編集してよいか。オーナーとエージェントだけ（access-control-and-roles.md「3.1」「3.2」。ExecPlan 011）。
     * ほかのロールは、本人のデータでも 403（ロール単位の権限で、データの存在を漏らさない理由が無い。「6.4」）
     */
    protected function allowEdit(User $user): bool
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
