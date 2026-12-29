<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * engineer_leads.first_contact_method に CHECK 制約を足す（ExecPlan 028 U3、data-model.md「7.1」）。許容値は FirstContactMethod の値の
     * この時点の写しで、Enum から作らない。空（NULL）は未実施で、CHECK は通る
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE engineer_leads ADD CONSTRAINT engineer_leads_first_contact_method_check CHECK (CAST(first_contact_method AS BINARY) IN ('email', 'phone', 'message', 'other'))");
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE engineer_leads DROP CONSTRAINT engineer_leads_first_contact_method_check');
    }
};
