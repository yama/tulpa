<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * engineer_lead_mails.type の CHECK 制約に、本人への面談のリマインダーを足す（ExecPlan 038 U3、data-model.md「7.1」）。許容値は EngineerLeadMailType の値のこの時点の写しで、Enum から作らない
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE engineer_lead_mails DROP CONSTRAINT engineer_lead_mails_type_check, ADD CONSTRAINT engineer_lead_mails_type_check CHECK (CAST(type AS BINARY) IN ('registration_notice', 'registration_acknowledgement', 'interview_reminder_agent', 'interview_reminder_lead'))");
    }

    /**
     * マイグレーションを戻す。本人へのリマインダーの行があると、DB が断り、行も制約も残る。送り方の列（000903）が消える前に断るよう、いちばん後に置く
     */
    public function down(): void
    {
        DB::statement("ALTER TABLE engineer_lead_mails DROP CONSTRAINT engineer_lead_mails_type_check, ADD CONSTRAINT engineer_lead_mails_type_check CHECK (CAST(type AS BINARY) IN ('registration_notice', 'registration_acknowledgement', 'interview_reminder_agent'))");
    }
};
