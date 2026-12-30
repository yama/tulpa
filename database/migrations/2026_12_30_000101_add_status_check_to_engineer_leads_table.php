<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * engineer_leads.status に CHECK 制約を足す（ExecPlan 029 U1、data-model.md「7.1」）。許容値は EngineerLeadStatus の値の
     * この時点の写しで、Enum から作らない。空（NULL）は未判断で、CHECK は通る
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE engineer_leads ADD CONSTRAINT engineer_leads_status_check CHECK (CAST(status AS BINARY) IN ('follow_up', 'ready_to_introduce', 'not_pursued', 'on_hold'))");
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE engineer_leads DROP CONSTRAINT engineer_leads_status_check');
    }
};
