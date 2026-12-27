<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。稼働報告の履歴は、提出・差戻し・確認の1回を1件にする（data-model.md「3.3」「5」。
     * ExecPlan 017 の Decision Log）。total_minutes はそのときの報告の合計（分）、comment は差戻しのコメント（ほかは null）。
     * 履歴は足すだけで変えないので、作成と更新の日時を持たず、行った日時だけを持つ。occurred_at を timestamp でなく dateTime に
     * するのは、MariaDB 10.6 が、既定値の無い最初の timestamp の列に「更新のたびに今の時刻にする」を付けるため。
     * 種類の CHECK 制約は次のマイグレーションで足す（data-model.md「7.1」）
     */
    public function up(): void
    {
        Schema::create('work_report_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_report_id')->constrained()->restrictOnDelete();
            $table->string('type');
            $table->foreignId('acted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('total_minutes');
            $table->text('comment')->nullable();
            $table->dateTime('occurred_at');
        });
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        Schema::dropIfExists('work_report_events');
    }
};
