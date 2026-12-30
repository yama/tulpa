<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * マイグレーションを実行する（ExecPlan 024 U1。access-control-and-roles.md「6.8」）。
     * 招待に、種類（type）と、招待するクライアント担当者の行（1人の担当者に招待は1件）を持たせる。今ある行はどれもエンジニアの招待なので、
     * 既定値で埋める（既定値は次の migration が外す）。招待中の担当者の行は消せない。
     * 途中で失敗しても何も残らないよう、1つの ALTER TABLE にする（data-model.md「7.1」）
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE invitations
                ADD COLUMN type VARCHAR(255) NOT NULL DEFAULT 'engineer' AFTER uuid,
                ADD COLUMN client_contact_id BIGINT UNSIGNED NULL AFTER engineer_lead_id,
                ADD UNIQUE invitations_client_contact_id_unique (client_contact_id),
                ADD CONSTRAINT invitations_client_contact_id_foreign FOREIGN KEY (client_contact_id) REFERENCES client_contacts (id) ON DELETE RESTRICT
            SQL);
    }

    /**
     * マイグレーションを戻す。種類の列を外すと、残った担当者の招待がエンジニアの招待として登録できてしまうので、先に消す。
     * 担当者の行は残す
     */
    public function down(): void
    {
        DB::table('invitations')->where('type', '<>', 'engineer')->orWhereNotNull('client_contact_id')->delete();
        DB::statement(<<<'SQL'
            ALTER TABLE invitations
                DROP FOREIGN KEY invitations_client_contact_id_foreign,
                DROP COLUMN client_contact_id,
                DROP COLUMN type
            SQL);
    }
};
