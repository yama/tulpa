<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * interview_supplements.source に CHECK 制約を足す（ExecPlan 036 U1、data-model.md「7.1」）。許容値は InterviewSupplementSource の値の
     * この時点の写し。前の migration が今ある行を埋めるために付けた既定値も外す（入れ忘れを保存の失敗にする）
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE interview_supplements ALTER COLUMN source DROP DEFAULT, ADD CONSTRAINT interview_supplements_source_check CHECK (CAST(source AS BINARY) IN ('engineer', 'link'))");
    }

    /**
     * マイグレーションを戻す。リンクから届いた行があれば、何も変えずに失敗する。続けて列を消すと、本人が書いた文に見えるため、
     * 最初に戻るここで止める
     */
    public function down(): void
    {
        if (DB::table('interview_supplements')->where('source', '<>', 'engineer')->exists()) {
            throw new RuntimeException('リンクから届いた面談の補足があるので、マイグレーションを戻せない。どこから届いたかの列を消すと、本人が書いた文に見える');
        }

        DB::statement("ALTER TABLE interview_supplements DROP CONSTRAINT interview_supplements_source_check, ALTER COLUMN source SET DEFAULT 'engineer'");
    }
};
