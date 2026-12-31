<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * engineer_leads.reminder_mode に CHECK 制約を足す（ExecPlan 038 U3、data-model.md「7.1」）。許容値は InterviewReminderMode の値のこの時点の写しで、Enum から作らない
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE engineer_leads ADD CONSTRAINT engineer_leads_reminder_mode_check CHECK (CAST(reminder_mode AS BINARY) IN ('agent', 'lead'))");
    }

    /**
     * マイグレーションを戻す。送り方の値は変わらない
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE engineer_leads DROP CONSTRAINT engineer_leads_reminder_mode_check');
    }
};
