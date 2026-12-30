<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\EngineerLead;
use App\Models\User;
use App\Services\OwnEngineerLead;
use Illuminate\Auth\Access\Response;

class EngineerLeadPolicy extends EngineerDataPolicy
{
    /**
     * エージェントとオーナーの画面の判定。本人（この見込みから正式登録されたエンジニア）にも見せない。本人に入力内容だけを見せる判定は viewSubmitted()
     */
    public function view(User $user, EngineerLead $engineerLead): Response
    {
        return $this->allowView($user, isOwn: false);
    }

    /**
     * 本人が、登録フォームで送った内容（OwnEngineerLead::SUBMITTED_COLUMNS）だけを、自分の画面で読む（ExecPlan 034 U1。access-control-and-roles.md「6.16」）。
     * 本人の画面はエンジニアだけのものなので、ほかのロールは 403。自分の登録でなければ 404
     */
    public function viewSubmitted(User $user, EngineerLead $engineerLead): Response
    {
        if ($user->role !== UserRole::Engineer) {
            return Response::deny();
        }

        return OwnEngineerLead::isOwn($user, $engineerLead) ? Response::allow() : Response::denyAsNotFound();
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
