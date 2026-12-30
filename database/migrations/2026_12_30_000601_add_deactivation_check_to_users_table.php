<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * users で無効にできるのを、ロールが agent の行だけにする CHECK 制約を足す（ExecPlan 032 U1。data-model.md「3.1」）。
     * オーナーが無効になると、有効に戻せる人が居なくなるため。ロールをバイト単位で比べる理由は users_role_check と同じ（同「7.1」）。
     * 式は tests/Support/EnumCheckGate.php にも持つ
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_deactivation_check CHECK (is_active = 1 OR CAST(role AS BINARY) = 'agent')");
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_deactivation_check');
    }
};
