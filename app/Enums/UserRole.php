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

    /**
     * ログイン後に着く入口のルート名。オーナーはエージェントと同じ入口を使う（access-control-and-roles.md「3.1」）
     */
    public function homeRouteName(): string
    {
        return match ($this) {
            self::Owner, self::Agent => 'agent.dashboard',
            self::Engineer => 'engineer.dashboard',
            self::ClientContact => 'client.dashboard',
        };
    }
}
