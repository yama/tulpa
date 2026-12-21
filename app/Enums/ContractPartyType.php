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
}
