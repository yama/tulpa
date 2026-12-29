<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。稼働報告が、今の提出の現場指定のファイルを指す（ExecPlan 022 U1）。null は、稼働記録の和で出した報告（この列より前の報告も同じ）
     */
    public function up(): void
    {
        Schema::table('work_reports', function (Blueprint $table) {
            $table->foreignId('work_report_file_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        Schema::table('work_reports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('work_report_file_id');
        });
    }
};
