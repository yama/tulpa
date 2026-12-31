<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する（ExecPlan 036 U1。data-model.md「3.1」）。
     * 面談の補足に、どこから届いたか（source）を持たせる。今ある行はどれもログインした本人が書いたものなので、既定値で埋める
     * （既定値は次の migration が外す）
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE interview_supplements ADD COLUMN source VARCHAR(255) NOT NULL DEFAULT 'engineer' AFTER engineer_lead_id");
    }

    /**
     * マイグレーションを戻す。リンクから届いた行があれば、何も変えずに失敗する。ふつうは次の migration の down が先に止める。
     * ここでも見るのは、このファイルだけを戻したときのため
     */
    public function down(): void
    {
        if (DB::table('interview_supplements')->where('source', '<>', 'engineer')->exists()) {
            throw new RuntimeException('リンクから届いた面談の補足があるので、マイグレーションを戻せない。どこから届いたかの列を消すと、本人が書いた文に見える');
        }

        DB::statement('ALTER TABLE interview_supplements DROP COLUMN source');
    }
};
