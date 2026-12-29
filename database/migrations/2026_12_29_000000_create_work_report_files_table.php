<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。稼働報告に添えた現場指定のファイルの情報（data-model.md「3.3」「7.2」。ExecPlan 022 U1）。中身は DB に入れない。
     * name は表示と取り出しに使う名前、path は非公開のディスクの中の場所、type は中身から確かめた種類、size は大きさ（バイト）。
     * どの提出に使ったかは、報告と履歴の側が指す（次のマイグレーション）。種類の CHECK 制約も別のマイグレーションで足す（同「7.1」）
     */
    public function up(): void
    {
        Schema::create('work_report_files', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('path')->unique();
            $table->string('type');
            $table->unsignedInteger('size');
            $table->timestamps();
        });
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        Schema::dropIfExists('work_report_files');
    }
};
