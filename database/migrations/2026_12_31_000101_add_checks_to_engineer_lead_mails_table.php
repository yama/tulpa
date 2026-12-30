<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * engineer_lead_mails の type・result・reason に CHECK 制約を足す（ExecPlan 033 U1、data-model.md「7.1」）。許容値は
     * EngineerLeadMailType・EngineerLeadMailResult・EngineerLeadMailReason の値のこの時点の写しで、Enum から作らない
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE engineer_lead_mails ADD CONSTRAINT engineer_lead_mails_type_check CHECK (CAST(type AS BINARY) IN ('registration_notice'))");
        DB::statement("ALTER TABLE engineer_lead_mails ADD CONSTRAINT engineer_lead_mails_result_check CHECK (CAST(result AS BINARY) IN ('pending', 'sent', 'failed', 'skipped'))");
        DB::statement("ALTER TABLE engineer_lead_mails ADD CONSTRAINT engineer_lead_mails_reason_check CHECK (CAST(reason AS BINARY) IN ('refused', 'undelivered', 'error', 'address_missing', 'address_invalid', 'mail_unsendable'))");
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        foreach (['reason', 'result', 'type'] as $column) {
            DB::statement("ALTER TABLE engineer_lead_mails DROP CONSTRAINT engineer_lead_mails_{$column}_check");
        }
    }
};
