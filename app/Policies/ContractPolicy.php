<?php

namespace App\Policies;

use App\Enums\ContractPartyType;
use App\Models\Contract;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ContractPolicy extends EngineerDataPolicy
{
    /**
     * エンジニアには、自分の agent_engineer と client_engineer_direct の契約だけを見せる。
     * agent_client の契約は、本人の契約でも見せない（クライアントとの単価。access-control-and-roles.md「4」の補足）
     */
    public function view(User $user, Contract $contract): Response
    {
        // 一覧から取り出した契約でも N+1 にならないよう、契約でなくユーザーの側の関連から比べる。
        // Engineer の無いユーザーを、null どうしで持ち主と一致させない
        $engineer = $user->engineer;
        $isOwn = $engineer !== null
            && $engineer->id === $contract->engineer_id
            && in_array($contract->contract_party_type, [ContractPartyType::AgentEngineer, ContractPartyType::ClientEngineerDirect], true);

        return $this->allowView($user, $isOwn);
    }

    /**
     * 登録はオーナーとエージェントだけ（requirements.md「4.2.2」、access-control-and-roles.md「3.1」「3.2」。ExecPlan 011 U4）。
     * 削除は書かない（契約は消さない。project-contract-lifecycle.md「8.2」）
     */
    public function create(User $user): bool
    {
        return $this->allowEdit($user);
    }

    /**
     * 契約を作り変える（条件の変更・途中終了・開始前の修正）のは、オーナーとエージェントだけ
     * （access-control-and-roles.md「3.1」「3.2」。ExecPlan 011 U5・U6）。エンジニアには、自分の契約でも 403。
     * 開始日より前か（開始前の修正）は権限ではなく契約の規則なので、操作（CorrectContract）が確かめる
     */
    public function update(User $user, Contract $contract): bool
    {
        return $this->allowEdit($user);
    }
}
