<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。エンジニア本人が書く面談の補足は、1件を1行にする（ExecPlan 034 U3。data-model.md「3.1」）。
     * 内部メモ（interview_notes）とは表を分ける。書けるのは、見込みから正式登録された本人だけなので、書いた人の列は持たない。
     * content（本文）は、消すと null になり、消した日時（erased_at）が入る。見込みを指す外部キーは、削除を拒む。直す操作が無いので、作成と更新の
     * 日時を持たず、書いた日時（logged_at）だけを持つ
     */
    public function up(): void
    {
        Schema::create('interview_supplements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('engineer_lead_id')->constrained()->restrictOnDelete();
            $table->text('content')->nullable();
            $table->dateTime('logged_at');
            $table->dateTime('erased_at')->nullable();
        });
    }

    /**
     * マイグレーションを戻す。書かれた補足は消える
     */
    public function down(): void
    {
        Schema::dropIfExists('interview_supplements');
    }
};
