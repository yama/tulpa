<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ClientPolicy extends EngineerDataPolicy
{
    /**
     * エンジニアにもクライアント担当者にも見せない。行に社内用メモが入るため。
     * 見せる項目を決めて画面を作る ExecPlan で足す（access-control-and-roles.md「4」の補足）
     */
    public function view(User $user, Client $client): Response
    {
        return $this->allowView($user, isOwn: false);
    }

    /**
     * 登録はオーナーとエージェントだけ（requirements.md「3.3」、access-control-and-roles.md「3.1」「3.2」）
     */
    public function create(User $user): bool
    {
        return $this->allowEdit($user);
    }

    /**
     * 編集はオーナーとエージェントだけ。削除は書かない（Laravel が拒否する。ExecPlan 011 の Scope Boundary）
     */
    public function update(User $user, Client $client): bool
    {
        return $this->allowEdit($user);
    }
}
