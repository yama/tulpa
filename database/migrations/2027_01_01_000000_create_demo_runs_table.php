<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。デモ中かの印（access-control-and-roles.md「6.21」。ExecPlan 040 U1）。行があればデモ中で、行は1つしか入らない
     * （id は、いつも DemoRun::ONLY_ID）。run_key は始めるたびに変わる値、initial_counts は始めた直後の表ごとの件数（JSON の文字）。
     * owner_user_id に外部キーを付けない。古いバックアップを戻した DB で、印だけが残り、オーナーが居ないことがある。そのときも、印の行は消せるように
     */
    public function up(): void
    {
        Schema::create('demo_runs', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('owner_user_id');
            $table->char('run_key', 36);
            $table->text('initial_counts');
            $table->dateTime('started_at');
        });
    }

    /**
     * マイグレーションを戻す。デモのまま戻すと、サンプルのデータが残り、画面からは消せなくなるので、先にリセットする
     */
    public function down(): void
    {
        Schema::dropIfExists('demo_runs');
    }
};
