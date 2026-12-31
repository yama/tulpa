<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する（ExecPlan 036 U4。data-model.md「3.1」）。
     * 面談の補足に、リンクから届いた文の本文を消した人（erased_by_user_id）を持たせる。ログインした本人の補足は本人しか消せないので、空のまま。
     * 今ある行は変えない
     */
    public function up(): void
    {
        Schema::table('interview_supplements', function (Blueprint $table) {
            $table->foreignId('erased_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
        });
    }

    /**
     * マイグレーションを戻す。リンクから届いた行があれば、何も変えずに失敗する。ふつうは次の migration の down が先に止める。
     * ここでも見るのは、このファイルだけを戻したときのため
     */
    public function down(): void
    {
        if (DB::table('interview_supplements')->where('source', '<>', 'engineer')->exists()) {
            throw new RuntimeException('リンクから届いた面談の補足があるので、マイグレーションを戻せない。戻すと、本文を消した人が分からなくなる');
        }

        Schema::table('interview_supplements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('erased_by_user_id');
        });
    }
};
