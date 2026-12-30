<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * password_reset_events.type に、メールの送信の出来事を足す（ExecPlan 026 U3、data-model.md「7.1」）。許容値は PasswordResetEventType の値の写し
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE password_reset_events DROP CONSTRAINT password_reset_events_type_check, ADD CONSTRAINT password_reset_events_type_check CHECK (CAST(type AS BINARY) IN ('link_issued', 'completed', 'link_requested', 'link_mail_sent', 'link_mail_refused', 'link_mail_undelivered', 'link_mail_error', 'notice_mail_sent', 'notice_mail_refused', 'notice_mail_undelivered', 'notice_mail_error'))");
    }

    /**
     * マイグレーションを戻す。メールの出来事が残っていると前の制約を張れないので、先に消す（ログインには影響しない）
     */
    public function down(): void
    {
        DB::table('password_reset_events')->whereNotIn('type', ['link_issued', 'completed'])->delete();
        DB::statement("ALTER TABLE password_reset_events DROP CONSTRAINT password_reset_events_type_check, ADD CONSTRAINT password_reset_events_type_check CHECK (CAST(type AS BINARY) IN ('link_issued', 'completed'))");
    }
};
