<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。登録フォームで添えられたファイルの情報（data-model.md「3.1」。ExecPlan 031 U1）。中身は DB に入れない。
     * engineer_lead_id は、1人の見込みに1件までにし、見込みの削除を拒否する（消す操作が、先にこの行を消す）。
     * name は表示と取り出しに使う名前、path は非公開のディスクの中の場所、type は確かめた種類、size は大きさ（バイト）。
     * 種類の CHECK 制約は、次のマイグレーションで足す（同「7.1」）
     */
    public function up(): void
    {
        Schema::create('engineer_lead_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('engineer_lead_id')->unique()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('path')->unique();
            $table->string('type');
            $table->unsignedInteger('size');
        });
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        Schema::dropIfExists('engineer_lead_files');
    }
};
