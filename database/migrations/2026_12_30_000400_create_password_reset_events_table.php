<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * パスワードの再設定の記録（ExecPlan 026 U1、access-control-and-roles.md「6.9」）。再設定リンクを出したことと、再設定が済んだことを1件ずつ残す。
     * リンクの値・ハッシュ・メールアドレスは持たない。消さず、直さないので、日時は occurred_at だけを持ち、User を指す外部キーは削除を拒む。
     * issued_by_user_id は、画面からリンクを出した人。サーバーの端末から出したときと、再設定が済んだ記録では null。
     * type の CHECK 制約は次のマイグレーションで足す
     */
    public function up(): void
    {
        Schema::create('password_reset_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type');
            $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('occurred_at');
        });
    }

    /**
     * マイグレーションを戻す。再設定の記録は消える（ログインには影響しない）
     */
    public function down(): void
    {
        Schema::dropIfExists('password_reset_events');
    }
};
