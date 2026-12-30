<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * interview_notes.audience に CHECK 制約を足す（ExecPlan 029 U3、data-model.md「7.1」）。許容値は InterviewNoteAudience の値の
     * この時点の写しで、Enum から作らない
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE interview_notes ADD CONSTRAINT interview_notes_audience_check CHECK (CAST(audience AS BINARY) IN ('internal'))");
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE interview_notes DROP CONSTRAINT interview_notes_audience_check');
    }
};
