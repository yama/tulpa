<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。手で送ったメールの、送った人（ExecPlan 033 U3、data-model.md「3.1」）。空なら自動で送った分で、前からある行も空のまま。
     * User の削除は拒む（履歴の氏名を失わない）
     */
    public function up(): void
    {
        Schema::table('engineer_lead_mails', function (Blueprint $table) {
            $table->foreignId('sent_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
        });
    }

    /**
     * マイグレーションを戻す。送った人の記録は消える（種類・結果・日時は残る）
     */
    public function down(): void
    {
        Schema::table('engineer_lead_mails', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sent_by_user_id');
        });
    }
};
