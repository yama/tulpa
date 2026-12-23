<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。稼働記録の修正履歴は、1回の修正を1件にする（contract-work-record-design.md「3.2」。ExecPlan 015 U3）。
     * 修正の前と後の値は、変わっていない項目も含めて残す。直せるのは作業終了のある区間だけなので、作業終了はどちらも必須にする。
     * 履歴は足すだけで変えないので updated_at を持たない。created_at の既定値を明示するのは、MariaDB 10.6 が、既定値の無い
     * 最初の timestamp の列に「更新のたびに今の時刻にする」を付けるため
     */
    public function up(): void
    {
        Schema::create('work_record_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_record_id')->constrained()->restrictOnDelete();
            $table->foreignId('changed_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('previous_contract_id')->constrained('contracts')->restrictOnDelete();
            $table->date('previous_work_date');
            $table->time('previous_start_time');
            $table->time('previous_end_time');
            $table->foreignId('new_contract_id')->constrained('contracts')->restrictOnDelete();
            $table->date('new_work_date');
            $table->time('new_start_time');
            $table->time('new_end_time');
            $table->text('reason');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        Schema::dropIfExists('work_record_revisions');
    }
};
