<?php

namespace App\View;

use App\Enums\UserRole;

/**
 * ログイン後の画面のナビゲーションの項目（ui-and-screen-design.md「5. ナビゲーション」）。
 *
 * 項目はここの1か所だけに持ち、狭い画面のタブと広い画面の列（layouts/app）が同じ一覧から描く。
 * 項目を出さないことは権限の制限にならない。開けるロールはルートの EnsureUserHasRole が決める
 */
final class Navigation
{
    /**
     * ロールごとの項目（出す順）。クライアント担当者は行き先が1つなので、項目を持たない
     *
     * @return list<array{label: string, route: string, icon: string}> icon は <x-icon> の名前
     */
    public static function itemsFor(UserRole $role): array
    {
        return match ($role) {
            UserRole::Owner, UserRole::Agent => [
                ['label' => 'ダッシュボード', 'route' => 'agent.dashboard', 'icon' => 'home'],
                ['label' => 'クライアント', 'route' => 'agent.clients.index', 'icon' => 'building'],
                ['label' => 'エンジニア', 'route' => 'agent.engineers.index', 'icon' => 'users'],
            ],
            UserRole::Engineer => [
                ['label' => 'ホーム', 'route' => 'engineer.dashboard', 'icon' => 'home'],
                ['label' => '稼働', 'route' => 'engineer.work-records.index', 'icon' => 'clock'],
                ['label' => '契約', 'route' => 'engineer.contracts.index', 'icon' => 'document'],
                ['label' => 'プロフィール', 'route' => 'engineer.profile.index', 'icon' => 'user'],
            ],
            UserRole::ClientContact => [],
        };
    }

    /**
     * 今いるルートが、この項目の画面か。「.index」で終わる項目は、同じ接頭辞のルート（詳細など）も含む
     */
    public static function isCurrent(string $itemRoute, ?string $currentRoute): bool
    {
        if ($currentRoute === null) {
            return false;
        }

        return $currentRoute === $itemRoute
            || (str_ends_with($itemRoute, '.index') && str_starts_with($currentRoute, substr($itemRoute, 0, -strlen('index'))));
    }
}
