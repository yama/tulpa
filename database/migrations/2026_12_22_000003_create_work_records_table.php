<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。稼働記録は作業開始から作業終了までの1区間を1件にする
     * （work-record-and-report-design.md「3.1」。ExecPlan 013 の Decision Log）。
     * start_time・end_time は日本時間の時刻で、秒を持たない（分で持ち、秒は操作が切り捨てて 00 にする）。
     * end_time は作業終了まで空（空なら作業中）。日跨ぎは扱わないので、時刻は日付と分けて持つ。
     * エンジニアは契約から辿り、列に持たない。同じ契約・同じ日に複数の区間がありうるので一意の制約は置かず、
     * 契約と日付の組に索引を置く（外部キーの索引も兼ねる）。「今日の作業中の区間はエンジニアごとに1件だけ」は、
     * 操作がエンジニアの行をロックしてから読むことで守る
     */
    public function up(): void
    {
        Schema::create('work_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->date('work_date');
            $table->time('start_time');
            $table->time('end_time')->nullable();
            $table->timestamps();

            $table->index(['contract_id', 'work_date']);
        });
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        Schema::dropIfExists('work_records');
    }
};
