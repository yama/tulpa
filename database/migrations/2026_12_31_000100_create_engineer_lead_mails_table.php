<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。見込みエンジニアに結ぶメールの記録（data-model.md「3.1」。ExecPlan 033 U1）。1通が1行。
     * engineer_lead_id は、見込みの削除を拒否する（消す操作が、先にこの行を消す）。reason は、送れなかったか送らなかったときだけ持つ。
     * recorded_at は「送信前」で残した日時。宛先・件名・本文・送信サーバーの応答は持たない。
     * type・result・reason の CHECK 制約は、続くマイグレーションで1つずつ足す（同「7.1」）
     */
    public function up(): void
    {
        Schema::create('engineer_lead_mails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('engineer_lead_id')->constrained()->restrictOnDelete();
            $table->string('type');
            $table->string('result');
            $table->string('reason')->nullable();
            $table->dateTime('recorded_at');
        });
    }

    /**
     * マイグレーションを戻す。送信の記録は消える（送ったメールは戻らない）
     */
    public function down(): void
    {
        Schema::dropIfExists('engineer_lead_mails');
    }
};
