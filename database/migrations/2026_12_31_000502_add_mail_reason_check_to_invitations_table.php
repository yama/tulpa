<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * invitations.mail_reason に CHECK 制約を足す（ExecPlan 035 U3、data-model.md「7.1」）。空は通す。許容値は InvitationMailReason の値のこの時点の写しで、Enum から作らない
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE invitations ADD CONSTRAINT invitations_mail_reason_check CHECK (CAST(mail_reason AS BINARY) IN ('refused', 'undelivered', 'unencrypted', 'error', 'mail_unsendable', 'limit_reached', 'uncounted'))");
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE invitations DROP CONSTRAINT invitations_mail_reason_check');
    }
};
