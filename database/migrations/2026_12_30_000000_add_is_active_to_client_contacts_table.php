<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する（ExecPlan 024 U3。requirements.md「7.2」、access-control-and-roles.md「6.8」）。
     * 今ある担当者は、既定値ですべて有効になる
     */
    public function up(): void
    {
        Schema::table('client_contacts', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('email');
        });
    }

    /**
     * マイグレーションを戻す。無効にした人の記録が消え、その人がまたログインできるようになる
     */
    public function down(): void
    {
        Schema::table('client_contacts', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
