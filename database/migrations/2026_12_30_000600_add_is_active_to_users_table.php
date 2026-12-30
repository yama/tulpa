<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する（ExecPlan 032 U1。data-model.md「3.1」、access-control-and-roles.md「6.14」）。
     * 今いる人は、既定値ですべて有効になる。無効にできる行を絞る CHECK 制約は、次の migration で足す
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('role');
        });
    }

    /**
     * マイグレーションを戻す。無効にした人の記録が消え、その人がまたログインできるようになる
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
