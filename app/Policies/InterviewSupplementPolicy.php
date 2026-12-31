<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use App\Models\User;
use App\Services\OwnEngineerLead;
use Illuminate\Auth\Access\Response;

/**
 * 本人の補足を読み・書き・本文を消してよい範囲（ExecPlan 034 U3・U4。access-control-and-roles.md「4」「6.16」）。使う操作だけを書く（書かない操作は、Laravel が
 * すべて拒否する。直す・行ごと消す操作は無い）。オーナーとエージェントの全員は、viewAny で読み、リンクから届いた文の本文だけを消せる（ExecPlan 036 U4。同「6.18」）
 */
class InterviewSupplementPolicy extends EngineerDataPolicy
{
    /**
     * 本人が、自分の登録への補足を、自分の画面で読む
     */
    public function viewOwn(User $user, EngineerLead $lead): Response
    {
        return $this->allowOwn($user, $lead);
    }

    /**
     * 本人が、自分の登録に補足を書く。面談の記録と見込みの状態は見ない（書けるかどうかから、担当者の記録が本人に分からないように）
     */
    public function create(User $user, EngineerLead $lead): Response
    {
        return $this->allowOwn($user, $lead);
    }

    /**
     * 本人が、自分の補足の本文を消す。リンクから届いた文は、本人のものと確かめていないので、無い番号と同じ 404（ExecPlan 036 U1。同「6.18」）。もう消してあることは、操作（EraseInterviewSupplement）が確かめる
     */
    public function erase(User $user, InterviewSupplement $supplement): Response
    {
        $own = $this->allowOwn($user, $supplement->engineerLead()->sole(['id', 'email']));

        return $own->allowed() && $supplement->isFromLink() ? Response::denyAsNotFound() : $own;
    }

    /**
     * エージェントとオーナーが、リンクから届いた文の本文を消す。ログインした本人が書いた補足は、無い番号と同じ 404（同「6.16」「6.18」）。
     * 正式登録済みか、もう消してあるかは、操作（EraseLinkedInterviewSupplement）が確かめる
     */
    public function eraseLinked(User $user, InterviewSupplement $supplement): Response
    {
        if (! $this->allowEdit($user)) {
            return Response::deny();
        }

        return $supplement->isFromLink() ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * 自分の登録（OwnEngineerLead）だけを許す。ほかのエンジニアは 404、ほかのロールは 403（EngineerLeadPolicy::viewSubmitted() と同じ）
     */
    private function allowOwn(User $user, EngineerLead $lead): Response
    {
        if ($user->role !== UserRole::Engineer) {
            return Response::deny();
        }

        return OwnEngineerLead::isOwn($user, $lead) ? Response::allow() : Response::denyAsNotFound();
    }
}
