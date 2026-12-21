<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * rate は月額・税抜の円、settlement_min・settlement_max は時間、payment_terms_days は月末締めの日数
     * （project-contract-lifecycle.md「4.4」）。値の規則（期間・精算幅・重なり）は app/Actions の操作が確かめる。
     * 一意の制約は notes/contract-work-record-design.md「2.4」の4列。既定の名前は MySQL の上限（64文字）を超えるので名前を付ける
     */
    public function up(): void
    {
        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('engineer_id')->constrained()->restrictOnDelete();
            $table->string('contract_party_type');
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedInteger('rate');
            $table->unsignedSmallInteger('settlement_min')->nullable();
            $table->unsignedSmallInteger('settlement_max')->nullable();
            $table->unsignedSmallInteger('payment_terms_days');
            $table->timestamps();

            $table->unique(['project_id', 'engineer_id', 'contract_party_type', 'start_date'], 'contracts_party_start_unique');
        });
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        Schema::dropIfExists('contracts');
    }
};
