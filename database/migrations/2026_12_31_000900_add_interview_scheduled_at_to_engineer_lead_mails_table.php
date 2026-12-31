<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。面談のリマインダーが、どの日時の面談の知らせか（ExecPlan 038 U1、access-control-and-roles.md「6.20」）。
     * 登録のメールでは空で、前からある行も空のまま
     */
    public function up(): void
    {
        Schema::table('engineer_lead_mails', function (Blueprint $table) {
            $table->dateTime('interview_scheduled_at')->nullable();
        });
    }

    /**
     * マイグレーションを戻す。リマインダーの行があると、先に戻る種類の制約（000902）が断るので、ここまで来ない
     */
    public function down(): void
    {
        Schema::table('engineer_lead_mails', function (Blueprint $table) {
            $table->dropColumn('interview_scheduled_at');
        });
    }
};
