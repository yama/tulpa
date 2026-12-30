<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * 種類と相手の列の組の CHECK 制約を、見込みエンジニアを持てるのはエンジニアの招待だけ、という形に張り替える（ExecPlan 030 U1）。
     * 前の式は、担当者の招待でないものすべてに見込みを許す。エンジニアと担当者の招待で通る組は変わらない。
     * 次の migration がエージェントの招待を許す前に、先に張り替える。式は tests/Support/EnumCheckGate.php にも持つ（data-model.md「7.1」）
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE invitations DROP CONSTRAINT invitations_target_check, ADD CONSTRAINT invitations_target_check CHECK ((CAST(type AS BINARY) = 'client_contact') = (client_contact_id IS NOT NULL) AND (engineer_lead_id IS NULL OR CAST(type AS BINARY) = 'engineer'))");
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        DB::statement("ALTER TABLE invitations DROP CONSTRAINT invitations_target_check, ADD CONSTRAINT invitations_target_check CHECK ((CAST(type AS BINARY) = 'client_contact') = (client_contact_id IS NOT NULL) AND (client_contact_id IS NULL OR engineer_lead_id IS NULL))");
    }
};
