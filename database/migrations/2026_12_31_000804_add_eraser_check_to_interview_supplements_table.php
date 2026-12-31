<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * interview_supplements に、消した人があるのは、リンクから届いた文の本文を消したときだけで、そのときはいつもある、という CHECK 制約を足す
     * （ExecPlan 036 U4。data-model.md「3.1」）。消した人の無いリンクの消した跡も、消した人のある、ログインした本人の行も、DB が拒否する。
     * 式は tests/Support/EnumCheckGate.php にも持つ
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE interview_supplements ADD CONSTRAINT interview_supplements_eraser_check CHECK ((erased_by_user_id IS NOT NULL) = (CAST(source AS BINARY) = 'link' AND erased_at IS NOT NULL))");
    }

    /**
     * マイグレーションを戻す。リンクから届いた行があれば、何も変えずに失敗する。続けて列を消すと、誰が消したか分からなくなるため、
     * 最初に戻るここで止める
     */
    public function down(): void
    {
        if (DB::table('interview_supplements')->where('source', '<>', 'engineer')->exists()) {
            throw new RuntimeException('リンクから届いた面談の補足があるので、マイグレーションを戻せない。戻すと、本文を消した人が分からなくなる');
        }

        DB::statement('ALTER TABLE interview_supplements DROP CONSTRAINT interview_supplements_eraser_check');
    }
};
