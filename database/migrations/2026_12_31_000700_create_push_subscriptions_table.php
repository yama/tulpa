<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。エンジニアが差戻しの通知を受け取ると選んだ端末（data-model.md「3.1」。ExecPlan 037 U2）。1台が1行。
     * endpoint は配信先の URL（長くて一意にできないので、endpoint_hash で一意にする）、p256dh と auth は中身を暗号化するための端末の鍵、
     * server_key_hash は登録に使った公開の鍵の指紋、device_hash は端末を見分ける乱数（クッキー）のハッシュ。
     * 業務の記録ではないので、User と一緒に消えてよい
     */
    public function up(): void
    {
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('endpoint', 2048);
            $table->char('endpoint_hash', 64)->unique();
            $table->string('p256dh', 87);
            $table->string('auth', 22);
            $table->char('server_key_hash', 64);
            $table->char('device_hash', 64)->unique();
            $table->dateTime('created_at');
        });
    }

    /**
     * マイグレーションを戻す。端末の登録だけが消える
     */
    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
    }
};
