<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * engineer_lead_mails.reason の CHECK 制約に、知らせる相手が居なかったことを足す（ExecPlan 038 U1、data-model.md「7.1」）。許容値は EngineerLeadMailReason の値のこの時点の写しで、Enum から作らない
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE engineer_lead_mails DROP CONSTRAINT engineer_lead_mails_reason_check, ADD CONSTRAINT engineer_lead_mails_reason_check CHECK (CAST(reason AS BINARY) IN ('refused', 'undelivered', 'unencrypted', 'error', 'address_missing', 'address_invalid', 'mail_unsendable', 'limit_reached', 'uncounted', 'recipient_missing'))");
    }

    /**
     * マイグレーションを戻す。足した理由の行があると、DB が断り、行も制約も残る
     */
    public function down(): void
    {
        DB::statement("ALTER TABLE engineer_lead_mails DROP CONSTRAINT engineer_lead_mails_reason_check, ADD CONSTRAINT engineer_lead_mails_reason_check CHECK (CAST(reason AS BINARY) IN ('refused', 'undelivered', 'unencrypted', 'error', 'address_missing', 'address_invalid', 'mail_unsendable', 'limit_reached', 'uncounted'))");
    }
};
