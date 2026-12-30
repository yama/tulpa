<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * password_reset_events.type に、暗号化した通信を始められずに送れなかった出来事を足す（open-questions.md「7.31」、data-model.md「7.1」）。許容値は PasswordResetEventType の値の写し
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE password_reset_events DROP CONSTRAINT password_reset_events_type_check, ADD CONSTRAINT password_reset_events_type_check CHECK (CAST(type AS BINARY) IN ('link_issued', 'completed', 'link_requested', 'link_mail_sent', 'link_mail_refused', 'link_mail_undelivered', 'link_mail_unencrypted', 'link_mail_error', 'notice_mail_sent', 'notice_mail_refused', 'notice_mail_undelivered', 'notice_mail_unencrypted', 'notice_mail_error'))");
    }

    /**
     * マイグレーションを戻す。前の制約を張れるよう、足した種類の行は、近い種類（送信サーバーへ渡せなかった）に替える
     */
    public function down(): void
    {
        foreach (['link_mail', 'notice_mail'] as $mail) {
            DB::table('password_reset_events')->where('type', $mail.'_unencrypted')->update(['type' => $mail.'_undelivered']);
        }
        DB::statement("ALTER TABLE password_reset_events DROP CONSTRAINT password_reset_events_type_check, ADD CONSTRAINT password_reset_events_type_check CHECK (CAST(type AS BINARY) IN ('link_issued', 'completed', 'link_requested', 'link_mail_sent', 'link_mail_refused', 'link_mail_undelivered', 'link_mail_error', 'notice_mail_sent', 'notice_mail_refused', 'notice_mail_undelivered', 'notice_mail_error'))");
    }
};
