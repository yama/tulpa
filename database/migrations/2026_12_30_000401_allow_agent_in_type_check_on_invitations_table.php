<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * invitations.type の CHECK 制約を、エージェントの招待も許す形に張り替える（ExecPlan 030 U1、data-model.md「7.1」）。
     * 許容値は InvitationType の値のこの時点の写し
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE invitations DROP CONSTRAINT invitations_type_check, ADD CONSTRAINT invitations_type_check CHECK (CAST(type AS BINARY) IN ('engineer', 'client_contact', 'agent'))");
    }

    /**
     * マイグレーションを戻す。エージェントの招待が残っていると前の制約を張れないので、先に消す。登録済みのエージェント（users）は残る
     */
    public function down(): void
    {
        DB::table('invitations')->where('type', 'agent')->delete();
        DB::statement("ALTER TABLE invitations DROP CONSTRAINT invitations_type_check, ADD CONSTRAINT invitations_type_check CHECK (CAST(type AS BINARY) IN ('engineer', 'client_contact'))");
    }
};
