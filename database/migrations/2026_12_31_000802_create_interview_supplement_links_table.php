<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。正式登録の前の人に渡す、面談の補足を書くリンク（ExecPlan 036 U2。data-model.md「3.1」）。
     * 見込み1人に1行。リンクの元の値は持たず、ハッシュ（token_hash）だけを持つ。received_count は、このリンクで届いた通数。
     * 見込みを指す外部キーは、削除を拒む（見込みを消す操作が、先にこの行を消す）
     */
    public function up(): void
    {
        Schema::create('interview_supplement_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('engineer_lead_id')->unique()->constrained()->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->dateTime('expires_at');
            $table->unsignedTinyInteger('received_count');
            $table->timestamps();
        });
    }

    /**
     * マイグレーションを戻す。渡したリンクは使えなくなる。届いた補足は残る
     */
    public function down(): void
    {
        Schema::dropIfExists('interview_supplement_links');
    }
};
