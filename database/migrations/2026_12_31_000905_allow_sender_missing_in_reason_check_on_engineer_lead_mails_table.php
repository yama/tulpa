<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * engineer_lead_mails.reason の CHECK 制約に、会社名か問い合わせ先の設定が無かったことを足す（ExecPlan 038 U3、data-model.md「7.1」）。許容値は EngineerLeadMailReason の値のこの時点の写しで、Enum から作らない
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE engineer_lead_mails DROP CONSTRAINT engineer_lead_mails_reason_check, ADD CONSTRAINT engineer_lead_mails_reason_check CHECK (CAST(reason AS BINARY) IN ('refused', 'undelivered', 'unencrypted', 'error', 'address_missing', 'address_invalid', 'mail_unsendable', 'limit_reached', 'uncounted', 'recipient_missing', 'sender_missing'))");
    }

    /**
     * マイグレーションを戻す。足した理由の行があると、DB が断り、行も制約も残る
     */
    public function down(): void
    {
        DB::statement("ALTER TABLE engineer_lead_mails DROP CONSTRAINT engineer_lead_mails_reason_check, ADD CONSTRAINT engineer_lead_mails_reason_check CHECK (CAST(reason AS BINARY) IN ('refused', 'undelivered', 'unencrypted', 'error', 'address_missing', 'address_invalid', 'mail_unsendable', 'limit_reached', 'uncounted', 'recipient_missing'))");
    }
};
