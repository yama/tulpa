<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する。
     * 招待の種類と、招待する相手の列の組を CHECK 制約で確かめる（ExecPlan 024 U1）。担当者の招待だけが担当者の行を持ち、
     * 担当者の招待は見込みエンジニアを持たない。Enum 以外の CHECK なので、式は tests/Support/EnumCheckGate.php にも持つ（data-model.md「7.1」）
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE invitations ADD CONSTRAINT invitations_target_check CHECK ((CAST(type AS BINARY) = 'client_contact') = (client_contact_id IS NOT NULL) AND (client_contact_id IS NULL OR engineer_lead_id IS NULL))");
    }

    /**
     * マイグレーションを戻す
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE invitations DROP CONSTRAINT invitations_target_check');
    }
};
