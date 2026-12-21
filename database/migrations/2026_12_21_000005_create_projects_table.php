<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * rate_min・rate_max は月額・税抜の円、utilization_rate は %。
     * status の値は App\Enums\ProjectStatus。既定値を持たせない（選び忘れを保存の失敗にする）
     */
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->text('skills')->nullable();
            $table->unsignedInteger('rate_min')->nullable();
            $table->unsignedInteger('rate_max')->nullable();
            $table->string('location')->nullable();
            $table->unsignedTinyInteger('utilization_rate')->nullable();
            $table->string('status');
            $table->timestamps();
        });
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        Schema::dropIfExists('projects');
    }
};
