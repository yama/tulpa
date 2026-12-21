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
}
