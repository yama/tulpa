<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * 見込みエンジニアに、面談のリマインダーの送り方を足す（ExecPlan 038 U3。requirements.md「7.2」）。前からある行も、新しい行も「担当者へ知らせる」になる。CHECK 制約は次のマイグレーションで足す
     */
    public function up(): void
    {
        Schema::table('engineer_leads', function (Blueprint $table) {
            $table->string('reminder_mode')->default('agent');
        });
    }

    /**
     * マイグレーションを戻す。選んだ送り方は消える
     */
    public function down(): void
    {
        Schema::table('engineer_leads', function (Blueprint $table) {
            $table->dropColumn('reminder_mode');
        });
    }
};
