<?php

namespace App\Enums;

/**
 * ユーザーのロール（docs/architecture/access-control-and-roles.md「2. 基本方針」の4つに固定する）
 */
enum UserRole: string
{
    case Owner = 'owner';
    case Agent = 'agent';
    case Engineer = 'engineer';
    case ClientContact = 'client_contact';

    /**
     * 画面の表記（docs/requirements.md「3.1 ユーザー種別」）
     */
    public function label(): string
    {
        return match ($this) {
            self::Owner => 'オーナー',
            self::Agent => 'エージェント',
            self::Engineer => 'エンジニア',
            self::ClientContact => 'クライアント担当者',
        };
    }
}
