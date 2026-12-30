<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * invitations.type に CHECK 制約を足す（ExecPlan 024 U1、data-model.md「7.1」）。許容値は InvitationType の値のこの時点の写し。
     * 前の migration が今ある行を埋めるために付けた既定値も外す（種類の付け忘れを保存の失敗にする）
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE invitations ALTER COLUMN type DROP DEFAULT, ADD CONSTRAINT invitations_type_check CHECK (CAST(type AS BINARY) IN ('engineer', 'client_contact'))");
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        DB::statement("ALTER TABLE invitations DROP CONSTRAINT invitations_type_check, ALTER COLUMN type SET DEFAULT 'engineer'");
    }
};
