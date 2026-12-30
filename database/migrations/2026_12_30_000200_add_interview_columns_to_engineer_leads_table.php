<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * 見込みエンジニアに、面談の候補日時（自由記述）・確定日時と、次のアクション期日を足す（ExecPlan 029 U2。requirements.md「7.2」）。
     * どれも空を許し、前からある行は空になる
     */
    public function up(): void
    {
        Schema::table('engineer_leads', function (Blueprint $table) {
            $table->text('interview_candidates')->nullable();
            $table->dateTime('interview_scheduled_at')->nullable();
            $table->date('next_action_on')->nullable();
        });
    }

    /**
     * マイグレーションを戻す。足した列の値は消える
     */
    public function down(): void
    {
        Schema::table('engineer_leads', function (Blueprint $table) {
            $table->dropColumn(['interview_candidates', 'interview_scheduled_at', 'next_action_on']);
        });
    }
};
