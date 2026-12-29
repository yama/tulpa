<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。稼働報告の履歴が、その提出に使った現場指定のファイルを指す（ExecPlan 022 U1）。null は、稼働記録の和での提出と、差戻し・確認
     */
    public function up(): void
    {
        Schema::table('work_report_events', function (Blueprint $table) {
            $table->foreignId('work_report_file_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        Schema::table('work_report_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('work_report_file_id');
        });
    }
};
