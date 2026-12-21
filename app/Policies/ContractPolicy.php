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
}
