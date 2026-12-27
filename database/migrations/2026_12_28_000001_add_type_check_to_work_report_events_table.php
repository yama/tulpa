<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * work_report_events.type に CHECK 制約を足す（ExecPlan 017 U1、data-model.md「7.1」）。許容値は WorkReportEventType の値のこの時点の写しで、
     * Enum から作らない（後で Enum を変えても、流し直した結果を変えないため）。CAST(… AS BINARY) でバイト単位に比べ、
     * 照合順序（utf8mb4_unicode_ci）が同じとみなす大文字の表記と末尾の空白を拒否する
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE work_report_events ADD CONSTRAINT work_report_events_type_check CHECK (CAST(type AS BINARY) IN ('submitted', 'returned', 'confirmed'))");
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE work_report_events DROP CONSTRAINT work_report_events_type_check');
    }
};
