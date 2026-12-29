<?php

namespace App\Policies;

use App\Models\EngineerLead;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class EngineerLeadPolicy extends EngineerDataPolicy
{
    /**
     * 本人（この見込みから正式登録されたエンジニア）にも見せない。本人向けの表示は、M3 で入力内容だけを見せる形で足す
     */
    public function view(User $user, EngineerLead $engineerLead): Response
    {
        return $this->allowView($user, isOwn: false);
    }

    /**
     * 担当者の割り当てと、初回連絡の記録・修正・取り消し（ExecPlan 028 U3。access-control-and-roles.md「6.10」）。担当者でなくてもできる
     */
    public function update(User $user, EngineerLead $engineerLead): bool
    {
        return $this->allowEdit($user);
    }

    /**
     * 削除（ExecPlan 028 U4。access-control-and-roles.md「6.10」）。正式登録済みや招待中で消せないことは、操作（DeleteEngineerLead）が確かめる
     */
    public function delete(User $user, EngineerLead $engineerLead): bool
    {
        return $this->allowEdit($user);
    }
}
