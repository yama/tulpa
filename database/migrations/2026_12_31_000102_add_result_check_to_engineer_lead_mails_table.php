<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * engineer_lead_mails.result に CHECK 制約を足す（ExecPlan 033、data-model.md「7.1」）。許容値は EngineerLeadMailResult の値のこの時点の写しで、Enum から作らない
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE engineer_lead_mails ADD CONSTRAINT engineer_lead_mails_result_check CHECK (CAST(result AS BINARY) IN ('pending', 'sent', 'failed', 'skipped'))");
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE engineer_lead_mails DROP CONSTRAINT engineer_lead_mails_result_check');
    }
};
