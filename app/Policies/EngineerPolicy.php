<?php

namespace App\Policies;

use App\Models\Engineer;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class EngineerPolicy extends EngineerDataPolicy
{
    /**
     * エンジニアには、自分のプロフィールだけを見せる
     */
    public function view(User $user, Engineer $engineer): Response
    {
        return $this->allowView($user, $engineer->user_id === $user->id);
    }
}
