<?php

namespace App\Enums;

/**
 * 契約の当事者の組み合わせ（docs/notes/contract-work-record-design.md「2.3」の3つに固定する）
 */
enum ContractPartyType: string
{
    // エージェント - クライアント間の契約条件
    case AgentClient = 'agent_client';
    // エージェント - エンジニア間の契約条件
    case AgentEngineer = 'agent_engineer';
    // クライアント - エンジニア間の直接契約条件
    case ClientEngineerDirect = 'client_engineer_direct';

    /**
     * エンジニアが当事者の組み合わせ（agent_engineer・client_engineer_direct）。agent_client はエージェントとクライアントの契約で、
     * エンジニアは当事者でない。エンジニア本人に見せる契約（access-control-and-roles.md「4」の補足）と、
     * 稼働中の判定（project-contract-lifecycle.md「4.3」）は、この並びだけを使う（ExecPlan 011 U8 で1か所にまとめた）
     *
     * @return list<self>
     */
    public static function engineerParties(): array
    {
        return [self::AgentEngineer, self::ClientEngineerDirect];
    }

    /**
     * エンジニアが当事者の組み合わせか（engineerParties() に入るか）
     */
    public function hasEngineerAsParty(): bool
    {
        return in_array($this, self::engineerParties(), true);
    }

    /**
     * 画面の表記（contract-work-record-design.md「2.3」の意味の列。ExecPlan 011 U4）
     */
    public function label(): string
    {
        return match ($this) {
            self::AgentClient => 'エージェント-クライアント間の契約条件',
            self::AgentEngineer => 'エージェント-エンジニア間の契約条件',
            self::ClientEngineerDirect => 'クライアント-エンジニア間の直接契約条件',
        };
    }
}
