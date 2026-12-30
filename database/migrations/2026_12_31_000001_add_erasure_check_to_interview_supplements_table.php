<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * interview_supplements に、本文が空なのと、消した日時があるのを、いつも一緒にする CHECK 制約を足す（ExecPlan 034 U4。data-model.md「3.1」）。
     * 本文を残して消した日時だけを入れた行も、いつ消したか分からない行も、DB が拒否する。表を作るのと分ける理由は同「7.1」。
     * 式は tests/Support/EnumCheckGate.php にも持つ
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE interview_supplements ADD CONSTRAINT interview_supplements_erasure_check CHECK ((content IS NULL) = (erased_at IS NOT NULL))');
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE interview_supplements DROP CONSTRAINT interview_supplements_erasure_check');
    }
};
