<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * 登録リンクのメールの、いちばん新しい1回分の結果・理由の種類・日時（ExecPlan 035 U3。access-control-and-roles.md「6.17」）。前からある招待は空（記録なし）のまま
     */
    public function up(): void
    {
        Schema::table('invitations', function (Blueprint $table) {
            $table->string('mail_result')->nullable();
            $table->string('mail_reason')->nullable();
            $table->dateTime('mail_recorded_at')->nullable();
        });
    }

    /**
     * マイグレーションを戻す。メールの記録だけが消え、招待と登録リンクは残る
     */
    public function down(): void
    {
        Schema::table('invitations', function (Blueprint $table) {
            $table->dropColumn(['mail_result', 'mail_reason', 'mail_recorded_at']);
        });
    }
};
