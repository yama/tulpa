<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。登録フォームで受け取る項目と、同意の記録を足す（ExecPlan 028 U1。access-control-and-roles.md「6.10」）。
     * 前からある見込みには値が無いので、どの列も空を許す。consent_text は、同意したときに示した利用目的の文
     */
    public function up(): void
    {
        Schema::table('engineer_leads', function (Blueprint $table) {
            $table->string('residence')->nullable()->after('email');
            $table->unsignedTinyInteger('years_of_experience')->nullable()->after('residence');
            $table->text('desired_work_style')->nullable()->after('skills');
            $table->dateTime('consented_at')->nullable()->after('desired_work_style');
            $table->text('consent_text')->nullable()->after('consented_at');
        });
    }

    /**
     * マイグレーションを戻す（足した列の値は消える）
     */
    public function down(): void
    {
        Schema::table('engineer_leads', function (Blueprint $table) {
            $table->dropColumn(['residence', 'years_of_experience', 'desired_work_style', 'consented_at', 'consent_text']);
        });
    }
};
