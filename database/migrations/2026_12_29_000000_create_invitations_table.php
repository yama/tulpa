<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する（access-control-and-roles.md「6.7」）。
     * 登録も取り消しもされていない招待だけを持つ（どちらも行を消す）。同時に作っても1人に1件になるよう、email を一意にする。
     * uuid は画面から招待を指す値。取り消した後に作り直した招待を、古い画面が指さないように、id（DB が使い回しうる）の代わりに使う。
     * token_hash は登録リンクの値の SHA-256（元の値は持たない）。version は再発行のたびに進む番号で、古い画面からの再発行を見分ける。
     * engineer_lead_id は元の見込み（1人の見込みに招待は1件）で、招待中の見込みの行は消せない。
     * expires_at を timestamp にしないのは、MariaDB の設定によって、行の更新で値が今の時刻に変わるため
     */
    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('name');
            $table->string('email')->unique();
            $table->foreignId('engineer_lead_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->dateTime('expires_at');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        Schema::dropIfExists('invitations');
    }
};
