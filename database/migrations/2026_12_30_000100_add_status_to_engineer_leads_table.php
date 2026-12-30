<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * 見込みエンジニアに、状態を足す（ExecPlan 029 U1。requirements.md「7.2」）。空を許し、空は「未判断」。前からある行も空になる。
     * CHECK 制約は次のマイグレーションで足す
     */
    public function up(): void
    {
        Schema::table('engineer_leads', function (Blueprint $table) {
            $table->string('status')->nullable();
        });
    }

    /**
     * マイグレーションを戻す。足した列の値は消える
     */
    public function down(): void
    {
        Schema::table('engineer_leads', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};
