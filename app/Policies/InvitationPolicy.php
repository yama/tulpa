<?php

namespace App\Policies;

use App\Enums\InvitationType;
use App\Enums\UserRole;
use App\Models\Invitation;
use App\Models\User;

/**
 * 招待の作成・再発行（update）・取り消し（delete）は、招待の種類で決まる。エンジニアとクライアント担当者の招待はオーナーとエージェント、
 * エージェントの招待はオーナーだけ。ほかのロールはどれも 403（access-control-and-roles.md「6.7」「6.8」「6.12」）。
 *
 * - create には種類を必ず渡す（Gate::authorize('create', [Invitation::class, InvitationType::Agent])）。渡し忘れると例外になる
 * - 一覧（viewAny）は、エンジニアと担当者の招待の分だけ（エージェントも通る）。登録済みと招待中のエージェントの一覧は viewAgents で、オーナーだけ
 * - 1件を見る画面は無いので、view は書かない（Laravel が拒否する）。登録リンクは未ログインの本人が開くので、Policy を通らない
 */
class InvitationPolicy extends EngineerDataPolicy
{
    public function viewAgents(User $user): bool
    {
        return $user->role === UserRole::Owner;
    }

    public function create(User $user, InvitationType $type): bool
    {
        return $this->allowManage($user, $type);
    }

    public function update(User $user, Invitation $invitation): bool
    {
        return $this->allowManage($user, $invitation->type);
    }

    public function delete(User $user, Invitation $invitation): bool
    {
        return $this->allowManage($user, $invitation->type);
    }

    /**
     * 種類を足したのにここへ書き忘れると、例外になる（ほかの種類の判定で通さない）
     */
    private function allowManage(User $user, InvitationType $type): bool
    {
        return match ($type) {
            InvitationType::Engineer, InvitationType::ClientContact => $this->allowEdit($user),
            InvitationType::Agent => $this->viewAgents($user),
        };
    }
}
