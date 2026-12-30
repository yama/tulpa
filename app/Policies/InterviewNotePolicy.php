<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\InterviewNote;
use App\Models\User;

/**
 * 面談メモを読み・書き・本文を消してよい範囲（ExecPlan 029 U3。access-control-and-roles.md「4」「6.11」）。使う操作だけを書く（書かない操作は、
 * Laravel がすべて拒否する。直す・行ごと消す操作は無い）。読むのは viewAny（オーナーとエージェントの全員）で、本人にも見せない
 */
class InterviewNotePolicy extends EngineerDataPolicy
{
    /**
     * 書く。担当者でなくても、オーナーとエージェントの全員ができる
     */
    public function create(User $user): bool
    {
        return $this->allowEdit($user);
    }

    /**
     * 本文を消す。書いた人とオーナーだけ。もう消してあることは、操作（EraseInterviewNote）が確かめる
     */
    public function erase(User $user, InterviewNote $note): bool
    {
        return $this->allowEdit($user) && ($user->role === UserRole::Owner || $user->id === $note->author_user_id);
    }
}
