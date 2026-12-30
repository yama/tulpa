<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * password_reset_events.type に CHECK 制約を足す（ExecPlan 026 U1、data-model.md「7.1」）。許容値は PasswordResetEventType の値の
     * この時点の写しで、Enum から作らない
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE password_reset_events ADD CONSTRAINT password_reset_events_type_check CHECK (CAST(type AS BINARY) IN ('link_issued', 'completed'))");
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE password_reset_events DROP CONSTRAINT password_reset_events_type_check');
    }
};
