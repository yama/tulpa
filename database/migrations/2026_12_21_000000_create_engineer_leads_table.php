<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * email は一意にしない（重複登録を拒否せず、重複候補として担当者に見せる。requirements.md「4.4.2」）
     */
    public function up(): void
    {
        Schema::create('engineer_leads', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->text('profile_text')->nullable();
            $table->text('skills')->nullable();
            $table->timestamps();
        });
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        Schema::dropIfExists('engineer_leads');
    }
};
