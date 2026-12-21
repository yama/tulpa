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
}
