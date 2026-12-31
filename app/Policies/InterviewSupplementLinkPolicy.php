<?php

namespace App\Policies;

use App\Models\User;

/**
 * 面談の補足を書くリンクを出す・出し直す・取り消してよい人（ExecPlan 036 U2・U3。access-control-and-roles.md「6.18」）。オーナーとエージェントの全員で、担当者でなくてもできる。
 * 出せない見込みと設定は、操作（IssueInterviewSupplementLink・ReissueInterviewSupplementLink）が確かめる。書かない操作は、Laravel がすべて拒否する
 */
class InterviewSupplementLinkPolicy extends EngineerDataPolicy
{
    public function create(User $user): bool
    {
        return $this->allowEdit($user);
    }

    public function update(User $user): bool
    {
        return $this->allowEdit($user);
    }

    public function delete(User $user): bool
    {
        return $this->allowEdit($user);
    }
}
