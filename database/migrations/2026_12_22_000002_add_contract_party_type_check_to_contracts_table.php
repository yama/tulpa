<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * contracts.contract_party_type に CHECK 制約を足す（ExecPlan 014 U1、data-model.md「7.1」）。許容値は ContractPartyType の値のこの時点の写しで、
     * Enum から作らない（後で Enum を変えても、流し直した結果を変えないため）。CAST(… AS BINARY) でバイト単位に比べ、
     * 照合順序（utf8mb4_unicode_ci）が同じとみなす大文字の表記と末尾の空白を拒否する。NULL は CHECK を通る
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE contracts ADD CONSTRAINT contracts_contract_party_type_check CHECK (CAST(contract_party_type AS BINARY) IN ('agent_client', 'agent_engineer', 'client_engineer_direct'))");
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE contracts DROP CONSTRAINT contracts_contract_party_type_check');
    }
};
