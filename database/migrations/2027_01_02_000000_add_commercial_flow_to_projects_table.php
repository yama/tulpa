<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * 案件に、商流（クライアントと自社の間に入る会社の並び。自由記述）を足す（requirements.md「4.5.2」）。前からある行は空のまま
     */
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('commercial_flow')->nullable();
        });
    }

    /**
     * マイグレーションを戻す。書いた商流は消える
     */
    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('commercial_flow');
        });
    }
};
