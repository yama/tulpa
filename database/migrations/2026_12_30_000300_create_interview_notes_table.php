<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。見込みエンジニアの面談メモは、1件を1行にする（ExecPlan 029 U3。data-model.md「3.1」、requirements.md「7.2」）。
     * content（本文）は、消すと null になり、消した人と日時（erased_by_user_id・erased_at）が入る。見込みと User を指す外部キーは、どれも削除を
     * 拒む。直す操作が無いので、作成と更新の日時を持たず、書いた日時（logged_at）だけを持つ。audience の CHECK 制約は次のマイグレーションで足す
     */
    public function up(): void
    {
        Schema::create('interview_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('engineer_lead_id')->constrained()->restrictOnDelete();
            $table->foreignId('author_user_id')->constrained('users')->restrictOnDelete();
            $table->string('audience');
            $table->text('content')->nullable();
            $table->dateTime('logged_at');
            $table->foreignId('erased_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('erased_at')->nullable();
        });
    }

    /**
     * マイグレーションを戻す。面談メモは消える
     */
    public function down(): void
    {
        Schema::dropIfExists('interview_notes');
    }
};
