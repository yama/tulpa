<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * 見込みエンジニアに、担当者と初回連絡（日時・手段）を足す（ExecPlan 028 U3。requirements.md「7.2」）。どれも空を許し、
     * 空は「未定」と「未実施」。手段の CHECK 制約は次のマイグレーションで足す
     */
    public function up(): void
    {
        Schema::table('engineer_leads', function (Blueprint $table) {
            $table->foreignId('assigned_agent_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('first_contacted_at')->nullable();
            $table->string('first_contact_method')->nullable();
        });
    }

    /**
     * マイグレーションを戻す。足した列の値は消える
     */
    public function down(): void
    {
        Schema::table('engineer_leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_agent_id');
            $table->dropColumn(['first_contacted_at', 'first_contact_method']);
        });
    }
};
