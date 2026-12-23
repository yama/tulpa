<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。月次稼働報告は、1つの契約の1か月分を1件にする（work-record-and-report-design.md「5.4」。
     * ExecPlan 016 の Decision Log）。行は提出のときに作るので、合計（分）と提出日時は必須にする。
     * target_month は対象月の1日。契約と対象月の一意の制約は、外部キーの索引も兼ねる。
     * submitted_at を timestamp でなく dateTime にするのは、MariaDB 10.6 が、既定値の無い最初の timestamp の列に
     * 「更新のたびに今の時刻にする」を付けるため。状態の CHECK 制約は次のマイグレーションで足す（data-model.md「7.1」）
     */
    public function up(): void
    {
        Schema::create('work_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->date('target_month');
            $table->string('status');
            $table->unsignedInteger('total_minutes');
            $table->dateTime('submitted_at');
            $table->timestamps();

            $table->unique(['contract_id', 'target_month']);
        });
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        Schema::dropIfExists('work_reports');
    }
};
