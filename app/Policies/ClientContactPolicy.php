<?php

namespace App\Policies;

use App\Models\ClientContact;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ClientContactPolicy extends EngineerDataPolicy
{
    /**
     * エンジニアにもクライアント担当者にも、自分の行でも見せない。
     * 見せる項目を決めて画面を作る ExecPlan で足す（access-control-and-roles.md「4」の補足）
     */
    public function view(User $user, ClientContact $clientContact): Response
    {
        return $this->allowView($user, isOwn: false);
    }

    /**
     * 作成（招待と一緒に行を作る）はオーナーとエージェントだけ（access-control-and-roles.md「6.8」。ExecPlan 024）
     */
    public function create(User $user): bool
    {
        return $this->allowEdit($user);
    }

    /**
     * 編集はオーナーとエージェントだけ。削除は書かない（Laravel が拒否する。行と履歴を残す。同「6.8」）
     */
    public function update(User $user, ClientContact $clientContact): bool
    {
        return $this->allowEdit($user);
    }
}
